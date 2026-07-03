#!/usr/bin/env python3
"""
KALI CALENDAR REMINDER CHECKER
Checks for due reminders/tasks and outputs them for Kali to send via Telegram.
Designed to be called from Kali's Initiative Check or as a standalone cron trigger.

Usage:
    python3 kali_calendar_reminder.py          # Check and print due reminders
    python3 kali_calendar_reminder.py --mark   # Also mark them as notified after printing
"""

import sqlite3
import json
import sys
from datetime import datetime, timedelta
from pathlib import Path

DB_PATH = Path.home() / '.openclaw' / 'workspace' / 'memory_system' / 'kali_memory.db'

def get_due_reminders(mark_notified=False):
    """Get all reminders/tasks that are due and haven't been notified yet."""
    if not DB_PATH.exists():
        print(json.dumps({"ok": False, "error": "Database not found"}))
        return []

    conn = sqlite3.connect(str(DB_PATH))
    conn.row_factory = sqlite3.Row
    cursor = conn.cursor()

    # Check if table exists
    cursor.execute("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_calendar'")
    if not cursor.fetchone():
        print(json.dumps({"ok": True, "due": [], "message": "Calendar table not yet created"}))
        conn.close()
        return []

    now = datetime.now()
    now_str = now.strftime('%Y-%m-%d %H:%M:%S')
    today = now.strftime('%Y-%m-%d')

    # Find events that are:
    # 1. Active and pending
    # 2. Not yet notified
    # 3. Due (date/time has arrived or is within notify_minutes_before)
    cursor.execute("""
        SELECT * FROM kali_calendar
        WHERE active = 1
          AND status = 'pending'
          AND notified = 0
          AND notify_telegram = 1
          AND event_date <= ?
          AND (
              event_time IS NULL
              OR event_time = ''
              OR datetime(event_date || ' ' || event_time, '-' || notify_minutes_before || ' minutes') <= ?
          )
        ORDER BY event_date ASC, event_time ASC
    """, [today, now_str])

    due = []
    for row in cursor.fetchall():
        event = dict(row)
        due.append(event)

        if mark_notified:
            cursor.execute(
                "UPDATE kali_calendar SET notified = 1, updated_at = ? WHERE id = ?",
                [now_str, event['id']]
            )

    if mark_notified and due:
        conn.commit()

    # Also check for overdue tasks (past date, still pending)
    cursor.execute("""
        SELECT * FROM kali_calendar
        WHERE active = 1
          AND status = 'pending'
          AND event_date < ?
          AND notified = 1
        ORDER BY event_date ASC
        LIMIT 10
    """, [today])

    overdue = [dict(row) for row in cursor.fetchall()]

    conn.close()

    return due, overdue


def format_reminder_message(event):
    """Format a single reminder into a Telegram-friendly message."""
    icons = {
        'reminder': '⏰',
        'task': '📋',
        'event': '📅',
    }
    priority_icons = {
        'high': '🔴',
        'normal': '',
        'low': '🔵',
    }

    icon = icons.get(event['event_type'], '⏰')
    pri = priority_icons.get(event['priority'], '')
    time_str = event['event_time'][:5] if event['event_time'] else 'Today'
    desc = f"\n📝 {event['description']}" if event.get('description') else ''

    return f"{icon}{pri} {event['title']}\n🕐 {time_str} · {event['event_date']}{desc}"


def main():
    mark = '--mark' in sys.argv

    result = get_due_reminders(mark_notified=mark)
    if not result:
        return

    due, overdue = result

    output = {
        "ok": True,
        "due_count": len(due),
        "overdue_count": len(overdue),
        "due": [],
        "overdue": [],
        "telegram_messages": [],
    }

    for ev in due:
        output["due"].append({
            "id": ev["id"],
            "title": ev["title"],
            "type": ev["event_type"],
            "date": ev["event_date"],
            "time": ev["event_time"],
            "priority": ev["priority"],
        })
        output["telegram_messages"].append(format_reminder_message(ev))

    for ev in overdue:
        output["overdue"].append({
            "id": ev["id"],
            "title": ev["title"],
            "type": ev["event_type"],
            "date": ev["event_date"],
            "priority": ev["priority"],
        })

    print(json.dumps(output, indent=2))

    # Summary line for Kali's initiative check
    if due:
        print(f"\n--- KALI ACTION REQUIRED ---", file=sys.stderr)
        print(f"Send {len(due)} reminder(s) to Master via Telegram:", file=sys.stderr)
        for msg in output["telegram_messages"]:
            print(f"  {msg}", file=sys.stderr)

    if overdue:
        print(f"\n--- OVERDUE TASKS ---", file=sys.stderr)
        for ev in overdue:
            print(f"  ⚠️ {ev['title']} (was due {ev['event_date']})", file=sys.stderr)


if __name__ == '__main__':
    main()
