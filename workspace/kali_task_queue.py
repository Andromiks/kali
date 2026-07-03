#!/usr/bin/env python3
"""
KALI TASK QUEUE — Async Task Tracking & Follow-Up Delivery
============================================================
Gives Kali the ability to track tasks she's working on and deliver
results back to Master — even if he's moved to a different session,
or isn't on the dashboard at all.

Flow:
  1. Kali receives a task → creates a queue entry (status: pending)
  2. Kali works on it (could take seconds or minutes)
  3. Kali completes → updates entry (status: done) + delivers result
  4. Delivery: pushes to current Chat2 session + Telegram if offline
  5. If Master is in a different session, a notification banner appears

Usage:
    # From Python (alive daemon, nervous system, cron jobs, etc.)
    from kali_task_queue import TaskQueue
    tq = TaskQueue()
    task_id = tq.create("Scanning network for new devices", source_session="c2_abc123")
    tq.update(task_id, progress=50, note="Found 3 new devices so far")
    tq.complete(task_id, result="Found 5 new devices. 2 are unknown.", deliver=True)

    # CLI
    python3 kali_task_queue.py --status              # Show active tasks
    python3 kali_task_queue.py --pending              # Pending + in-progress
    python3 kali_task_queue.py --deliver-pending      # Deliver all completed but undelivered
    python3 kali_task_queue.py --create "task desc"   # Create a task
    python3 kali_task_queue.py --complete ID "result"  # Complete a task
"""

import json
import sqlite3
import subprocess
import sys
import argparse
from pathlib import Path
from datetime import datetime

# ── Wave 7: read Telegram chat_id from settings.json ─────────────
import sys as _sys_kt
from pathlib import Path as _Path_kt
_independence = _Path_kt(__file__).resolve().parent / "_kali_independence" / "core"
if not _independence.is_dir():
    _independence = _Path_kt(__file__).resolve().parent.parent.parent / "_kali_independence" / "core"
_sys_kt.path.insert(0, str(_independence))
try:
    from kali_settings import telegram_chat_id as _telegram_chat_id
except ImportError:
    def _telegram_chat_id(default=_kali_master_telegram_id()):
        return default
def _kali_master_telegram_id():
    return _telegram_chat_id() or _kali_master_telegram_id()



WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
PUSH_SCRIPT = WORKSPACE / 'dashboard' / 'kali_push.sh'
SETTINGS_FILE = WORKSPACE / 'dashboard' / 'settings.json'

sys.path.insert(0, str(WORKSPACE))


class TaskQueue:
    """Async task tracking with cross-session delivery."""

    def __init__(self):
        self._ensure_tables()

    def _ensure_tables(self):
        """Create task queue tables."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.executescript('''
                    CREATE TABLE IF NOT EXISTS kali_task_queue (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        task_id TEXT UNIQUE NOT NULL,
                        description TEXT NOT NULL,
                        status TEXT DEFAULT 'pending',
                        progress INTEGER DEFAULT 0,
                        source_session TEXT,
                        result TEXT,
                        note TEXT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        completed_at DATETIME,
                        delivered INTEGER DEFAULT 0,
                        delivered_at DATETIME,
                        delivery_channel TEXT,
                        priority TEXT DEFAULT 'normal'
                    );

                    CREATE TABLE IF NOT EXISTS kali_proactive_inbox (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        message TEXT NOT NULL,
                        source TEXT DEFAULT 'task_queue',
                        source_id TEXT,
                        target_session TEXT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        read INTEGER DEFAULT 0,
                        read_at DATETIME,
                        dismissed INTEGER DEFAULT 0
                    );

                    CREATE INDEX IF NOT EXISTS idx_task_status
                        ON kali_task_queue(status);
                    CREATE INDEX IF NOT EXISTS idx_task_delivered
                        ON kali_task_queue(delivered);
                    CREATE INDEX IF NOT EXISTS idx_inbox_read
                        ON kali_proactive_inbox(read, dismissed);
                    CREATE INDEX IF NOT EXISTS idx_inbox_session
                        ON kali_proactive_inbox(target_session);
                ''')
        except Exception as e:
            print(f"TaskQueue table init error: {e}")

    def create(self, description, source_session=None, priority='normal'):
        """Create a new task. Returns task_id."""
        import uuid
        task_id = f"task_{uuid.uuid4().hex[:12]}"
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_task_queue
                        (task_id, description, status, source_session, priority)
                    VALUES (?, ?, 'pending', ?, ?)
                ''', (task_id, description, source_session, priority))
                conn.commit()
        except Exception as e:
            print(f"Task create error: {e}")
            return None
        return task_id

    def update(self, task_id, progress=None, note=None, status='in_progress'):
        """Update task progress."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                parts = ["updated_at = datetime('now', 'localtime')"]
                params = []
                if status:
                    parts.append("status = ?")
                    params.append(status)
                if progress is not None:
                    parts.append("progress = ?")
                    params.append(progress)
                if note:
                    parts.append("note = ?")
                    params.append(note)
                params.append(task_id)
                conn.execute(
                    f"UPDATE kali_task_queue SET {', '.join(parts)} WHERE task_id = ?",
                    params
                )
                conn.commit()
        except Exception as e:
            print(f"Task update error: {e}")

    def complete(self, task_id, result="Done", deliver=True):
        """Mark task complete and optionally deliver result."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    UPDATE kali_task_queue
                    SET status = 'done',
                        progress = 100,
                        result = ?,
                        completed_at = datetime('now', 'localtime'),
                        updated_at = datetime('now', 'localtime')
                    WHERE task_id = ?
                ''', (result, task_id))
                conn.commit()

                if deliver:
                    # Get task info for delivery
                    row = conn.execute(
                        'SELECT description, source_session, result FROM kali_task_queue WHERE task_id = ?',
                        (task_id,)
                    ).fetchone()
                    if row:
                        self._deliver(task_id, row[0], row[1], row[2])
        except Exception as e:
            print(f"Task complete error: {e}")

    def fail(self, task_id, error="Failed", deliver=True):
        """Mark task as failed and optionally notify."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    UPDATE kali_task_queue
                    SET status = 'failed',
                        result = ?,
                        completed_at = datetime('now', 'localtime'),
                        updated_at = datetime('now', 'localtime')
                    WHERE task_id = ?
                ''', (error, task_id))
                conn.commit()

                if deliver:
                    row = conn.execute(
                        'SELECT description, source_session FROM kali_task_queue WHERE task_id = ?',
                        (task_id,)
                    ).fetchone()
                    if row:
                        self._deliver(task_id, row[0], row[1], f"⚠️ {error}")
        except Exception as e:
            print(f"Task fail error: {e}")

    def _deliver(self, task_id, description, source_session, result):
        """Deliver task result via dashboard push + telegram + inbox."""
        message = result if result else f"✅ Done: {description}"

        # 1. Add to proactive inbox (always — this is the cross-session notification)
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_proactive_inbox
                        (message, source, source_id, target_session)
                    VALUES (?, 'task_queue', ?, ?)
                ''', (message, task_id, source_session))
                conn.commit()
        except Exception:
            pass

        # 2. Push to dashboard session
        try:
            if PUSH_SCRIPT.exists():
                args = ['bash', str(PUSH_SCRIPT), message]
                if source_session:
                    args.append(source_session)
                subprocess.run(args, capture_output=True, timeout=10)
        except Exception:
            pass

        # 3. Send via Telegram if Master isn't on dashboard
        try:
            settings = json.loads(SETTINGS_FILE.read_text()) if SETTINGS_FILE.exists() else {}
            channel = settings.get('behavior', {}).get('preferred_channel', 'telegram')
            if channel in ('telegram', 'both'):
                self._send_telegram(message)
        except Exception:
            pass

        # 4. Mark as delivered
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    UPDATE kali_task_queue
                    SET delivered = 1,
                        delivered_at = datetime('now', 'localtime'),
                        delivery_channel = 'dashboard+telegram'
                    WHERE task_id = ?
                ''', (task_id,))
                conn.commit()
        except Exception:
            pass

    def _send_telegram(self, message):
        """Send via Telegram."""
        try:
            cmd = [
                '/home/kali/.kali/bin/kali', 'message', 'send',
                '--channel', 'telegram',
                '--target', _kali_master_telegram_id(),
                '-m', message,
            ]
            subprocess.run(cmd, capture_output=True, timeout=15)
        except Exception:
            pass

    def send_proactive(self, message, target_session=None, source='kali'):
        """Send a proactive message (not tied to a task) — goes to inbox + push + telegram."""
        # Add to inbox
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_proactive_inbox
                        (message, source, target_session)
                    VALUES (?, ?, ?)
                ''', (message, source, target_session))
                conn.commit()
        except Exception:
            pass

        # Push to dashboard
        try:
            if PUSH_SCRIPT.exists():
                args = ['bash', str(PUSH_SCRIPT), message]
                if target_session:
                    args.append(target_session)
                subprocess.run(args, capture_output=True, timeout=10)
        except Exception:
            pass

        # Telegram
        try:
            settings = json.loads(SETTINGS_FILE.read_text()) if SETTINGS_FILE.exists() else {}
            channel = settings.get('behavior', {}).get('preferred_channel', 'telegram')
            if channel in ('telegram', 'both'):
                self._send_telegram(message)
        except Exception:
            pass

    def get_pending(self):
        """Get all pending/in-progress tasks."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                return [dict(r) for r in conn.execute('''
                    SELECT * FROM kali_task_queue
                    WHERE status IN ('pending', 'in_progress')
                    ORDER BY created_at DESC
                ''').fetchall()]
        except Exception:
            return []

    def get_undelivered(self):
        """Get completed but undelivered tasks."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                return [dict(r) for r in conn.execute('''
                    SELECT * FROM kali_task_queue
                    WHERE status = 'done' AND delivered = 0
                    ORDER BY completed_at DESC
                ''').fetchall()]
        except Exception:
            return []

    def get_unread_inbox(self, session_id=None):
        """Get unread proactive messages."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                if session_id:
                    return [dict(r) for r in conn.execute('''
                        SELECT * FROM kali_proactive_inbox
                        WHERE read = 0 AND dismissed = 0
                        AND (target_session = ? OR target_session IS NULL)
                        ORDER BY created_at DESC LIMIT 20
                    ''', (session_id,)).fetchall()]
                else:
                    return [dict(r) for r in conn.execute('''
                        SELECT * FROM kali_proactive_inbox
                        WHERE read = 0 AND dismissed = 0
                        ORDER BY created_at DESC LIMIT 20
                    ''').fetchall()]
        except Exception:
            return []

    def mark_inbox_read(self, message_id):
        """Mark an inbox message as read."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    UPDATE kali_proactive_inbox
                    SET read = 1, read_at = datetime('now', 'localtime')
                    WHERE id = ?
                ''', (message_id,))
                conn.commit()
        except Exception:
            pass

    def dismiss_inbox(self, message_id):
        """Dismiss an inbox notification."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    UPDATE kali_proactive_inbox
                    SET dismissed = 1
                    WHERE id = ?
                ''', (message_id,))
                conn.commit()
        except Exception:
            pass

    def get_status(self):
        """Get queue status summary."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                pending = conn.execute(
                    "SELECT COUNT(*) FROM kali_task_queue WHERE status = 'pending'"
                ).fetchone()[0]
                in_progress = conn.execute(
                    "SELECT COUNT(*) FROM kali_task_queue WHERE status = 'in_progress'"
                ).fetchone()[0]
                done_today = conn.execute(
                    "SELECT COUNT(*) FROM kali_task_queue WHERE status = 'done' AND date(completed_at) = date('now', 'localtime')"
                ).fetchone()[0]
                undelivered = conn.execute(
                    "SELECT COUNT(*) FROM kali_task_queue WHERE status = 'done' AND delivered = 0"
                ).fetchone()[0]
                unread = conn.execute(
                    "SELECT COUNT(*) FROM kali_proactive_inbox WHERE read = 0 AND dismissed = 0"
                ).fetchone()[0]
                return {
                    'pending': pending,
                    'in_progress': in_progress,
                    'done_today': done_today,
                    'undelivered': undelivered,
                    'unread_inbox': unread,
                }
        except Exception:
            return {}


# Singleton
_instance = None
def get_task_queue():
    global _instance
    if _instance is None:
        _instance = TaskQueue()
    return _instance


# === CLI ===
if __name__ == '__main__':
    parser = argparse.ArgumentParser(description='Kali Task Queue')
    parser.add_argument('--status', action='store_true', help='Show queue status')
    parser.add_argument('--pending', action='store_true', help='Show pending tasks')
    parser.add_argument('--undelivered', action='store_true', help='Show undelivered results')
    parser.add_argument('--inbox', action='store_true', help='Show unread inbox')
    parser.add_argument('--create', type=str, help='Create a task')
    parser.add_argument('--complete', nargs=2, metavar=('TASK_ID', 'RESULT'), help='Complete a task')
    parser.add_argument('--send', type=str, help='Send a proactive message')
    parser.add_argument('--deliver-pending', action='store_true', help='Deliver all undelivered')
    args = parser.parse_args()

    tq = TaskQueue()

    if args.status:
        s = tq.get_status()
        print(json.dumps(s, indent=2))
    elif args.pending:
        for t in tq.get_pending():
            print(f"  [{t['status']}] {t['task_id']}: {t['description']} ({t['progress']}%)")
    elif args.undelivered:
        for t in tq.get_undelivered():
            print(f"  {t['task_id']}: {t['description']} → {t['result'][:80]}")
    elif args.inbox:
        for m in tq.get_unread_inbox():
            print(f"  [{m['id']}] {m['created_at']}: {m['message'][:100]}")
    elif args.create:
        tid = tq.create(args.create)
        print(f"Created: {tid}")
    elif args.complete:
        tq.complete(args.complete[0], args.complete[1])
        print(f"Completed + delivered: {args.complete[0]}")
    elif args.send:
        tq.send_proactive(args.send)
        print(f"Sent: {args.send[:60]}")
    elif args.deliver_pending:
        for t in tq.get_undelivered():
            tq._deliver(t['task_id'], t['description'], t['source_session'], t['result'])
            print(f"Delivered: {t['task_id']}")
    else:
        parser.print_help()
