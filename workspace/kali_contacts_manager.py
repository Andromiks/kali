#!/usr/bin/env python3
"""
KALI CONTACTS MANAGER
Full CRUD access to the contacts system for Kali.
Kali can: list, add, edit, delete, search, favorite, manage categories.

Usage:
    python3 kali_contacts_manager.py list [--category ID] [--favorites] [--search "query"]
    python3 kali_contacts_manager.py get --id 5
    python3 kali_contacts_manager.py add --name "John Doe" [--nickname JD] [--company Acme] [--job "Developer"] [--category 1] [--notes "..."] [--by Kali]
    python3 kali_contacts_manager.py add-detail --contact-id 5 --type email --value "john@example.com" [--label "Work"] [--primary]
    python3 kali_contacts_manager.py edit --id 5 [--name "New Name"] [--company "New Co"] [--category 2]
    python3 kali_contacts_manager.py delete --id 5
    python3 kali_contacts_manager.py favorite --id 5
    python3 kali_contacts_manager.py search --query "john"
    python3 kali_contacts_manager.py categories
    python3 kali_contacts_manager.py add-category --name "Clients" [--icon "💰"]
    python3 kali_contacts_manager.py delete-category --id 6
    python3 kali_contacts_manager.py stats
"""

import sqlite3
import json
import sys
import argparse
from pathlib import Path

DB_PATH = Path.home() / '.openclaw' / 'workspace' / 'memory_system' / 'kali_memory.db'

DETAIL_TYPES = ['email', 'phone', 'address', 'telegram', 'whatsapp', 'discord', 'signal', 'website', 'twitter', 'github', 'other']
DETAIL_ICONS = {
    'email': '📧', 'phone': '📱', 'address': '📍', 'telegram': '✈️',
    'whatsapp': '💬', 'discord': '🎮', 'signal': '🔒', 'website': '🌐',
    'twitter': '🐦', 'github': '🐙', 'other': '📝'
}


def get_db():
    conn = sqlite3.connect(str(DB_PATH))
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    # Ensure tables exist
    conn.execute("""CREATE TABLE IF NOT EXISTS kali_contacts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL, nickname TEXT, category_id INTEGER,
        company TEXT, job_title TEXT, notes TEXT,
        avatar_color TEXT DEFAULT '#6366f1', favorite INTEGER DEFAULT 0,
        created_by TEXT DEFAULT 'Master',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )""")
    conn.execute("""CREATE TABLE IF NOT EXISTS kali_contact_details (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        contact_id INTEGER NOT NULL, detail_type TEXT NOT NULL,
        label TEXT DEFAULT '', value TEXT NOT NULL, is_primary INTEGER DEFAULT 0,
        FOREIGN KEY (contact_id) REFERENCES kali_contacts(id) ON DELETE CASCADE
    )""")
    conn.execute("""CREATE TABLE IF NOT EXISTS kali_contact_categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE, color TEXT DEFAULT '#6366f1',
        icon TEXT DEFAULT '👤', sort_order INTEGER DEFAULT 0
    )""")
    return conn


def get_details(conn, contact_id):
    return conn.execute("SELECT * FROM kali_contact_details WHERE contact_id = ? ORDER BY is_primary DESC, detail_type", [contact_id]).fetchall()


def get_category(conn, cat_id):
    if not cat_id:
        return None
    return conn.execute("SELECT * FROM kali_contact_categories WHERE id = ?", [cat_id]).fetchone()


def format_contact(conn, c, verbose=False):
    fav = '⭐' if c['favorite'] else '  '
    cat = get_category(conn, c['category_id'])
    cat_str = f" [{cat['icon']} {cat['name']}]" if cat else ''
    sub = ' · '.join(filter(None, [c['job_title'], c['company']]))
    sub_str = f" ({sub})" if sub else ''

    line = f"  {fav} [{c['id']:>3}] {c['name']}{sub_str}{cat_str}"

    if verbose or True:
        details = get_details(conn, c['id'])
        for d in details:
            icon = DETAIL_ICONS.get(d['detail_type'], '📝')
            primary = ' ★' if d['is_primary'] else ''
            label = f" ({d['label']})" if d['label'] else ''
            line += f"\n        {icon} {d['value']}{label}{primary}"

    if verbose and c['notes']:
        line += f"\n        📝 {c['notes']}"

    return line


def cmd_list(args):
    conn = get_db()
    where = "WHERE 1=1"
    params = []

    if args.category:
        where += " AND c.category_id = ?"
        params.append(int(args.category))
    if args.favorites:
        where += " AND c.favorite = 1"

    if args.search:
        where += " AND (c.name LIKE ? OR c.nickname LIKE ? OR c.company LIKE ?)"
        s = f"%{args.search}%"
        params.extend([s, s, s])

    rows = conn.execute(f"""SELECT c.* FROM kali_contacts c {where}
        ORDER BY c.favorite DESC, c.name ASC""", params).fetchall()

    print(f"👥 Contacts: {len(rows)} found")
    print("─" * 60)
    if not rows:
        print("  No contacts.")
    for c in rows:
        print(format_contact(conn, dict(c)))
    conn.close()


def cmd_get(args):
    conn = get_db()
    c = conn.execute("SELECT * FROM kali_contacts WHERE id = ?", [args.id]).fetchone()
    if not c:
        print(f"❌ Contact #{args.id} not found")
        conn.close()
        return
    print(format_contact(conn, dict(c), verbose=True))
    conn.close()


def cmd_add(args):
    conn = get_db()
    conn.execute("""INSERT INTO kali_contacts (name, nickname, category_id, company, job_title, notes, avatar_color, favorite, created_by)
        VALUES (?,?,?,?,?,?,?,?,?)""", [
        args.name, args.nickname or '', args.category or None,
        args.company or '', args.job or '', args.notes or '',
        '#6366f1', 0, args.by or 'Master'
    ])
    conn.commit()
    cid = conn.execute("SELECT last_insert_rowid()").fetchone()[0]
    conn.close()
    print(f"✅ Created contact #{cid}: \"{args.name}\"")
    print(f"   Use: python3 kali_contacts_manager.py add-detail --contact-id {cid} --type email --value \"email@example.com\"")
    print(json.dumps({"ok": True, "id": cid, "name": args.name}))


def cmd_add_detail(args):
    conn = get_db()
    c = conn.execute("SELECT * FROM kali_contacts WHERE id = ?", [args.contact_id]).fetchone()
    if not c:
        print(f"❌ Contact #{args.contact_id} not found")
        conn.close()
        return

    conn.execute("INSERT INTO kali_contact_details (contact_id, detail_type, label, value, is_primary) VALUES (?,?,?,?,?)",
        [args.contact_id, args.type, args.label or '', args.value, 1 if args.primary else 0])
    conn.commit()
    conn.close()
    icon = DETAIL_ICONS.get(args.type, '📝')
    print(f"✅ Added {icon} {args.type} to \"{c['name']}\": {args.value}")


def cmd_edit(args):
    conn = get_db()
    fields = []
    params = []
    for field in ['name', 'nickname', 'company', 'job', 'notes', 'category']:
        val = getattr(args, field, None)
        if val is not None:
            db_field = field
            if field == 'job': db_field = 'job_title'
            if field == 'category': db_field = 'category_id'
            fields.append(f"{db_field} = ?")
            params.append(val)

    if not fields:
        print("❌ No fields to update.")
        return

    fields.append("updated_at = datetime('now')")
    params.append(args.id)
    conn.execute(f"UPDATE kali_contacts SET {', '.join(fields)} WHERE id = ?", params)
    conn.commit()
    c = conn.execute("SELECT * FROM kali_contacts WHERE id = ?", [args.id]).fetchone()
    conn.close()
    if c:
        print(f"✅ Updated #{args.id}: \"{c['name']}\"")
    else:
        print(f"❌ Contact #{args.id} not found")


def cmd_delete(args):
    conn = get_db()
    c = conn.execute("SELECT * FROM kali_contacts WHERE id = ?", [args.id]).fetchone()
    if not c:
        print(f"❌ Contact #{args.id} not found")
        conn.close()
        return
    conn.execute("DELETE FROM kali_contact_details WHERE contact_id = ?", [args.id])
    conn.execute("DELETE FROM kali_contacts WHERE id = ?", [args.id])
    conn.commit()
    conn.close()
    print(f"🗑️ Deleted #{args.id}: \"{c['name']}\"")


def cmd_favorite(args):
    conn = get_db()
    conn.execute("UPDATE kali_contacts SET favorite = CASE WHEN favorite=1 THEN 0 ELSE 1 END, updated_at=datetime('now') WHERE id=?", [args.id])
    conn.commit()
    c = conn.execute("SELECT * FROM kali_contacts WHERE id = ?", [args.id]).fetchone()
    conn.close()
    if c:
        state = '⭐ Favorited' if c['favorite'] else '☆ Unfavorited'
        print(f"{state}: \"{c['name']}\"")
    else:
        print(f"❌ Contact #{args.id} not found")


def cmd_search(args):
    conn = get_db()
    q = f"%{args.query}%"
    rows = conn.execute("""SELECT DISTINCT c.* FROM kali_contacts c
        LEFT JOIN kali_contact_details d ON d.contact_id = c.id
        WHERE c.name LIKE ? OR c.nickname LIKE ? OR c.company LIKE ? OR d.value LIKE ?
        ORDER BY c.name ASC LIMIT 30""", [q, q, q, q]).fetchall()

    print(f"🔍 Search: \"{args.query}\" ({len(rows)} results)")
    print("─" * 60)
    for c in rows:
        print(format_contact(conn, dict(c)))
    conn.close()


def cmd_categories(args):
    conn = get_db()
    cats = conn.execute("""SELECT c.*, (SELECT COUNT(*) FROM kali_contacts WHERE category_id = c.id) AS cnt
        FROM kali_contact_categories c ORDER BY c.sort_order""").fetchall()
    print("📂 Categories:")
    print("─" * 40)
    for cat in cats:
        print(f"  [{cat['id']:>2}] {cat['icon']} {cat['name']} ({cat['cnt']} contacts)")
    conn.close()


def cmd_add_category(args):
    conn = get_db()
    max_order = conn.execute("SELECT COALESCE(MAX(sort_order),0) FROM kali_contact_categories").fetchone()[0]
    conn.execute("INSERT INTO kali_contact_categories (name, icon, sort_order) VALUES (?,?,?)",
        [args.name, args.icon or '👤', max_order + 1])
    conn.commit()
    cid = conn.execute("SELECT last_insert_rowid()").fetchone()[0]
    conn.close()
    print(f"✅ Created category #{cid}: {args.icon or '👤'} {args.name}")


def cmd_delete_category(args):
    conn = get_db()
    cat = conn.execute("SELECT * FROM kali_contact_categories WHERE id = ?", [args.id]).fetchone()
    if not cat:
        print(f"❌ Category #{args.id} not found")
        conn.close()
        return
    conn.execute("UPDATE kali_contacts SET category_id = NULL WHERE category_id = ?", [args.id])
    conn.execute("DELETE FROM kali_contact_categories WHERE id = ?", [args.id])
    conn.commit()
    conn.close()
    print(f"🗑️ Deleted category: {cat['icon']} {cat['name']}")


def cmd_stats(args):
    conn = get_db()
    total = conn.execute("SELECT COUNT(*) FROM kali_contacts").fetchone()[0]
    favs = conn.execute("SELECT COUNT(*) FROM kali_contacts WHERE favorite = 1").fetchone()[0]
    cats = conn.execute("SELECT COUNT(*) FROM kali_contact_categories").fetchone()[0]
    details = conn.execute("SELECT COUNT(*) FROM kali_contact_details").fetchone()[0]
    by_master = conn.execute("SELECT COUNT(*) FROM kali_contacts WHERE created_by = 'Master'").fetchone()[0]
    by_kali = conn.execute("SELECT COUNT(*) FROM kali_contacts WHERE created_by = 'Kali'").fetchone()[0]

    # Detail type breakdown
    types = conn.execute("SELECT detail_type, COUNT(*) as cnt FROM kali_contact_details GROUP BY detail_type ORDER BY cnt DESC").fetchall()

    conn.close()

    print("📊 Contacts Statistics")
    print("─" * 40)
    print(f"  Total contacts:   {total}")
    print(f"  Favorites:        {favs}")
    print(f"  Categories:       {cats}")
    print(f"  Total details:    {details}")
    print(f"  By Master:        {by_master}")
    print(f"  By Kali:          {by_kali}")
    if types:
        print(f"\n  Detail breakdown:")
        for t in types:
            icon = DETAIL_ICONS.get(t['detail_type'], '📝')
            print(f"    {icon} {t['detail_type']}: {t['cnt']}")


def main():
    parser = argparse.ArgumentParser(description='Kali Contacts Manager — Full CRUD access')
    sub = parser.add_subparsers(dest='command', help='Command')

    # list
    p = sub.add_parser('list', help='List contacts')
    p.add_argument('--category', help='Filter by category ID')
    p.add_argument('--favorites', action='store_true', help='Show favorites only')
    p.add_argument('--search', help='Search query')

    # get
    p = sub.add_parser('get', help='Get single contact')
    p.add_argument('--id', type=int, required=True)

    # add
    p = sub.add_parser('add', help='Add new contact')
    p.add_argument('--name', required=True, help='Full name')
    p.add_argument('--nickname', help='Nickname')
    p.add_argument('--company', help='Company')
    p.add_argument('--job', help='Job title')
    p.add_argument('--category', type=int, help='Category ID')
    p.add_argument('--notes', help='Notes')
    p.add_argument('--by', default='Master', help='Created by (Master or Kali)')

    # add-detail
    p = sub.add_parser('add-detail', help='Add detail to contact')
    p.add_argument('--contact-id', type=int, required=True)
    p.add_argument('--type', required=True, choices=DETAIL_TYPES)
    p.add_argument('--value', required=True)
    p.add_argument('--label', help='Label (e.g. Work, Personal)')
    p.add_argument('--primary', action='store_true', help='Mark as primary')

    # edit
    p = sub.add_parser('edit', help='Edit contact')
    p.add_argument('--id', type=int, required=True)
    p.add_argument('--name')
    p.add_argument('--nickname')
    p.add_argument('--company')
    p.add_argument('--job')
    p.add_argument('--category', type=int)
    p.add_argument('--notes')

    # delete
    p = sub.add_parser('delete', help='Delete contact')
    p.add_argument('--id', type=int, required=True)

    # favorite
    p = sub.add_parser('favorite', help='Toggle favorite')
    p.add_argument('--id', type=int, required=True)

    # search
    p = sub.add_parser('search', help='Search contacts')
    p.add_argument('--query', required=True)

    # categories
    sub.add_parser('categories', help='List categories')

    # add-category
    p = sub.add_parser('add-category', help='Add category')
    p.add_argument('--name', required=True)
    p.add_argument('--icon', default='👤')

    # delete-category
    p = sub.add_parser('delete-category', help='Delete category')
    p.add_argument('--id', type=int, required=True)

    # stats
    sub.add_parser('stats', help='Contact statistics')

    args = parser.parse_args()
    if not args.command:
        parser.print_help()
        return

    commands = {
        'list': cmd_list, 'get': cmd_get, 'add': cmd_add,
        'add-detail': cmd_add_detail, 'edit': cmd_edit, 'delete': cmd_delete,
        'favorite': cmd_favorite, 'search': cmd_search,
        'categories': cmd_categories, 'add-category': cmd_add_category,
        'delete-category': cmd_delete_category, 'stats': cmd_stats,
    }

    fn = commands.get(args.command)
    if fn:
        fn(args)
    else:
        parser.print_help()


if __name__ == '__main__':
    main()
