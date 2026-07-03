#!/usr/bin/env python3
"""
KALI CALENDAR MANAGER
Full CRUD access to the calendar system for Kali.
Kali can: list, add, edit, delete, complete, toggle, move, search events.
Master can also use this from CLI.

Usage:
    python3 kali_calendar_manager.py list [--date 2026-02-10] [--range 7] [--filter active|completed|overdue|all]
    python3 kali_calendar_manager.py today
    python3 kali_calendar_manager.py add --title "Doctor appointment" --date 2026-02-10 --time 14:30 [--type reminder|task|event] [--priority high|normal|low] [--notify 15] [--recurrence daily|weekly|monthly|yearly] [--description "..."] [--by Kali]
    python3 kali_calendar_manager.py edit --id 5 [--title "New title"] [--date 2026-02-11] [--time 15:00] [--priority high] [--status pending|completed] [--active 1|0]
    python3 kali_calendar_manager.py delete --id 5
    python3 kali_calendar_manager.py complete --id 5
    python3 kali_calendar_manager.py toggle --id 5
    python3 kali_calendar_manager.py move --id 5 --date 2026-02-12 [--time 10:00]
    python3 kali_calendar_manager.py search --query "doctor"
    python3 kali_calendar_manager.py overdue
    python3 kali_calendar_manager.py upcoming [--days 7]
    python3 kali_calendar_manager.py stats
"""

import sqlite3
import json
import sys
import argparse
from datetime import datetime, timedelta
from pathlib import Path

DB_PATH = Path.home() / '.openclaw' / 'workspace' / 'memory_system' / 'kali_memory.db'

def get_db():
    """Get database connection, create table if needed."""
    conn = sqlite3.connect(str(DB_PATH))
    conn.row_factory = sqlite3.Row
    conn.execute("""CREATE TABLE IF NOT EXISTS kali_calendar (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        description TEXT,
        event_type TEXT NOT NULL DEFAULT 'reminder',
        event_date DATE NOT NULL,
        event_time TIME,
        end_date DATE,
        end_time TIME,
        all_day INTEGER DEFAULT 0,
        recurrence TEXT DEFAULT 'none',
        recurrence_end DATE,
        priority TEXT DEFAULT 'normal',
        status TEXT DEFAULT 'pending',
        active INTEGER DEFAULT 1,
        color TEXT DEFAULT '#00ff88',
        notify_telegram INTEGER DEFAULT 1,
        notify_minutes_before INTEGER DEFAULT 15,
        notified INTEGER DEFAULT 0,
        completed_at DATETIME,
        created_by TEXT DEFAULT 'Master',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )""")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_cal_date ON kali_calendar(event_date)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_cal_status ON kali_calendar(status)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_cal_active ON kali_calendar(active)")
    return conn


def format_event(ev, verbose=False):
    """Format a single event for display."""
    icons = {'reminder': '⏰', 'task': '📋', 'event': '📅'}
    pri_icons = {'high': '🔴', 'normal': '🔵', 'low': '⚪'}
    status_icons = {'pending': '⏳', 'completed': '✅'}

    icon = icons.get(ev['event_type'], '⏰')
    pri = pri_icons.get(ev['priority'], '')
    stat = status_icons.get(ev['status'], '')
    active = '🔔' if ev['active'] else '🔇'
    time_str = ev['event_time'][:5] if ev['event_time'] else 'All day'
    recur = f" 🔄{ev['recurrence']}" if ev['recurrence'] != 'none' else ''

    line = f"  [{ev['id']:>3}] {icon}{pri} {ev['event_date']} {time_str} | {ev['title']} {stat}{active}{recur}"

    if ev.get('location'):
        line += f"\n        📍 {ev['location']}"
    if verbose and ev['description']:
        line += f"\n        📝 {ev['description']}"
    if verbose:
        line += f"\n        Created by: {ev['created_by']} | Notify: {ev['notify_minutes_before']}min before | Color: {ev['color']}"

    return line


# ── Commands ──

def cmd_list(args):
    conn = get_db()
    date = args.date or datetime.now().strftime('%Y-%m-%d')
    days = args.range or 30
    end_date = (datetime.strptime(date, '%Y-%m-%d') + timedelta(days=days)).strftime('%Y-%m-%d')

    where = "WHERE event_date BETWEEN ? AND ?"
    params = [date, end_date]

    f = args.filter or 'all'
    if f == 'active':
        where += " AND active = 1 AND status != 'completed'"
    elif f == 'completed':
        where += " AND status = 'completed'"
    elif f == 'overdue':
        where += " AND status = 'pending' AND event_date < date('now') AND active = 1"

    rows = conn.execute(f"SELECT * FROM kali_calendar {where} ORDER BY event_date ASC, event_time ASC", params).fetchall()
    conn.close()

    if not rows:
        print(f"📅 No events found ({date} to {end_date}, filter: {f})")
        return

    print(f"📅 Calendar: {date} → {end_date} ({len(rows)} events, filter: {f})")
    print("─" * 70)
    current_date = None
    for ev in rows:
        if ev['event_date'] != current_date:
            current_date = ev['event_date']
            dt = datetime.strptime(current_date, '%Y-%m-%d')
            print(f"\n  📆 {dt.strftime('%A, %B %d, %Y')}")
        print(format_event(dict(ev), verbose=args.verbose if hasattr(args, 'verbose') else False))


def cmd_today(args):
    conn = get_db()
    today = datetime.now().strftime('%Y-%m-%d')
    rows = conn.execute(
        "SELECT * FROM kali_calendar WHERE event_date = ? AND active = 1 ORDER BY event_time ASC",
        [today]).fetchall()
    conn.close()

    dt = datetime.now()
    print(f"📅 Today: {dt.strftime('%A, %B %d, %Y')}")
    print("─" * 50)
    if not rows:
        print("  Nothing scheduled today.")
    else:
        for ev in rows:
            print(format_event(dict(ev)))


def cmd_add(args):
    conn = get_db()
    now = datetime.now().strftime('%Y-%m-%d %H:%M:%S')

    color_map = {'reminder': '#00ff88', 'task': '#ffc107', 'event': '#a78bfa'}
    color = color_map.get(args.type, '#00ff88')
    if args.priority == 'high':
        color = '#ff4444'

    conn.execute("""INSERT INTO kali_calendar
        (title, description, location, event_type, event_date, event_time, end_date, end_time,
         all_day, recurrence, recurrence_end, priority, status, active, color,
         notify_telegram, notify_minutes_before, created_by, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
        [
            args.title,
            args.description or '',
            args.location or '',
            args.type or 'reminder',
            args.date,
            args.time or None,
            args.end_date or None,
            args.end_time or None,
            1 if args.all_day else 0,
            args.recurrence or 'none',
            args.recurrence_end or None,
            args.priority or 'normal',
            'pending',
            1,
            color,
            0 if args.no_notify else 1,
            args.notify or 15,
            args.by or 'Master',
            now, now,
        ])
    conn.commit()
    event_id = conn.execute("SELECT last_insert_rowid()").fetchone()[0]
    conn.close()

    icon = {'reminder': '⏰', 'task': '📋', 'event': '📅'}.get(args.type or 'reminder', '⏰')
    time_str = args.time or 'All day'
    print(f"✅ Created {icon} #{event_id}: \"{args.title}\" on {args.date} at {time_str}")
    if args.recurrence and args.recurrence != 'none':
        print(f"   🔄 Recurs: {args.recurrence}")
    print(json.dumps({"ok": True, "id": event_id, "title": args.title}))


def cmd_edit(args):
    conn = get_db()
    now = datetime.now().strftime('%Y-%m-%d %H:%M:%S')

    # Build SET clause dynamically
    fields = []
    params = []
    for field in ['title', 'description', 'location', 'date', 'time', 'end_date', 'end_time',
                   'priority', 'status', 'active', 'type', 'recurrence',
                   'recurrence_end', 'color', 'notify']:
        val = getattr(args, field, None)
        if val is not None:
            db_field = field
            if field == 'date': db_field = 'event_date'
            elif field == 'time': db_field = 'event_time'
            elif field == 'type': db_field = 'event_type'
            elif field == 'notify': db_field = 'notify_minutes_before'
            elif field == 'active': val = int(val)
            fields.append(f"{db_field} = ?")
            params.append(val)

    if not fields:
        print("❌ No fields to update. Use --title, --date, --time, --priority, --status, --active, etc.")
        return

    fields.append("updated_at = ?")
    params.append(now)

    # If completing, set completed_at
    if args.status == 'completed':
        fields.append("completed_at = ?")
        params.append(now)

    # Reset notified if date/time changed (so reminder fires again)
    if args.date or args.time:
        fields.append("notified = 0")

    params.append(args.id)
    conn.execute(f"UPDATE kali_calendar SET {', '.join(fields)} WHERE id = ?", params)
    conn.commit()

    ev = conn.execute("SELECT * FROM kali_calendar WHERE id = ?", [args.id]).fetchone()
    conn.close()

    if ev:
        print(f"✅ Updated #{args.id}: \"{ev['title']}\"")
        print(format_event(dict(ev)))
    else:
        print(f"❌ Event #{args.id} not found")


def cmd_delete(args):
    conn = get_db()
    ev = conn.execute("SELECT * FROM kali_calendar WHERE id = ?", [args.id]).fetchone()
    if not ev:
        print(f"❌ Event #{args.id} not found")
        conn.close()
        return

    conn.execute("DELETE FROM kali_calendar WHERE id = ?", [args.id])
    conn.commit()
    conn.close()
    print(f"🗑️ Deleted #{args.id}: \"{ev['title']}\" ({ev['event_date']})")


def cmd_complete(args):
    conn = get_db()
    now = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    conn.execute("UPDATE kali_calendar SET status = 'completed', completed_at = ?, updated_at = ? WHERE id = ?",
                 [now, now, args.id])
    conn.commit()
    ev = conn.execute("SELECT * FROM kali_calendar WHERE id = ?", [args.id]).fetchone()
    conn.close()
    if ev:
        print(f"✅ Completed: \"{ev['title']}\"")
    else:
        print(f"❌ Event #{args.id} not found")


def cmd_toggle(args):
    conn = get_db()
    now = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    conn.execute("UPDATE kali_calendar SET active = CASE WHEN active=1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ?",
                 [now, args.id])
    conn.commit()
    ev = conn.execute("SELECT * FROM kali_calendar WHERE id = ?", [args.id]).fetchone()
    conn.close()
    if ev:
        state = '🔔 Active' if ev['active'] else '🔇 Inactive'
        print(f"{state}: \"{ev['title']}\" (#{args.id})")
    else:
        print(f"❌ Event #{args.id} not found")


def cmd_move(args):
    conn = get_db()
    now = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    fields = ["event_date = ?", "notified = 0", "updated_at = ?"]
    params = [args.date, now]
    if args.time:
        fields.append("event_time = ?")
        params.append(args.time)

    params.append(args.id)
    conn.execute(f"UPDATE kali_calendar SET {', '.join(fields)} WHERE id = ?", params)
    conn.commit()
    ev = conn.execute("SELECT * FROM kali_calendar WHERE id = ?", [args.id]).fetchone()
    conn.close()
    if ev:
        time_str = ev['event_time'][:5] if ev['event_time'] else 'All day'
        print(f"📦 Moved #{args.id} \"{ev['title']}\" → {ev['event_date']} {time_str}")
    else:
        print(f"❌ Event #{args.id} not found")


def cmd_search(args):
    conn = get_db()
    q = f"%{args.query}%"
    rows = conn.execute(
        "SELECT * FROM kali_calendar WHERE title LIKE ? OR description LIKE ? ORDER BY event_date DESC LIMIT 20",
        [q, q]).fetchall()
    conn.close()

    print(f"🔍 Search: \"{args.query}\" ({len(rows)} results)")
    print("─" * 50)
    for ev in rows:
        print(format_event(dict(ev)))


def cmd_overdue(args):
    conn = get_db()
    today = datetime.now().strftime('%Y-%m-%d')
    rows = conn.execute(
        "SELECT * FROM kali_calendar WHERE status = 'pending' AND active = 1 AND event_date < ? ORDER BY event_date ASC",
        [today]).fetchall()
    conn.close()

    print(f"⚠️ Overdue items: {len(rows)}")
    print("─" * 50)
    if not rows:
        print("  None — all caught up!")
    for ev in rows:
        days_late = (datetime.now() - datetime.strptime(ev['event_date'], '%Y-%m-%d')).days
        print(f"{format_event(dict(ev))}  ({days_late}d overdue)")


def cmd_upcoming(args):
    conn = get_db()
    today = datetime.now().strftime('%Y-%m-%d')
    days = args.days or 7
    end = (datetime.now() + timedelta(days=days)).strftime('%Y-%m-%d')
    rows = conn.execute(
        "SELECT * FROM kali_calendar WHERE event_date BETWEEN ? AND ? AND active = 1 AND status = 'pending' ORDER BY event_date ASC, event_time ASC",
        [today, end]).fetchall()
    conn.close()

    print(f"📅 Upcoming ({days} days): {len(rows)} events")
    print("─" * 50)
    if not rows:
        print("  Nothing scheduled.")
    current_date = None
    for ev in rows:
        if ev['event_date'] != current_date:
            current_date = ev['event_date']
            dt = datetime.strptime(current_date, '%Y-%m-%d')
            print(f"\n  📆 {dt.strftime('%A, %B %d')}")
        print(format_event(dict(ev)))


def cmd_stats(args):
    conn = get_db()
    total = conn.execute("SELECT COUNT(*) FROM kali_calendar").fetchone()[0]
    active = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE active = 1 AND status = 'pending'").fetchone()[0]
    completed = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE status = 'completed'").fetchone()[0]
    today_count = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE event_date = date('now')").fetchone()[0]
    overdue = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE status = 'pending' AND active = 1 AND event_date < date('now')").fetchone()[0]
    recurring = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE recurrence != 'none'").fetchone()[0]
    by_master = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE created_by = 'Master'").fetchone()[0]
    by_kali = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE created_by = 'Kali'").fetchone()[0]
    high_pri = conn.execute("SELECT COUNT(*) FROM kali_calendar WHERE priority = 'high' AND status = 'pending'").fetchone()[0]
    conn.close()

    print("📊 Calendar Statistics")
    print("─" * 40)
    print(f"  Total events:     {total}")
    print(f"  Active/Pending:   {active}")
    print(f"  Completed:        {completed}")
    print(f"  Today:            {today_count}")
    print(f"  Overdue:          {overdue}")
    print(f"  Recurring:        {recurring}")
    print(f"  High priority:    {high_pri}")
    print(f"  Created by Master:{by_master}")
    print(f"  Created by Kali:  {by_kali}")


def main():
    parser = argparse.ArgumentParser(description='Kali Calendar Manager — Full CRUD access')
    sub = parser.add_subparsers(dest='command', help='Command')

    # list
    p = sub.add_parser('list', help='List events in date range')
    p.add_argument('--date', help='Start date (YYYY-MM-DD)')
    p.add_argument('--range', type=int, help='Number of days to show (default 30)')
    p.add_argument('--filter', choices=['all','active','completed','overdue'], default='all')
    p.add_argument('--verbose', '-v', action='store_true')

    # today
    sub.add_parser('today', help="Show today's events")

    # add
    p = sub.add_parser('add', help='Add new event/reminder/task')
    p.add_argument('--title', required=True, help='Event title')
    p.add_argument('--date', required=True, help='Date (YYYY-MM-DD)')
    p.add_argument('--time', help='Time (HH:MM)')
    p.add_argument('--end-date', help='End date')
    p.add_argument('--end-time', help='End time')
    p.add_argument('--type', choices=['reminder','task','event'], default='reminder')
    p.add_argument('--priority', choices=['high','normal','low'], default='normal')
    p.add_argument('--description', help='Description')
    p.add_argument('--location', help='Location (address or place name, opens Google Maps)')
    p.add_argument('--recurrence', choices=['none','daily','weekly','monthly','yearly'], default='none')
    p.add_argument('--recurrence-end', help='Recurrence end date')
    p.add_argument('--notify', type=int, default=15, help='Minutes before to notify')
    p.add_argument('--no-notify', action='store_true', help='Disable Telegram notification')
    p.add_argument('--all-day', action='store_true')
    p.add_argument('--by', default='Master', help='Created by (Master or Kali)')

    # edit
    p = sub.add_parser('edit', help='Edit an existing event')
    p.add_argument('--id', type=int, required=True)
    p.add_argument('--title')
    p.add_argument('--description')
    p.add_argument('--location', help='Location (address or place name)')
    p.add_argument('--date')
    p.add_argument('--time')
    p.add_argument('--end-date')
    p.add_argument('--end-time')
    p.add_argument('--type', choices=['reminder','task','event'])
    p.add_argument('--priority', choices=['high','normal','low'])
    p.add_argument('--status', choices=['pending','completed'])
    p.add_argument('--active', choices=['0','1'])
    p.add_argument('--recurrence', choices=['none','daily','weekly','monthly','yearly'])
    p.add_argument('--recurrence-end')
    p.add_argument('--color')
    p.add_argument('--notify', type=int)

    # delete
    p = sub.add_parser('delete', help='Delete an event')
    p.add_argument('--id', type=int, required=True)

    # complete
    p = sub.add_parser('complete', help='Mark event as completed')
    p.add_argument('--id', type=int, required=True)

    # toggle
    p = sub.add_parser('toggle', help='Toggle active/inactive')
    p.add_argument('--id', type=int, required=True)

    # move
    p = sub.add_parser('move', help='Move event to new date/time')
    p.add_argument('--id', type=int, required=True)
    p.add_argument('--date', required=True, help='New date')
    p.add_argument('--time', help='New time')

    # search
    p = sub.add_parser('search', help='Search events by keyword')
    p.add_argument('--query', required=True)

    # overdue
    sub.add_parser('overdue', help='Show overdue items')

    # upcoming
    p = sub.add_parser('upcoming', help='Show upcoming events')
    p.add_argument('--days', type=int, default=7)

    # stats
    sub.add_parser('stats', help='Calendar statistics')

    args = parser.parse_args()

    if not args.command:
        parser.print_help()
        return

    commands = {
        'list': cmd_list, 'today': cmd_today, 'add': cmd_add,
        'edit': cmd_edit, 'delete': cmd_delete, 'complete': cmd_complete,
        'toggle': cmd_toggle, 'move': cmd_move, 'search': cmd_search,
        'overdue': cmd_overdue, 'upcoming': cmd_upcoming, 'stats': cmd_stats,
    }

    fn = commands.get(args.command)
    if fn:
        fn(args)
    else:
        parser.print_help()


if __name__ == '__main__':
    main()
