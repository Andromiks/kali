#!/usr/bin/env python3
"""
KALI PENDING PLANS — Plan Approval System
==========================================
When Kali wants to take a high-risk or irreversible action, she creates a
pending plan and waits for Master's approval via the dashboard.

This extends kali_exec_approvals.py — the exec approval system handles
pattern-based rules (allow/deny/ask), while this module handles the
structured plan generation and approval workflow for 'ask'-tier actions.

Usage (Python API):
    from kali_pending_plans import PendingPlans
    pp = PendingPlans()

    plan_id = pp.create_plan(
        action="Delete old backup files",
        steps=["List files matching old_*", "Verify no critical files", "Delete matches"],
        reason="Master requested cleanup of /mnt/backup_share/old_*",
        risks="Files cannot be recovered without external backup",
        reversible=False,
        scope="~2.3 GB across 47 files"
    )

    status = pp.wait_for_approval(plan_id, timeout_seconds=300)
    if status == 'approved':
        # execute the action
    elif status == 'rejected':
        # cancel
    elif status == 'timeout':
        # Master not available — wait

Usage (CLI):
    python3 kali_pending_plans.py --create --action "Delete backups" --reason "Cleanup"
    python3 kali_pending_plans.py --list
    python3 kali_pending_plans.py --status <plan_id>
    python3 kali_pending_plans.py --approve <plan_id>
    python3 kali_pending_plans.py --reject <plan_id> --note "Too risky"
    python3 kali_pending_plans.py --expire          # Expire old pending plans
"""

import json
import sqlite3
import hashlib
import time
import sys
import argparse
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE  = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB  = WORKSPACE / 'memory_system' / 'kali_memory.db'
PUSH_SCRIPT = WORKSPACE / 'dashboard' / 'kali_push.sh'

PLAN_EXPIRY_HOURS   = 24   # auto-expire pending plans after this long
POLL_INTERVAL_SEC   = 10   # how often wait_for_approval checks DB


class PendingPlans:

    def __init__(self):
        self._ensure_table()

    def _ensure_table(self):
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.executescript('''
                CREATE TABLE IF NOT EXISTS kali_pending_plans (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    plan_id TEXT UNIQUE NOT NULL,
                    action TEXT NOT NULL,
                    steps TEXT,
                    reason TEXT,
                    risks TEXT,
                    reversible INTEGER DEFAULT 0,
                    scope TEXT,
                    status TEXT DEFAULT 'pending',
                    master_note TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    resolved_at DATETIME,
                    expires_at DATETIME
                );
                CREATE INDEX IF NOT EXISTS idx_plans_status
                    ON kali_pending_plans(status);
                CREATE INDEX IF NOT EXISTS idx_plans_created
                    ON kali_pending_plans(created_at);
            ''')

    def _now(self):
        return datetime.now().strftime('%Y-%m-%d %H:%M:%S')

    def _plan_id(self, action: str) -> str:
        h = hashlib.md5(f"{action}{time.time()}".encode()).hexdigest()[:10]
        return f"plan_{h}"

    def create_plan(self, action: str, steps: list = None, reason: str = '',
                    risks: str = '', reversible: bool = False, scope: str = '') -> str:
        """Create a pending plan. Returns plan_id."""
        plan_id  = self._plan_id(action)
        expires  = (datetime.now() + timedelta(hours=PLAN_EXPIRY_HOURS)).strftime('%Y-%m-%d %H:%M:%S')

        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.execute('''
                INSERT INTO kali_pending_plans
                    (plan_id, action, steps, reason, risks, reversible, scope, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ''', (
                plan_id, action,
                json.dumps(steps or []),
                reason, risks,
                1 if reversible else 0,
                scope, expires
            ))

        # Notify Master via push
        self._notify(plan_id, action, steps, reason, risks, reversible, scope)
        return plan_id

    def _notify(self, plan_id, action, steps, reason, risks, reversible, scope):
        """Send a Telegram/dashboard notification about the pending plan."""
        rev_label = '✅ Reversible' if reversible else '⚠️ IRREVERSIBLE'
        steps_text = ''
        if steps:
            steps_text = '\n' + '\n'.join(f"  {i+1}. {s}" for i, s in enumerate(steps))

        msg = (
            f"📋 PENDING PLAN — Awaiting Approval\n\n"
            f"Action: {action}\n"
            f"{rev_label}"
            + (f"\nScope: {scope}" if scope else '')
            + (f"\nReason: {reason}" if reason else '')
            + (f"\nSteps:{steps_text}" if steps_text else '')
            + (f"\nRisks: {risks}" if risks else '')
            + f"\n\nApprove or reject at: Dashboard → Plans\n"
            f"Plan ID: {plan_id}"
        )

        if PUSH_SCRIPT.exists():
            import subprocess
            try:
                subprocess.run(['bash', str(PUSH_SCRIPT), msg], timeout=10, capture_output=True)
            except Exception:
                pass

    def get_plan(self, plan_id: str) -> dict | None:
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            row = conn.execute(
                'SELECT * FROM kali_pending_plans WHERE plan_id = ?', (plan_id,)
            ).fetchone()
            return dict(row) if row else None

    def list_plans(self, status: str = None) -> list:
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            if status:
                rows = conn.execute(
                    'SELECT * FROM kali_pending_plans WHERE status = ? ORDER BY created_at DESC',
                    (status,)
                ).fetchall()
            else:
                rows = conn.execute(
                    'SELECT * FROM kali_pending_plans ORDER BY created_at DESC LIMIT 50'
                ).fetchall()
            return [dict(r) for r in rows]

    def approve(self, plan_id: str, note: str = '') -> bool:
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            cursor = conn.execute('''
                UPDATE kali_pending_plans
                SET status = 'approved', master_note = ?, resolved_at = ?
                WHERE plan_id = ? AND status = 'pending'
            ''', (note, self._now(), plan_id))
            return cursor.rowcount > 0

    def reject(self, plan_id: str, note: str = '') -> bool:
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            cursor = conn.execute('''
                UPDATE kali_pending_plans
                SET status = 'rejected', master_note = ?, resolved_at = ?
                WHERE plan_id = ? AND status = 'pending'
            ''', (note, self._now(), plan_id))
            return cursor.rowcount > 0

    def expire_old(self) -> int:
        """Mark expired pending plans. Returns count expired."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            cursor = conn.execute('''
                UPDATE kali_pending_plans
                SET status = 'expired', resolved_at = ?
                WHERE status = 'pending' AND expires_at < ?
            ''', (self._now(), self._now()))
            return cursor.rowcount

    def wait_for_approval(self, plan_id: str, timeout_seconds: int = 300) -> str:
        """
        Poll until plan is approved/rejected/expired or timeout.
        Returns: 'approved' | 'rejected' | 'expired' | 'timeout'
        """
        deadline = time.time() + timeout_seconds
        while time.time() < deadline:
            plan = self.get_plan(plan_id)
            if not plan:
                return 'timeout'
            if plan['status'] in ('approved', 'rejected', 'expired'):
                return plan['status']
            time.sleep(POLL_INTERVAL_SEC)
        return 'timeout'

    def pending_count(self) -> int:
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            return conn.execute(
                "SELECT COUNT(*) FROM kali_pending_plans WHERE status = 'pending'"
            ).fetchone()[0]


# ── CLI ───────────────────────────────────────────────────────────────────────

def main():
    parser = argparse.ArgumentParser(description='Kali Pending Plans — Plan approval system')
    parser.add_argument('--create',  action='store_true', help='Create a new pending plan')
    parser.add_argument('--action',  metavar='TEXT',      help='Action description (with --create)')
    parser.add_argument('--reason',  metavar='TEXT',      default='', help='Why this action is needed')
    parser.add_argument('--risks',   metavar='TEXT',      default='', help='What could go wrong')
    parser.add_argument('--scope',   metavar='TEXT',      default='', help='Estimated scope/size')
    parser.add_argument('--steps',   metavar='TEXT',      default='', help='Comma-separated steps')
    parser.add_argument('--reversible', action='store_true', help='Mark action as reversible')
    parser.add_argument('--list',    action='store_true', help='List plans')
    parser.add_argument('--pending', action='store_true', help='List only pending plans')
    parser.add_argument('--status',  metavar='PLAN_ID',   help='Show plan status')
    parser.add_argument('--approve', metavar='PLAN_ID',   help='Approve a plan')
    parser.add_argument('--reject',  metavar='PLAN_ID',   help='Reject a plan')
    parser.add_argument('--note',    metavar='TEXT',      default='', help='Note with approve/reject')
    parser.add_argument('--expire',  action='store_true', help='Expire old pending plans')
    parser.add_argument('--wait',    metavar='PLAN_ID',   help='Wait for approval (with --timeout)')
    parser.add_argument('--timeout', type=int,            default=300, help='Timeout seconds for --wait')
    args = parser.parse_args()

    pp = PendingPlans()

    if args.create:
        if not args.action:
            print("❌ --action is required with --create")
            sys.exit(1)
        steps = [s.strip() for s in args.steps.split(',')] if args.steps else []
        plan_id = pp.create_plan(
            action=args.action, steps=steps, reason=args.reason,
            risks=args.risks, reversible=args.reversible, scope=args.scope
        )
        print(f"✅ Plan created: {plan_id}")
        print(f"   Awaiting approval at Dashboard → Plans")

    elif args.list or args.pending:
        status_filter = 'pending' if args.pending else None
        plans = pp.list_plans(status_filter)
        if not plans:
            print("No plans found.")
        for p in plans:
            emoji = {'pending': '⏳', 'approved': '✅', 'rejected': '❌', 'expired': '⌛'}.get(p['status'], '?')
            rev = '↩️' if p['reversible'] else '⚠️'
            print(f"  {emoji} {p['plan_id']}  [{p['status']}]  {rev}  {p['action'][:60]}")
            print(f"     Created: {p['created_at'][:16]}  |  Expires: {p['expires_at'][:16]}")
            if p.get('master_note'):
                print(f"     Note: {p['master_note']}")

    elif args.status:
        p = pp.get_plan(args.status)
        if p:
            print(json.dumps(p, indent=2, default=str))
        else:
            print(f"Plan {args.status} not found.")

    elif args.approve:
        if pp.approve(args.approve, args.note):
            print(f"✅ Plan {args.approve} approved.")
        else:
            print(f"❌ Could not approve {args.approve} (not found or not pending).")

    elif args.reject:
        if pp.reject(args.reject, args.note):
            print(f"✅ Plan {args.reject} rejected.")
        else:
            print(f"❌ Could not reject {args.reject} (not found or not pending).")

    elif args.expire:
        count = pp.expire_old()
        print(f"⌛ Expired {count} old pending plan(s).")

    elif args.wait:
        print(f"⏳ Waiting for approval of {args.wait} (timeout: {args.timeout}s)...")
        result = pp.wait_for_approval(args.wait, args.timeout)
        print(f"  Result: {result}")
        sys.exit(0 if result == 'approved' else 1)

    else:
        # Default: show summary
        pending = pp.list_plans('pending')
        print(f"\n  Pending plans: {len(pending)}")
        for p in pending:
            print(f"  ⏳ {p['plan_id']}  {p['action'][:60]}")
            print(f"     Created: {p['created_at'][:16]}")
        if not pending:
            print("  ✅ No pending plans.")
        print()


if __name__ == '__main__':
    main()
