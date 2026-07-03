#!/usr/bin/env python3
"""
KALI EXEC APPROVALS — Tiered Execution Control & Audit System
===============================================================
Replaces the fragile exec-approvals.json with a SQLite-backed system
that survives OpenClaw updates. Syncs rules back to the JSON file
so OpenClaw's native approval system still works.

Features:
  - Pattern-based rules: auto-approve, deny, ask-first
  - Full audit log of every exec call
  - Survives OpenClaw updates (SQLite is ours, not theirs)
  - Sync to exec-approvals.json on demand or boot
  - CLI + Python API

Tiers:
  - allow:  Auto-approved, logged silently
  - deny:   Always blocked, logged with alert
  - ask:    Requires confirmation (logged as pending until resolved)

Usage:
    # CLI
    python3 kali_exec_approvals.py --add-rule "nmap *" allow --desc "Network scanning"
    python3 kali_exec_approvals.py --add-rule "rm -rf /*" deny --desc "Never allow recursive root delete"
    python3 kali_exec_approvals.py --add-rule "apt *" ask --desc "Package management needs approval"
    python3 kali_exec_approvals.py --list-rules
    python3 kali_exec_approvals.py --check "nmap -sV 192.168.0.1"
    python3 kali_exec_approvals.py --audit --last 20
    python3 kali_exec_approvals.py --sync   # Write rules to exec-approvals.json
    python3 kali_exec_approvals.py --stats

    # Python API
    from kali_exec_approvals import ExecApprovalManager
    eam = ExecApprovalManager()
    eam.add_rule("nmap *", "allow", description="Network scanning")
    decision = eam.check("nmap -sV 192.168.0.1")  # returns 'allow'
    eam.sync_to_json()  # writes to exec-approvals.json
"""

import json
import sqlite3
import fnmatch
import sys
import argparse
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
OPENCLAW_DIR = Path.home() / '.openclaw'
EXEC_APPROVALS_JSON = OPENCLAW_DIR / 'exec-approvals.json'
PUSH_SCRIPT = WORKSPACE / 'dashboard' / 'kali_push.sh'


class ExecApprovalManager:
    """Tiered execution approval with audit trail."""

    def __init__(self):
        self._ensure_tables()

    def _ensure_tables(self):
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.executescript('''
                CREATE TABLE IF NOT EXISTS kali_exec_rules (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    pattern TEXT UNIQUE NOT NULL,
                    tier TEXT NOT NULL CHECK(tier IN ('allow', 'deny', 'ask')),
                    description TEXT,
                    agent TEXT DEFAULT '*',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    hit_count INTEGER DEFAULT 0,
                    last_hit_at DATETIME
                );

                CREATE TABLE IF NOT EXISTS kali_exec_audit (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    command TEXT NOT NULL,
                    agent TEXT DEFAULT '*',
                    matched_rule TEXT,
                    decision TEXT NOT NULL,
                    detail TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE INDEX IF NOT EXISTS idx_exec_rules_pattern
                    ON kali_exec_rules(pattern);
                CREATE INDEX IF NOT EXISTS idx_exec_audit_time
                    ON kali_exec_audit(created_at);
                CREATE INDEX IF NOT EXISTS idx_exec_audit_decision
                    ON kali_exec_audit(decision);
            ''')

    def _now(self):
        return datetime.now().strftime('%Y-%m-%d %H:%M:%S')

    def add_rule(self, pattern, tier, description=None, agent='*'):
        """Add or update an approval rule."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.execute(
                """INSERT INTO kali_exec_rules (pattern, tier, description, agent, updated_at)
                   VALUES (?, ?, ?, ?, ?)
                   ON CONFLICT(pattern) DO UPDATE SET
                       tier = excluded.tier,
                       description = excluded.description,
                       agent = excluded.agent,
                       updated_at = excluded.updated_at""",
                (pattern, tier, description, agent, self._now())
            )
        return True

    def remove_rule(self, pattern):
        """Remove a rule by pattern."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            cursor = conn.execute(
                "DELETE FROM kali_exec_rules WHERE pattern = ?", (pattern,)
            )
            return cursor.rowcount > 0

    def list_rules(self):
        """List all rules."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            rows = conn.execute(
                "SELECT * FROM kali_exec_rules ORDER BY tier, pattern"
            ).fetchall()
            return [dict(r) for r in rows]

    def check(self, command, agent='*'):
        """Check a command against rules. Returns 'allow', 'deny', or 'ask'.
        Rules are checked in order: deny first, then ask, then allow.
        If no rule matches, defaults to 'allow' (matching current behavior)."""

        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            rules = conn.execute(
                "SELECT * FROM kali_exec_rules WHERE agent IN (?, '*') ORDER BY tier",
                (agent,)
            ).fetchall()

            matched_rule = None
            decision = 'allow'  # default: match current wildcard behavior

            # Check deny rules first (highest priority)
            for rule in rules:
                if rule['tier'] == 'deny' and fnmatch.fnmatch(command, rule['pattern']):
                    matched_rule = rule['pattern']
                    decision = 'deny'
                    break

            # Then ask rules
            if decision == 'allow':
                for rule in rules:
                    if rule['tier'] == 'ask' and fnmatch.fnmatch(command, rule['pattern']):
                        matched_rule = rule['pattern']
                        decision = 'ask'
                        break

            # Then explicit allow rules (for hit counting)
            if decision == 'allow':
                for rule in rules:
                    if rule['tier'] == 'allow' and fnmatch.fnmatch(command, rule['pattern']):
                        matched_rule = rule['pattern']
                        break

            # Log the audit
            conn.execute(
                """INSERT INTO kali_exec_audit (command, agent, matched_rule, decision)
                   VALUES (?, ?, ?, ?)""",
                (command, agent, matched_rule, decision)
            )

            # Update hit count
            if matched_rule:
                conn.execute(
                    """UPDATE kali_exec_rules
                       SET hit_count = hit_count + 1, last_hit_at = ?
                       WHERE pattern = ?""",
                    (self._now(), matched_rule)
                )

            return decision

    def audit(self, last=20, decision=None):
        """Get audit log entries."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            query = "SELECT * FROM kali_exec_audit"
            params = []
            if decision:
                query += " WHERE decision = ?"
                params.append(decision)
            query += " ORDER BY created_at DESC LIMIT ?"
            params.append(last)
            rows = conn.execute(query, params).fetchall()
            return [dict(r) for r in rows]

    def stats(self):
        """Get approval statistics."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            total = conn.execute("SELECT COUNT(*) as c FROM kali_exec_audit").fetchone()['c']
            by_decision = conn.execute(
                "SELECT decision, COUNT(*) as c FROM kali_exec_audit GROUP BY decision"
            ).fetchall()
            rule_count = conn.execute("SELECT COUNT(*) as c FROM kali_exec_rules").fetchone()['c']
            top_denied = conn.execute(
                """SELECT command, COUNT(*) as c FROM kali_exec_audit
                   WHERE decision = 'deny' GROUP BY command ORDER BY c DESC LIMIT 5"""
            ).fetchall()

            return {
                'total_checks': total,
                'by_decision': {r['decision']: r['c'] for r in by_decision},
                'rule_count': rule_count,
                'top_denied': [dict(r) for r in top_denied]
            }

    def sync_to_json(self):
        """Sync SQLite rules back to exec-approvals.json so OpenClaw reads them."""
        # Read existing JSON to preserve socket config
        existing = {}
        if EXEC_APPROVALS_JSON.exists():
            try:
                existing = json.loads(EXEC_APPROVALS_JSON.read_text())
            except Exception:
                pass

        # Build allowlist from our 'allow' rules
        rules = self.list_rules()
        allow_patterns = [
            {"pattern": r['pattern'], "lastUsedAt": int(datetime.now().timestamp() * 1000)}
            for r in rules if r['tier'] == 'allow'
        ]

        # If no explicit allow rules, keep the wildcard (backward compat)
        if not allow_patterns:
            allow_patterns = [{"pattern": "*", "lastUsedAt": int(datetime.now().timestamp() * 1000)}]

        # Preserve existing structure, update agents
        existing.setdefault('version', 1)
        existing.setdefault('socket', {})
        existing.setdefault('defaults', {})
        existing['agents'] = {"*": {"allowlist": allow_patterns}}

        EXEC_APPROVALS_JSON.write_text(json.dumps(existing, indent=2))
        return len(allow_patterns)

    def restore_from_json(self):
        """Import rules from exec-approvals.json into SQLite (one-time migration)."""
        if not EXEC_APPROVALS_JSON.exists():
            return 0

        data = json.loads(EXEC_APPROVALS_JSON.read_text())
        count = 0
        for agent, config in data.get('agents', {}).items():
            for entry in config.get('allowlist', []):
                pattern = entry.get('pattern', '')
                if pattern:
                    self.add_rule(pattern, 'allow', description='Imported from exec-approvals.json', agent=agent)
                    count += 1
        return count


# === CLI Interface ===
def main():
    parser = argparse.ArgumentParser(description='Kali Exec Approval Manager')
    parser.add_argument('--add-rule', metavar='PATTERN', help='Add/update a rule pattern')
    parser.add_argument('tier', nargs='?', choices=['allow', 'deny', 'ask'],
                        help='Rule tier (with --add-rule)')
    parser.add_argument('--desc', metavar='DESC', help='Rule description')
    parser.add_argument('--agent', default='*', help='Agent name (default: *)')
    parser.add_argument('--remove-rule', metavar='PATTERN', help='Remove a rule')
    parser.add_argument('--list-rules', action='store_true', help='List all rules')
    parser.add_argument('--check', metavar='CMD', help='Check a command against rules')
    parser.add_argument('--audit', action='store_true', help='Show audit log')
    parser.add_argument('--last', type=int, default=20, help='Number of audit entries')
    parser.add_argument('--decision', choices=['allow', 'deny', 'ask'],
                        help='Filter audit by decision')
    parser.add_argument('--stats', action='store_true', help='Show statistics')
    parser.add_argument('--sync', action='store_true', help='Sync rules to exec-approvals.json')
    parser.add_argument('--import-json', action='store_true',
                        help='Import existing exec-approvals.json into SQLite')
    parser.add_argument('--seed-defaults', action='store_true',
                        help='Add sensible default rules')

    args = parser.parse_args()
    eam = ExecApprovalManager()

    if args.add_rule:
        if not args.tier:
            print("❌ Must specify tier: allow, deny, or ask")
            sys.exit(1)
        eam.add_rule(args.add_rule, args.tier, description=args.desc, agent=args.agent)
        print(f"✅ Rule added: '{args.add_rule}' → {args.tier}")

    elif args.remove_rule:
        if eam.remove_rule(args.remove_rule):
            print(f"✅ Rule removed: '{args.remove_rule}'")
        else:
            print(f"❌ Rule not found: '{args.remove_rule}'")

    elif args.list_rules:
        rules = eam.list_rules()
        if not rules:
            print("No rules configured. Run --seed-defaults to add sensible defaults.")
        for r in rules:
            emoji = {'allow': '✅', 'deny': '🚫', 'ask': '❓'}.get(r['tier'], '?')
            hits = f"({r['hit_count']} hits)" if r['hit_count'] else ""
            desc = f" — {r['description']}" if r.get('description') else ""
            print(f"  {emoji} [{r['tier']:5s}] {r['pattern']}{desc} {hits}")

    elif args.check:
        decision = eam.check(args.check, agent=args.agent)
        emoji = {'allow': '✅', 'deny': '🚫', 'ask': '❓'}[decision]
        print(f"{emoji} {decision}: {args.check}")

    elif args.audit:
        entries = eam.audit(last=args.last, decision=args.decision)
        if not entries:
            print("No audit entries.")
        for e in entries:
            emoji = {'allow': '✅', 'deny': '🚫', 'ask': '❓'}.get(e['decision'], '?')
            rule = f" (rule: {e['matched_rule']})" if e.get('matched_rule') else ""
            print(f"  [{e['created_at']}] {emoji} {e['decision']}: {e['command'][:60]}{rule}")

    elif args.stats:
        s = eam.stats()
        print(f"Total checks: {s['total_checks']}")
        print(f"Rules: {s['rule_count']}")
        for d, c in s['by_decision'].items():
            print(f"  {d}: {c}")
        if s['top_denied']:
            print("Top denied:")
            for d in s['top_denied']:
                print(f"  🚫 {d['command'][:60]} ({d['c']}x)")

    elif args.sync:
        count = eam.sync_to_json()
        print(f"✅ Synced {count} allow rule(s) to {EXEC_APPROVALS_JSON}")

    elif args.import_json:
        count = eam.restore_from_json()
        print(f"✅ Imported {count} rule(s) from exec-approvals.json")

    elif args.seed_defaults:
        defaults = [
            ("nmap *", "allow", "Network scanning"),
            ("nikto *", "allow", "Web vulnerability scanning"),
            ("curl *", "allow", "HTTP requests"),
            ("wget *", "allow", "File downloads"),
            ("python3 *", "allow", "Python scripts"),
            ("php *", "allow", "PHP scripts"),
            ("git *", "allow", "Git operations"),
            ("apt list *", "allow", "Package listing"),
            ("apt show *", "allow", "Package info"),
            ("systemctl status *", "allow", "Service status checks"),
            ("cat *", "allow", "File reading"),
            ("ls *", "allow", "Directory listing"),
            ("find *", "allow", "File search"),
            ("grep *", "allow", "Text search"),
            ("sqlite3 *", "allow", "Database queries"),
            ("apt install *", "ask", "Package installation"),
            ("apt remove *", "ask", "Package removal"),
            ("apt upgrade *", "ask", "System upgrade"),
            ("systemctl start *", "ask", "Starting services"),
            ("systemctl stop *", "ask", "Stopping services"),
            ("systemctl restart *", "ask", "Restarting services"),
            ("pip install *", "ask", "Python package installation"),
            ("rm -rf /*", "deny", "Recursive root deletion"),
            ("rm -rf /home/*", "deny", "Home directory wipe"),
            ("mkfs *", "deny", "Filesystem formatting"),
            ("dd if=* of=/dev/*", "deny", "Raw disk writes"),
            (":(){:|:&};:", "deny", "Fork bomb"),
            ("chmod -R 777 /*", "deny", "Recursive world-writable root"),
        ]
        for pattern, tier, desc in defaults:
            eam.add_rule(pattern, tier, description=desc)
        print(f"✅ Seeded {len(defaults)} default rules")
        # Auto-sync
        eam.sync_to_json()
        print(f"✅ Synced to {EXEC_APPROVALS_JSON}")

    else:
        parser.print_help()


if __name__ == '__main__':
    main()
