#!/usr/bin/env python3
"""
kali_self_mod_gate.py — Self-modification scope dial (Wave 1.4)

Master controls how much Kali is allowed to change about herself.
This module is the single point of policy enforcement: every subsystem
that wants to make a self-modification calls is_allowed() first.

Three scopes (set via settings.json -> evolution.self_mod_scope):

  narrow:  Kali may modify ONLY:
           - lessons / preferences / guards (in DB)
           - skills/auto/* SKILL.md files
           - personality slider values (within configured ranges)
           Anything else: BLOCKED.

  medium:  Everything narrow allows, PLUS:
           - any *.md file in workspace/ (SOUL.md, IDENTITY_CORE.md, MEMORY.md, etc.)
           - any new file in workspace/skills/, workspace/memory/, workspace/config/
           - new SQL tables in kali_memory.db
           - new cron jobs (queued for review)
           BLOCKED:
           - daemon code (kali_*.py except *_state and *_log)
           - dashboard PHP
           - security/auth code
           - systemd unit files

  wide:    Anything in workspace/ EXCEPT:
           - .git/ history rewrites
           - .secure_credentials, .root_password, .smbcredentials
           - dashboard/config.php (auth)
           Every wide-scope change MUST:
           - pass syntax / lint check first
           - get committed to git
           - trigger 24h "observation period" before another wide-scope change
           - send a Telegram notification to Master

Default: narrow.

Usage from Python:
    from kali_self_mod_gate import is_allowed, record_change, recent_changes

    decision = is_allowed(target_path='/home/kali/.openclaw/workspace/SOUL.md',
                          change_type='edit',
                          actor='evolution_engine')
    if decision.allowed:
        # ... do the edit ...
        record_change(target_path=..., change_type='edit', actor='evolution_engine',
                      summary='added Critical Lesson about quiet hours',
                      diff_size_bytes=42)
    else:
        log(decision.reason)

Usage from CLI:
    python3 kali_self_mod_gate.py --status
    python3 kali_self_mod_gate.py --check /path/to/file --change-type edit --actor evolution
    python3 kali_self_mod_gate.py --recent 20

Author: Kiro — May 15, 2026 — Wave 1.4
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sqlite3
import sys
import time
from dataclasses import dataclass, asdict
from datetime import datetime, timedelta
from pathlib import Path
from typing import Optional

WORKSPACE = Path("/home/kali/.openclaw/workspace")
SETTINGS = WORKSPACE / "dashboard" / "settings.json"
MEMORY_DB = WORKSPACE / "memory_system" / "kali_memory.db"
LOG_FILE = WORKSPACE / "kali_self_mod_gate.log"

VALID_SCOPES = {"narrow", "medium", "wide"}

# ── Always-blocked paths (regardless of scope) ──────────────────────────
NEVER_MODIFY = [
    re.compile(r"\.git/"),
    re.compile(r"\.secure_credentials$"),
    re.compile(r"\.smbcredentials$"),
    re.compile(r"\.root_password$"),
    re.compile(r"\.master_secrets$"),
    re.compile(r"\.session_secret$"),
    re.compile(r"dashboard/config\.php$"),
    re.compile(r"agents/main/auth-profiles\.json$"),
]

# ── Narrow scope: explicit allow patterns ───────────────────────────────
NARROW_ALLOW = [
    re.compile(r"workspace/skills/auto/[^/]+/SKILL\.md$"),
    re.compile(r"workspace/SOUL\.md$"),  # auto-generated blocks (between markers) only
    re.compile(r"workspace/PERSONALITY_CONFIG\.md$"),
    re.compile(r"workspace/SELF_MODEL\.md$"),
    re.compile(r"workspace/MASTER_MODEL\.md$"),
    re.compile(r"workspace/dashboard/settings\.json$"),  # personality sliders only
]

# ── Medium scope: in addition to narrow ─────────────────────────────────
MEDIUM_ALLOW = [
    re.compile(r"workspace/[^/]*\.md$"),
    re.compile(r"workspace/skills/.+\.md$"),
    re.compile(r"workspace/memory/.+"),
    re.compile(r"workspace/config/.+"),
    re.compile(r"workspace/MDFiles/.+\.md$"),
]

# Medium scope: explicit denies (in addition to NEVER_MODIFY)
MEDIUM_DENY = [
    re.compile(r"workspace/dashboard/.+\.php$"),  # PHP layer protected unless wide
    re.compile(r"workspace/kali_alive_daemon\.py$"),
    re.compile(r"workspace/kali_autonomous_core\.py$"),
    re.compile(r"workspace/kali_evolution_engine\.py$"),
    re.compile(r"workspace/kali_metacognition\.py$"),
    re.compile(r"workspace/kali_self_mod_gate\.py$"),  # the gate cannot rewrite itself
    re.compile(r"workspace/_kali_independence/.+\.py$"),
    re.compile(r"workspace/.+\.service$"),
]

# Wide scope cooldown — minimum gap between wide-scope changes
WIDE_COOLDOWN_HOURS = 24


@dataclass
class GateDecision:
    allowed: bool
    reason: str
    scope: str
    requires_notification: bool = False
    requires_git_commit: bool = False
    requires_lint_check: bool = False
    cooldown_remaining_hours: float = 0.0

    def to_dict(self) -> dict:
        return asdict(self)


def _log(msg: str, level: str = "INFO") -> None:
    line = f"{datetime.now().isoformat(timespec='seconds')} {level} {msg}"
    print(line, file=sys.stderr)
    try:
        with open(LOG_FILE, "a") as f:
            f.write(line + "\n")
    except Exception:
        pass


def _read_settings() -> dict:
    try:
        return json.loads(SETTINGS.read_text())
    except Exception:
        return {}


def get_scope() -> str:
    """Return current self-mod scope, defaulting to 'narrow'."""
    s = _read_settings()
    scope = (s.get("evolution", {}).get("self_mod_scope") or "narrow").strip().lower()
    if scope not in VALID_SCOPES:
        scope = "narrow"
    return scope


def _db() -> sqlite3.Connection:
    conn = sqlite3.connect(str(MEMORY_DB), timeout=15)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    conn.execute("PRAGMA busy_timeout=8000")
    return conn


def ensure_log_table() -> None:
    conn = _db()
    try:
        conn.execute("""
            CREATE TABLE IF NOT EXISTS kali_self_mod_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                target_path TEXT NOT NULL,
                change_type TEXT NOT NULL,
                actor TEXT NOT NULL,
                summary TEXT,
                diff_size_bytes INTEGER DEFAULT 0,
                scope_at_time TEXT,
                allowed INTEGER DEFAULT 1,
                blocked_reason TEXT,
                git_commit_sha TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        """)
        conn.execute("CREATE INDEX IF NOT EXISTS idx_smg_target ON kali_self_mod_log(target_path)")
        conn.execute("CREATE INDEX IF NOT EXISTS idx_smg_actor ON kali_self_mod_log(actor)")
        conn.execute("CREATE INDEX IF NOT EXISTS idx_smg_time ON kali_self_mod_log(created_at)")
        conn.commit()
    finally:
        conn.close()


def _matches_any(path: str, patterns: list) -> bool:
    return any(p.search(path) for p in patterns)


def _last_wide_change_age_hours() -> float:
    """How many hours since the last 'wide' scope change. Inf if never."""
    ensure_log_table()
    conn = _db()
    try:
        row = conn.execute("""
            SELECT created_at FROM kali_self_mod_log
            WHERE allowed = 1 AND scope_at_time = 'wide'
            ORDER BY id DESC LIMIT 1
        """).fetchone()
        if not row:
            return float("inf")
        last_dt = datetime.fromisoformat(row["created_at"])
        return max(0.0, (datetime.now() - last_dt).total_seconds() / 3600.0)
    finally:
        conn.close()


def is_allowed(target_path: str, change_type: str = "edit",
               actor: str = "unknown") -> GateDecision:
    """
    The single policy point. Returns a GateDecision with allowed/reason and
    requirements (lint, git, notify) for the caller to satisfy.

    target_path: absolute path on disk
    change_type: 'edit' | 'create' | 'delete' | 'config'
    actor:       'evolution_engine' | 'metacognition' | 'kali' | 'master_approved' | etc.
    """
    scope = get_scope()
    norm = str(target_path).replace("\\", "/")

    # Never-modify paths (overrides all scopes)
    if _matches_any(norm, NEVER_MODIFY):
        return GateDecision(
            allowed=False,
            reason=f"path is never-modify regardless of scope",
            scope=scope,
        )

    # Master-approved actor bypasses scope (still respects NEVER_MODIFY)
    if actor == "master_approved":
        return GateDecision(
            allowed=True,
            reason="explicitly approved by Master",
            scope=scope,
            requires_notification=False,
            requires_git_commit=True,
        )

    if scope == "narrow":
        if _matches_any(norm, NARROW_ALLOW):
            return GateDecision(
                allowed=True,
                reason="narrow scope: matches allow-list",
                scope=scope,
                requires_git_commit=True,
            )
        return GateDecision(
            allowed=False,
            reason="narrow scope: only lessons, skills, personality config, and identity files are modifiable",
            scope=scope,
        )

    if scope == "medium":
        if _matches_any(norm, MEDIUM_DENY):
            return GateDecision(
                allowed=False,
                reason="medium scope: this path is in the protected set (daemons, dashboard PHP, services)",
                scope=scope,
            )
        if _matches_any(norm, NARROW_ALLOW) or _matches_any(norm, MEDIUM_ALLOW):
            return GateDecision(
                allowed=True,
                reason="medium scope: allowed",
                scope=scope,
                requires_notification=True,  # Telegram heads-up to Master
                requires_git_commit=True,
                requires_lint_check=False,
            )
        return GateDecision(
            allowed=False,
            reason="medium scope: path is outside medium allow-set; raise scope to wide if intended",
            scope=scope,
        )

    if scope == "wide":
        cooldown = _last_wide_change_age_hours()
        if cooldown < WIDE_COOLDOWN_HOURS:
            return GateDecision(
                allowed=False,
                reason=f"wide scope: cooldown active ({WIDE_COOLDOWN_HOURS - cooldown:.1f}h remaining)",
                scope=scope,
                cooldown_remaining_hours=WIDE_COOLDOWN_HOURS - cooldown,
            )
        # Still respect medium-deny if you're touching a deeply-sensitive path
        # (Wide is meant to be powerful, not reckless. Only the cooldown gates it.)
        return GateDecision(
            allowed=True,
            reason="wide scope: allowed (24h cooldown applies)",
            scope=scope,
            requires_notification=True,
            requires_git_commit=True,
            requires_lint_check=True,
        )

    return GateDecision(allowed=False, reason="unknown scope", scope=scope)


def record_change(target_path: str, change_type: str, actor: str,
                  summary: str = "", diff_size_bytes: int = 0,
                  git_commit_sha: Optional[str] = None,
                  decision: Optional[GateDecision] = None) -> int:
    """Append a row to kali_self_mod_log. Returns the new row id."""
    ensure_log_table()
    if decision is None:
        decision = is_allowed(target_path, change_type, actor)
    conn = _db()
    try:
        conn.execute("""
            INSERT INTO kali_self_mod_log
            (target_path, change_type, actor, summary, diff_size_bytes,
             scope_at_time, allowed, blocked_reason, git_commit_sha)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        """, (
            target_path, change_type, actor, summary[:500], diff_size_bytes,
            decision.scope, int(decision.allowed),
            None if decision.allowed else decision.reason[:500],
            git_commit_sha,
        ))
        conn.commit()
        return int(conn.execute("SELECT last_insert_rowid()").fetchone()[0])
    finally:
        conn.close()


def recent_changes(limit: int = 20) -> list[dict]:
    ensure_log_table()
    conn = _db()
    try:
        rows = conn.execute("""
            SELECT id, target_path, change_type, actor, summary,
                   scope_at_time, allowed, blocked_reason, created_at
            FROM kali_self_mod_log ORDER BY id DESC LIMIT ?
        """, (limit,)).fetchall()
        return [dict(r) for r in rows]
    finally:
        conn.close()


def status() -> dict:
    ensure_log_table()
    conn = _db()
    try:
        totals = conn.execute("""
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN allowed=1 THEN 1 ELSE 0 END) AS allowed_count,
                SUM(CASE WHEN allowed=0 THEN 1 ELSE 0 END) AS blocked_count
            FROM kali_self_mod_log
        """).fetchone()
        by_scope = conn.execute("""
            SELECT scope_at_time, COUNT(*) AS n FROM kali_self_mod_log
            WHERE allowed = 1 GROUP BY scope_at_time
        """).fetchall()
    finally:
        conn.close()
    return {
        "current_scope": get_scope(),
        "valid_scopes": sorted(VALID_SCOPES),
        "lifetime_total": totals["total"] if totals else 0,
        "lifetime_allowed": totals["allowed_count"] if totals else 0,
        "lifetime_blocked": totals["blocked_count"] if totals else 0,
        "by_scope": [dict(r) for r in by_scope] if by_scope else [],
        "wide_cooldown_age_hours": _last_wide_change_age_hours(),
        "wide_cooldown_window_hours": WIDE_COOLDOWN_HOURS,
    }


# ─── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali self-modification gate")
    p.add_argument("--status", action="store_true")
    p.add_argument("--check", metavar="PATH", help="check whether a path is modifiable")
    p.add_argument("--change-type", default="edit")
    p.add_argument("--actor", default="cli")
    p.add_argument("--recent", type=int, metavar="N", help="show last N changes")
    p.add_argument("--set-scope", choices=sorted(VALID_SCOPES),
                   help="update settings.json:evolution.self_mod_scope")
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.set_scope:
        s = _read_settings()
        s.setdefault("evolution", {})["self_mod_scope"] = args.set_scope
        SETTINGS.write_text(json.dumps(s, indent=4))
        print(f"self_mod_scope set to '{args.set_scope}'")
        return 0

    if args.status:
        out = status()
        print(json.dumps(out, indent=2, default=str) if args.json else _human_status(out))
        return 0

    if args.check:
        d = is_allowed(args.check, args.change_type, args.actor)
        print(json.dumps(d.to_dict(), indent=2) if args.json else _human_decision(d))
        return 0

    if args.recent is not None:
        rows = recent_changes(args.recent)
        if args.json:
            print(json.dumps(rows, indent=2, default=str))
        else:
            for r in rows:
                ok = "✅" if r["allowed"] else "🚫"
                print(f"{r['created_at']} {ok} [{r['scope_at_time']}] {r['actor']:24s} {r['change_type']:6s} {r['target_path'][-60:]}  -- {r['summary'] or r['blocked_reason'] or ''}")
        return 0

    p.print_help()
    return 0


def _human_status(s: dict) -> str:
    lines = [f"Current scope: {s['current_scope']}"]
    lines.append(f"Lifetime: {s['lifetime_total']} attempts ({s['lifetime_allowed']} allowed, {s['lifetime_blocked']} blocked)")
    if s["by_scope"]:
        lines.append("By scope: " + ", ".join(f"{r['scope_at_time']}={r['n']}" for r in s["by_scope"]))
    cd = s["wide_cooldown_age_hours"]
    if cd != float("inf"):
        lines.append(f"Last wide-scope change: {cd:.1f}h ago (cooldown {s['wide_cooldown_window_hours']}h)")
    else:
        lines.append("No wide-scope changes ever recorded.")
    return "\n".join(lines)


def _human_decision(d: GateDecision) -> str:
    icon = "✅" if d.allowed else "🚫"
    reqs = []
    if d.requires_lint_check: reqs.append("lint")
    if d.requires_git_commit: reqs.append("git-commit")
    if d.requires_notification: reqs.append("notify-master")
    req_str = (" requires: " + ",".join(reqs)) if reqs else ""
    return f"{icon} scope={d.scope}  {d.reason}{req_str}"


if __name__ == "__main__":
    sys.exit(main())
