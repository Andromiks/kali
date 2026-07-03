#!/usr/bin/env python3
"""
KALI DURABLE TASK FLOWS — Fault-Tolerant Task Orchestration
=============================================================
Layers on top of the existing bg_task system to add:
  - Checkpoint/resume: tasks save progress markers, resume after crash
  - Retry policies: configurable max retries with exponential backoff
  - Dead-letter state: tasks that exhaust retries go to 'dead_letter'
  - Audit trail: every state change logged
  - CLI + Python API for Kali's autonomous core

Works WITH the existing bg_task_watcher.sh — does NOT replace it.
The durable wrapper intercepts task lifecycle and adds resilience.

Usage:
    # Python API
    from kali_durable_tasks import DurableTaskManager
    dtm = DurableTaskManager()
    task_id = dtm.submit("nmap -sV 192.168.0.0/24", description="Full network scan",
                         max_retries=3, checkpoint_enabled=True)
    dtm.checkpoint(task_id, progress=50, state={"hosts_scanned": 14, "total": 27})
    dtm.status(task_id)

    # CLI
    python3 kali_durable_tasks.py --submit "nmap -sV 192.168.0.0/24" --desc "Network scan" --retries 3
    python3 kali_durable_tasks.py --status
    python3 kali_durable_tasks.py --retry <task_id>
    python3 kali_durable_tasks.py --dead-letter
    python3 kali_durable_tasks.py --audit <task_id>
    python3 kali_durable_tasks.py --purge-completed --days 30
"""

import json
import sqlite3
import hashlib
import subprocess
import sys
import argparse
import time
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
TASK_DIR = WORKSPACE / 'dashboard' / 'bg_tasks'
BG_TASK_PHP = WORKSPACE / 'dashboard' / 'bg_task.php'
PUSH_SCRIPT = WORKSPACE / 'dashboard' / 'kali_push.sh'

# Default retry policy
DEFAULT_MAX_RETRIES = 2
DEFAULT_BACKOFF_BASE = 10  # seconds
DEFAULT_BACKOFF_MAX = 300  # 5 minutes cap


class DurableTaskManager:
    """Fault-tolerant task orchestration layer."""

    def __init__(self):
        self._ensure_tables()

    def _ensure_tables(self):
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.executescript('''
                CREATE TABLE IF NOT EXISTS kali_durable_tasks (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    task_id TEXT UNIQUE NOT NULL,
                    command TEXT NOT NULL,
                    description TEXT NOT NULL,
                    status TEXT DEFAULT 'queued',
                    attempt INTEGER DEFAULT 0,
                    max_retries INTEGER DEFAULT 2,
                    backoff_base INTEGER DEFAULT 10,
                    checkpoint_enabled INTEGER DEFAULT 0,
                    checkpoint_data TEXT,
                    checkpoint_progress INTEGER DEFAULT 0,
                    checkpoint_at DATETIME,
                    last_error TEXT,
                    next_retry_at DATETIME,
                    source_session TEXT,
                    priority TEXT DEFAULT 'normal',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    completed_at DATETIME,
                    result TEXT
                );

                CREATE TABLE IF NOT EXISTS kali_durable_audit (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    task_id TEXT NOT NULL,
                    event TEXT NOT NULL,
                    detail TEXT,
                    attempt INTEGER,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE INDEX IF NOT EXISTS idx_durable_status
                    ON kali_durable_tasks(status);
                CREATE INDEX IF NOT EXISTS idx_durable_retry
                    ON kali_durable_tasks(status, next_retry_at);
                CREATE INDEX IF NOT EXISTS idx_durable_audit_task
                    ON kali_durable_audit(task_id);
            ''')

    def _audit(self, conn, task_id, event, detail=None, attempt=None):
        """Log an audit event."""
        conn.execute(
            "INSERT INTO kali_durable_audit (task_id, event, detail, attempt) VALUES (?, ?, ?, ?)",
            (task_id, event, detail, attempt)
        )

    def _now(self):
        return datetime.now().strftime('%Y-%m-%d %H:%M:%S')

    def submit(self, command, description=None, max_retries=DEFAULT_MAX_RETRIES,
               backoff_base=DEFAULT_BACKOFF_BASE, checkpoint_enabled=False,
               source_session=None, priority='normal'):
        """Submit a new durable task. Returns task_id."""
        task_id = 'dtask_' + hashlib.md5(
            f"{command}{time.time()}".encode()
        ).hexdigest()[:12]

        if not description:
            description = command[:80]

        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.execute(
                """INSERT INTO kali_durable_tasks
                   (task_id, command, description, status, max_retries, backoff_base,
                    checkpoint_enabled, source_session, priority)
                   VALUES (?, ?, ?, 'queued', ?, ?, ?, ?, ?)""",
                (task_id, command, description, max_retries, backoff_base,
                 1 if checkpoint_enabled else 0, source_session, priority)
            )
            self._audit(conn, task_id, 'submitted',
                        f"retries={max_retries}, checkpoint={checkpoint_enabled}", 0)

        # Dispatch immediately
        self._dispatch(task_id)
        return task_id

    def _dispatch(self, task_id):
        """Dispatch task to the existing bg_task system."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            row = conn.execute(
                "SELECT * FROM kali_durable_tasks WHERE task_id = ?", (task_id,)
            ).fetchone()

            if not row:
                return

            attempt = row['attempt'] + 1
            command = row['command']

            # If resuming from checkpoint, wrap command with resume info
            if row['checkpoint_enabled'] and row['checkpoint_data']:
                cp = json.loads(row['checkpoint_data'])
                # Set env var so the command can read checkpoint state
                command = f"DURABLE_CHECKPOINT='{json.dumps(cp)}' {command}"

            # Update attempt count and status
            conn.execute(
                """UPDATE kali_durable_tasks
                   SET status = 'running', attempt = ?, updated_at = ?
                   WHERE task_id = ?""",
                (attempt, self._now(), task_id)
            )
            self._audit(conn, task_id, 'dispatched',
                        f"attempt {attempt}/{row['max_retries'] + 1}", attempt)

        # Write request file for bg_task_watcher.sh to pick up
        # Use the durable wrapper script instead of raw command
        wrapper_cmd = (
            f"python3 {WORKSPACE}/kali_durable_runner.py "
            f"--task-id {task_id} -- {command}"
        )

        request = {
            "task_id": task_id,
            "command": wrapper_cmd
        }

        TASK_DIR.mkdir(parents=True, exist_ok=True)
        req_file = TASK_DIR / f"{task_id}.request"
        req_file.write_text(json.dumps(request))

        # Also register in the existing kali_task_queue for dashboard visibility
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            try:
                conn.execute(
                    """INSERT OR REPLACE INTO kali_task_queue
                       (task_id, description, status, source_session, priority)
                       VALUES (?, ?, 'in_progress', ?, ?)""",
                    (task_id, row['description'], row['source_session'], row['priority'])
                )
            except Exception:
                pass  # Non-fatal — dashboard visibility is a bonus

    def checkpoint(self, task_id, progress=None, state=None):
        """Save a checkpoint for a running task."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            updates = ["checkpoint_at = ?", "updated_at = ?"]
            params = [self._now(), self._now()]

            if progress is not None:
                updates.append("checkpoint_progress = ?")
                params.append(progress)

            if state is not None:
                updates.append("checkpoint_data = ?")
                params.append(json.dumps(state))

            params.append(task_id)
            conn.execute(
                f"UPDATE kali_durable_tasks SET {', '.join(updates)} WHERE task_id = ?",
                params
            )
            self._audit(conn, task_id, 'checkpoint',
                        f"progress={progress}, state_keys={list(state.keys()) if state else None}")

    def complete(self, task_id, result=None, success=True):
        """Mark a durable task as completed or failed."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            row = conn.execute(
                "SELECT * FROM kali_durable_tasks WHERE task_id = ?", (task_id,)
            ).fetchone()

            if not row:
                return

            if success:
                conn.execute(
                    """UPDATE kali_durable_tasks
                       SET status = 'completed', result = ?, completed_at = ?, updated_at = ?
                       WHERE task_id = ?""",
                    (result, self._now(), self._now(), task_id)
                )
                self._audit(conn, task_id, 'completed',
                            f"attempt {row['attempt']}", row['attempt'])
            else:
                # Check if we can retry
                if row['attempt'] < row['max_retries'] + 1:
                    backoff = min(
                        row['backoff_base'] * (2 ** (row['attempt'] - 1)),
                        DEFAULT_BACKOFF_MAX
                    )
                    retry_at = (datetime.now() + timedelta(seconds=backoff)).strftime('%Y-%m-%d %H:%M:%S')

                    conn.execute(
                        """UPDATE kali_durable_tasks
                           SET status = 'retry_pending', last_error = ?,
                               next_retry_at = ?, updated_at = ?
                           WHERE task_id = ?""",
                        (result, retry_at, self._now(), task_id)
                    )
                    self._audit(conn, task_id, 'retry_scheduled',
                                f"attempt {row['attempt']}, backoff {backoff}s, next at {retry_at}",
                                row['attempt'])
                else:
                    # Exhausted retries — dead letter
                    conn.execute(
                        """UPDATE kali_durable_tasks
                           SET status = 'dead_letter', last_error = ?, updated_at = ?
                           WHERE task_id = ?""",
                        (result, self._now(), task_id)
                    )
                    self._audit(conn, task_id, 'dead_letter',
                                f"exhausted {row['max_retries'] + 1} attempts", row['attempt'])

                    # Notify about dead letter
                    self._notify(task_id, f"⚠️ Task failed permanently: {row['description']}\n\nLast error: {result}")

            # ── Self-improvement hook: log task to retrospective ──
            try:
                import importlib.util
                retro_path = WORKSPACE / 'kali_task_retrospective.py'
                if retro_path.exists():
                    spec = importlib.util.spec_from_file_location("kali_task_retrospective", retro_path)
                    mod = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(mod)
                    retro = mod.TaskRetrospective()
                    duration = 0
                    if row.get('created_at') and row.get('updated_at'):
                        pass  # duration calculated from timestamps if needed
                    retro.log_task_execution(
                        task_type='durable_task',
                        command=row['command'],
                        description=row['description'],
                        exit_code=0 if success else 1,
                        duration_seconds=duration,
                        channel='durable',
                        output_preview=(result or '')[:2000],
                        error_output=(result or '')[:2000] if not success else None,
                        had_errors=row['attempt'] > 1,
                        had_recovery=row['attempt'] > 1 and success
                    )
                    retro.close()
            except Exception:
                pass  # Non-fatal — don't break task completion

    def _notify(self, task_id, message):
        """Send notification via push script."""
        if PUSH_SCRIPT.exists():
            try:
                subprocess.run(
                    ['bash', str(PUSH_SCRIPT), message],
                    timeout=10, capture_output=True
                )
            except Exception:
                pass

    def process_retries(self):
        """Check for tasks due for retry and dispatch them. Called by the retry daemon."""
        now = self._now()
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            rows = conn.execute(
                """SELECT task_id FROM kali_durable_tasks
                   WHERE status = 'retry_pending' AND next_retry_at <= ?""",
                (now,)
            ).fetchall()

        retried = 0
        for row in rows:
            self._dispatch(row['task_id'])
            retried += 1
        return retried

    def retry_manual(self, task_id):
        """Manually retry a failed or dead_letter task."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            row = conn.execute(
                "SELECT * FROM kali_durable_tasks WHERE task_id = ?", (task_id,)
            ).fetchone()

            if not row:
                return False, "Task not found"
            if row['status'] not in ('dead_letter', 'failed', 'retry_pending'):
                return False, f"Task is {row['status']}, not retryable"

            # Reset attempt counter and dispatch
            conn.execute(
                """UPDATE kali_durable_tasks
                   SET attempt = 0, status = 'queued', last_error = NULL,
                       next_retry_at = NULL, updated_at = ?
                   WHERE task_id = ?""",
                (self._now(), task_id)
            )
            self._audit(conn, task_id, 'manual_retry', 'Reset by user/Kali')

        self._dispatch(task_id)
        return True, "Task requeued"

    def status(self, task_id=None):
        """Get status of one or all durable tasks."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            if task_id:
                row = conn.execute(
                    "SELECT * FROM kali_durable_tasks WHERE task_id = ?", (task_id,)
                ).fetchone()
                return dict(row) if row else None
            else:
                rows = conn.execute(
                    """SELECT task_id, description, status, attempt, max_retries,
                              checkpoint_progress, last_error, created_at, updated_at
                       FROM kali_durable_tasks
                       WHERE status NOT IN ('completed', 'purged')
                       ORDER BY created_at DESC LIMIT 50"""
                ).fetchall()
                return [dict(r) for r in rows]

    def dead_letter(self):
        """Get all dead-lettered tasks."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            rows = conn.execute(
                """SELECT task_id, description, attempt, max_retries, last_error,
                          created_at, updated_at
                   FROM kali_durable_tasks WHERE status = 'dead_letter'
                   ORDER BY updated_at DESC"""
            ).fetchall()
            return [dict(r) for r in rows]

    def audit(self, task_id):
        """Get full audit trail for a task."""
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            conn.row_factory = sqlite3.Row
            rows = conn.execute(
                "SELECT * FROM kali_durable_audit WHERE task_id = ? ORDER BY created_at",
                (task_id,)
            ).fetchall()
            return [dict(r) for r in rows]

    def purge_completed(self, days=30):
        """Purge completed tasks older than N days."""
        cutoff = (datetime.now() - timedelta(days=days)).strftime('%Y-%m-%d %H:%M:%S')
        with sqlite3.connect(str(MEMORY_DB)) as conn:
            cursor = conn.execute(
                """DELETE FROM kali_durable_tasks
                   WHERE status = 'completed' AND completed_at < ?""",
                (cutoff,)
            )
            count = cursor.rowcount
            # Also clean audit for deleted tasks
            conn.execute(
                """DELETE FROM kali_durable_audit
                   WHERE task_id NOT IN (SELECT task_id FROM kali_durable_tasks)"""
            )
            return count


# === CLI Interface ===
def main():
    parser = argparse.ArgumentParser(description='Kali Durable Task Manager')
    parser.add_argument('--submit', metavar='CMD', help='Submit a durable task')
    parser.add_argument('--desc', metavar='DESC', help='Task description (with --submit)')
    parser.add_argument('--retries', type=int, default=DEFAULT_MAX_RETRIES, help='Max retries')
    parser.add_argument('--checkpoint', action='store_true', help='Enable checkpointing')
    parser.add_argument('--status', nargs='?', const='__all__', metavar='TASK_ID',
                        help='Show task status (all or specific)')
    parser.add_argument('--retry', metavar='TASK_ID', help='Manually retry a task')
    parser.add_argument('--dead-letter', action='store_true', help='Show dead-lettered tasks')
    parser.add_argument('--audit', metavar='TASK_ID', help='Show audit trail')
    parser.add_argument('--process-retries', action='store_true',
                        help='Process pending retries (called by daemon)')
    parser.add_argument('--purge-completed', action='store_true', help='Purge old completed tasks')
    parser.add_argument('--days', type=int, default=30, help='Days to keep (with --purge)')

    args = parser.parse_args()
    dtm = DurableTaskManager()

    if args.submit:
        task_id = dtm.submit(
            args.submit,
            description=args.desc,
            max_retries=args.retries,
            checkpoint_enabled=args.checkpoint
        )
        print(f"✅ Submitted: {task_id}")

    elif args.status is not None:
        if args.status == '__all__':
            tasks = dtm.status()
            if not tasks:
                print("No active durable tasks.")
            for t in tasks:
                emoji = {'queued': '⏳', 'running': '🔄', 'retry_pending': '🔁',
                         'dead_letter': '💀', 'completed': '✅'}.get(t['status'], '❓')
                print(f"  {emoji} {t['task_id']}  [{t['status']}]  "
                      f"attempt {t['attempt']}/{t['max_retries']+1}  "
                      f"{t['description'][:60]}")
                if t.get('last_error'):
                    print(f"     └─ error: {t['last_error'][:80]}")
        else:
            t = dtm.status(args.status)
            if t:
                print(json.dumps(t, indent=2, default=str))
            else:
                print(f"Task {args.status} not found.")

    elif args.retry:
        ok, msg = dtm.retry_manual(args.retry)
        print(f"{'✅' if ok else '❌'} {msg}")

    elif args.dead_letter:
        tasks = dtm.dead_letter()
        if not tasks:
            print("No dead-lettered tasks.")
        for t in tasks:
            print(f"  💀 {t['task_id']}  attempts: {t['attempt']}/{t['max_retries']+1}")
            print(f"     {t['description'][:60]}")
            if t.get('last_error'):
                print(f"     └─ {t['last_error'][:100]}")

    elif args.audit:
        events = dtm.audit(args.audit)
        if not events:
            print(f"No audit trail for {args.audit}")
        for e in events:
            print(f"  [{e['created_at']}] {e['event']}  (attempt {e['attempt']})")
            if e.get('detail'):
                print(f"     └─ {e['detail']}")

    elif args.process_retries:
        count = dtm.process_retries()
        if count:
            print(f"🔁 Dispatched {count} retry(s)")

    elif args.purge_completed:
        count = dtm.purge_completed(days=args.days)
        print(f"🗑️  Purged {count} completed task(s) older than {args.days} days")

    else:
        parser.print_help()


if __name__ == '__main__':
    main()
