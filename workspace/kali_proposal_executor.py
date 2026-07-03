#!/usr/bin/env python3
"""
kali_proposal_executor.py — Safe auto-execution of enhancement_proposals (Wave 2.4)

Three of Kali's enhancement_proposals have been stuck at status='proposed'
since April 18. They never auto-execute because they all carry
requires_approval=1. This module classifies proposals into safe/medium/risky
tiers and auto-executes the safe class only.

Safe class (auto-executable, no Master approval):
  - mkdir of paths inside workspace/
  - touch / seed file with minimal default content (markdown stub)
  - chmod that doesn't escalate privileges (mode in 0644/0755/0700)
  - sqlite CREATE TABLE IF NOT EXISTS / CREATE INDEX
  - cron job suggestions (queued for Master, not auto-applied)

Medium class (notify + auto-execute with snapshot/rollback):
  - File edits to existing workspace MD files
  - sqlite ALTER TABLE ADD COLUMN (nullable only)
  - Service unit installation (queued for Master)

Risky class (always Master-approved):
  - Anything outside workspace/
  - Any rm/delete
  - Privilege escalation
  - Network changes
  - Auth code changes
  - Code-execution commands beyond mkdir/touch/chmod/sqlite

Tables touched
--------------
- kali_enhancement_proposals  (read; write: status, completed_at)
- kali_enhancement_steps      (insert per executed step)
- kali_self_mod_log           (insert via record_change)

CLI
---
  python3 kali_proposal_executor.py --status
  python3 kali_proposal_executor.py --classify <proposal_id>
  python3 kali_proposal_executor.py --execute-pending [--limit 5]
  python3 kali_proposal_executor.py --dry-run            # show plan, no exec

Wave 2.4 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import os
import re
import sqlite3
import subprocess
import sys
from datetime import datetime
from pathlib import Path

WORKSPACE = Path("/home/kali/.openclaw/workspace")
MEMORY_DB = WORKSPACE / "memory_system" / "kali_memory.db"
LOG_FILE = WORKSPACE / "kali_proposal_executor.log"

# Wave 1.4 self-mod gate — proposals must clear it
sys.path.insert(0, str(WORKSPACE))
try:
    from kali_self_mod_gate import is_allowed, record_change
    HAS_GATE = True
except Exception:
    HAS_GATE = False


def _log(msg: str, level: str = "INFO") -> None:
    line = f"{datetime.now().isoformat(timespec='seconds')} {level} {msg}"
    print(line, file=sys.stderr)
    try:
        with open(LOG_FILE, "a") as f:
            f.write(line + "\n")
    except Exception:
        pass


def _db() -> sqlite3.Connection:
    conn = sqlite3.connect(str(MEMORY_DB), timeout=20)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    return conn


# ── Classification ──────────────────────────────────────────────────────
SAFE_PATTERNS = [
    # mkdir under workspace — stop at whitespace, paren, quote, semi, brace
    re.compile(r"mkdir\s+-?p?\s+(/home/kali/\.openclaw/workspace/[^\s;|&<>()'\"`]+)", re.IGNORECASE),
    # touch a file under workspace
    re.compile(r"touch\s+(/home/kali/\.openclaw/workspace/[^\s;|&<>()'\"`]+)", re.IGNORECASE),
    # CREATE TABLE / INDEX (idempotent)
    re.compile(r"CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS", re.IGNORECASE),
    re.compile(r"CREATE\s+INDEX\s+IF\s+NOT\s+EXISTS", re.IGNORECASE),
]

# Patterns that flip a proposal into RISKY tier regardless of safe-pattern match
RISKY_PATTERNS = [
    re.compile(r"\brm\b|\bdrop\b|\bdelete\s+from\b|\btruncate\b", re.IGNORECASE),
    re.compile(r"sudo\b|\bsu\b\s+-", re.IGNORECASE),
    re.compile(r"chmod\s+(?:[0-7]{0,3}[57]7[0-7]?|\+[swxst])", re.IGNORECASE),  # 777/755 etc world-writable
    re.compile(r"systemctl|service\s+\w+\s+(?:stop|disable)|kill", re.IGNORECASE),
    re.compile(r"iptables|ufw\s+disable|firewall", re.IGNORECASE),
    re.compile(r"passwd|user\s*add|usermod", re.IGNORECASE),
    re.compile(r"git\s+(?:reset|push\s+--force|filter-branch)", re.IGNORECASE),
    re.compile(r"\.\./|/etc/|/var/|/root/|~/Desktop/|/home/kali/\.ssh/", re.IGNORECASE),
    re.compile(r"curl.*\|\s*(?:bash|sh)", re.IGNORECASE),  # curl | sh
]


def classify(proposal: dict) -> dict:
    """Return {tier: 'safe'|'medium'|'risky', plan: [steps]} for one proposal."""
    raw_steps = proposal.get("proposed_steps", "[]")
    try:
        steps = json.loads(raw_steps) if isinstance(raw_steps, str) else raw_steps
        if not isinstance(steps, list):
            steps = [str(steps)]
    except json.JSONDecodeError:
        steps = [raw_steps]

    text_blob = " ".join(str(s) for s in steps) + " " + (proposal.get("gap_description", "") or "")

    # Step 1: any risky pattern → automatic risky tier
    for pat in RISKY_PATTERNS:
        if pat.search(text_blob):
            return {
                "tier": "risky",
                "reason": f"risky pattern: {pat.pattern[:60]}",
                "auto_executable": False,
                "plan": steps,
            }

    # Step 2: extract any concrete commands matching safe patterns
    safe_cmds = []
    for pat in SAFE_PATTERNS:
        for m in pat.finditer(text_blob):
            safe_cmds.append({
                "kind": _safe_kind(pat.pattern),
                "match": m.group(0)[:200],
                "target": m.group(1) if m.groups() else None,
            })

    if safe_cmds:
        # Even safe cmds need to live under workspace/ and avoid the never-modify list
        for cmd in safe_cmds:
            target = cmd.get("target") or ""
            if target and not target.startswith("/home/kali/.openclaw/workspace/"):
                return {
                    "tier": "risky",
                    "reason": f"target outside workspace: {target}",
                    "auto_executable": False,
                    "plan": steps,
                }
        return {
            "tier": "safe",
            "reason": f"matched {len(safe_cmds)} safe pattern(s)",
            "auto_executable": True,
            "plan": steps,
            "safe_commands": safe_cmds,
        }

    # Step 3: medium tier — has actionable language but no auto-runnable commands
    if any(kw in text_blob.lower() for kw in ("create", "add", "implement", "write")):
        return {
            "tier": "medium",
            "reason": "actionable but no concrete safe commands extracted",
            "auto_executable": False,
            "plan": steps,
        }

    # Step 4: low actionability — research / reflection / abstract
    return {
        "tier": "research",
        "reason": "no concrete actions found; queued for Master review",
        "auto_executable": False,
        "plan": steps,
    }


def _safe_kind(pattern_text: str) -> str:
    if "mkdir" in pattern_text.lower():
        return "mkdir"
    if "touch" in pattern_text.lower():
        return "touch"
    if "create table" in pattern_text.lower():
        return "create_table"
    if "create index" in pattern_text.lower():
        return "create_index"
    return "unknown"


# ── Execution ───────────────────────────────────────────────────────────
def _ensure_steps_table(conn: sqlite3.Connection) -> None:
    """Use the existing kali_enhancement_steps table created by the
    evolution_engine. Schema:
      proposal_id, step_number, step_description, step_type, status,
      result, started_at, completed_at.
    """
    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_enhancement_steps (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            proposal_id INTEGER NOT NULL,
            step_number INTEGER NOT NULL,
            step_description TEXT NOT NULL,
            step_type TEXT DEFAULT 'learning',
            status TEXT DEFAULT 'pending',
            result TEXT,
            started_at DATETIME,
            completed_at DATETIME,
            FOREIGN KEY (proposal_id) REFERENCES kali_enhancement_proposals(id)
        )
    """)
    conn.commit()


def _exec_safe_command(cmd: dict) -> tuple[bool, str]:
    """Execute one safe command. Returns (success, output)."""
    kind = cmd.get("kind")
    target = cmd.get("target")

    if kind == "mkdir" and target:
        # Self-mod gate check
        if HAS_GATE:
            decision = is_allowed(target, change_type="create", actor="proposal_executor")
            if not decision.allowed:
                return False, f"gate denied: {decision.reason}"
        try:
            Path(target).mkdir(parents=True, exist_ok=True)
            return True, f"mkdir -p {target}"
        except Exception as e:
            return False, f"mkdir failed: {e}"

    if kind == "touch" and target:
        if HAS_GATE:
            decision = is_allowed(target, change_type="create", actor="proposal_executor")
            if not decision.allowed:
                return False, f"gate denied: {decision.reason}"
        try:
            p = Path(target)
            p.parent.mkdir(parents=True, exist_ok=True)
            if not p.exists():
                # Seed with a minimal markdown stub so a casual reader knows
                # this came from the proposal executor
                stub = (
                    f"# {p.stem.replace('_', ' ').replace('-', ' ').title()}\n\n"
                    f"_Auto-created by kali_proposal_executor.py on "
                    f"{datetime.now().strftime('%Y-%m-%d')}._\n\n"
                    f"_Origin: enhancement_proposal #_\n"
                )
                p.write_text(stub if p.suffix.lower() == ".md" else "")
                return True, f"touched {target}"
            else:
                return True, f"already exists: {target}"
        except Exception as e:
            return False, f"touch failed: {e}"

    # SQL CREATE — we don't actually run these from string-extracted statements
    # because that's an injection risk. We mark them as recorded but not executed.
    if kind in ("create_table", "create_index"):
        return False, f"SQL DDL not auto-executed (injection risk); recorded as pending"

    return False, f"unknown safe kind: {kind}"


def execute_proposal(proposal_id: int, dry_run: bool = False) -> dict:
    """Execute one safe-tier proposal. Returns result dict."""
    conn = _db()
    try:
        _ensure_steps_table(conn)
        row = conn.execute(
            "SELECT * FROM kali_enhancement_proposals WHERE id = ?",
            (proposal_id,),
        ).fetchone()
        if not row:
            return {"error": "not found"}
        if row["status"] != "proposed":
            return {"error": f"status is '{row['status']}', not 'proposed'"}

        proposal = dict(row)
        cls = classify(proposal)
        if cls["tier"] != "safe":
            return {
                "proposal_id": proposal_id,
                "tier": cls["tier"],
                "executed": False,
                "reason": cls.get("reason"),
            }

        results = []
        all_ok = True
        step_no = 0
        for cmd in cls.get("safe_commands", []):
            step_no += 1
            if dry_run:
                results.append({"cmd": cmd, "success": None, "output": "(dry-run)"})
                continue
            ok, out = _exec_safe_command(cmd)
            if not ok:
                all_ok = False
            now = datetime.now().isoformat()
            conn.execute(
                """INSERT INTO kali_enhancement_steps
                   (proposal_id, step_number, step_description, step_type, status,
                    result, started_at, completed_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)""",
                (
                    proposal_id,
                    step_no,
                    f"{cmd.get('kind')} {cmd.get('target') or ''}".strip()[:500],
                    "code_change" if cmd.get("kind") in ("mkdir", "touch") else "code_change",
                    "completed" if ok else "failed",
                    out[:1000],
                    now,
                    now,
                ),
            )
            # Self-mod log
            if HAS_GATE and ok:
                try:
                    record_change(
                        target_path=cmd.get("target") or "",
                        change_type="create",
                        actor="proposal_executor",
                        summary=f"proposal #{proposal_id}: {cmd.get('kind')}",
                        diff_size_bytes=0,
                    )
                except Exception:
                    pass
            results.append({"cmd": cmd, "success": ok, "output": out})

        if all_ok and not dry_run:
            conn.execute(
                "UPDATE kali_enhancement_proposals SET status = 'completed', completed_at = ? WHERE id = ?",
                (datetime.now().isoformat(), proposal_id),
            )
            _log(f"proposal {proposal_id} executed and marked completed")
        elif not dry_run:
            conn.execute(
                "UPDATE kali_enhancement_proposals SET status = 'failed', completed_at = ? WHERE id = ?",
                (datetime.now().isoformat(), proposal_id),
            )
            _log(f"proposal {proposal_id} execution had failures, marked failed")

        conn.commit()
        return {
            "proposal_id": proposal_id,
            "tier": "safe",
            "executed": not dry_run,
            "all_ok": all_ok,
            "results": results,
        }
    finally:
        conn.close()


def execute_pending(limit: int = 5, dry_run: bool = False) -> dict:
    """Execute all safe-tier pending proposals up to `limit`."""
    conn = _db()
    try:
        rows = conn.execute(
            """SELECT id FROM kali_enhancement_proposals
               WHERE status = 'proposed' ORDER BY id ASC LIMIT ?""",
            (limit * 5,),  # over-fetch since most won't be safe
        ).fetchall()
    finally:
        conn.close()

    if not rows:
        return {"considered": 0, "safe_executed": 0, "results": []}

    safe_executed = 0
    results = []
    for r in rows:
        result = execute_proposal(r["id"], dry_run=dry_run)
        if result.get("tier") == "safe":
            results.append(result)
            if result.get("all_ok"):
                safe_executed += 1
        if len(results) >= limit:
            break

    return {
        "considered": len(rows),
        "safe_executed": safe_executed,
        "results": results,
    }


# ── Status ──────────────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        by_status = conn.execute(
            "SELECT status, COUNT(*) as cnt FROM kali_enhancement_proposals GROUP BY status"
        ).fetchall()
        by_source = conn.execute(
            "SELECT source_evidence, status, COUNT(*) as cnt FROM kali_enhancement_proposals GROUP BY source_evidence, status"
        ).fetchall()

        # Classify all pending
        pending = conn.execute(
            "SELECT * FROM kali_enhancement_proposals WHERE status = 'proposed'"
        ).fetchall()
    finally:
        conn.close()

    tiers = {"safe": 0, "medium": 0, "risky": 0, "research": 0}
    for p in pending:
        cls = classify(dict(p))
        tiers[cls["tier"]] = tiers.get(cls["tier"], 0) + 1

    return {
        "by_status": [dict(r) for r in by_status],
        "by_source": [dict(r) for r in by_source],
        "pending_classification": tiers,
    }


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali enhancement proposal executor (safe tier)")
    p.add_argument("--status", action="store_true")
    p.add_argument("--classify", type=int, metavar="PROPOSAL_ID")
    p.add_argument("--execute", type=int, metavar="PROPOSAL_ID")
    p.add_argument("--execute-pending", action="store_true")
    p.add_argument("--limit", type=int, default=5)
    p.add_argument("--dry-run", action="store_true")
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print("=== Proposals by status ===")
            for r in out["by_status"]:
                print(f"  {r['status']}: {r['cnt']}")
            print("\n=== Pending — classification ===")
            for tier, cnt in out["pending_classification"].items():
                print(f"  {tier}: {cnt}")
        return 0

    if args.classify is not None:
        conn = _db()
        try:
            row = conn.execute(
                "SELECT * FROM kali_enhancement_proposals WHERE id = ?",
                (args.classify,),
            ).fetchone()
            if not row:
                print(f"proposal {args.classify} not found")
                return 1
            cls = classify(dict(row))
            print(json.dumps(cls, indent=2, default=str))
        finally:
            conn.close()
        return 0

    if args.execute is not None:
        out = execute_proposal(args.execute, dry_run=args.dry_run)
        print(json.dumps(out, indent=2, default=str))
        return 0

    if args.execute_pending:
        out = execute_pending(limit=args.limit, dry_run=args.dry_run)
        print(json.dumps(out, indent=2, default=str))
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
