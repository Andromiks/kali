#!/usr/bin/env python3
"""
KALI AUTO SKILLS MANAGER — Manage autonomously created skills
==============================================================
Lists, tests, promotes, deprecates, and cleans up auto-generated skills.
Works with kali_skill_creator.py (creates skills) and the evolution engine
(promotes high-confidence skills to SOUL.md).

Usage:
    python3 kali_auto_skills.py --list              # List all auto-skills
    python3 kali_auto_skills.py --stats             # Statistics
    python3 kali_auto_skills.py --promote <name>    # Move to main skills
    python3 kali_auto_skills.py --delete <name>     # Remove an auto-skill
    python3 kali_auto_skills.py --cleanup           # Remove stale/unused skills
    python3 kali_auto_skills.py --seed              # Seed skills from task history
"""

import json
import sqlite3
import sys
import os
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
DB_PATH = WORKSPACE / 'memory_system' / 'kali_memory.db'
AUTO_SKILLS_DIR = WORKSPACE / 'skills' / 'auto'
MAIN_SKILLS_DIR = WORKSPACE / 'skills'


def get_db():
    conn = sqlite3.connect(str(DB_PATH), timeout=30)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    return conn


def list_skills():
    """List all auto-created skills."""
    conn = get_db()
    rows = conn.execute('''
        SELECT skill_name, description, confidence, times_used, times_updated,
               created_at, last_used, promoted
        FROM kali_auto_skills
        ORDER BY confidence DESC, times_used DESC
    ''').fetchall()
    conn.close()

    if not rows:
        print("No auto-skills created yet.")
        print(f"\nSkills directory: {AUTO_SKILLS_DIR}")
        # Check if there are skill files on disk not in DB
        if AUTO_SKILLS_DIR.exists():
            disk_skills = [d.name for d in AUTO_SKILLS_DIR.iterdir() if d.is_dir()]
            if disk_skills:
                print(f"Found {len(disk_skills)} skill dirs on disk not in DB: {disk_skills}")
        return

    print(f"{'Name':<30} {'Conf':>5} {'Used':>5} {'Updated':>7} {'Status':<10} {'Created':<12}")
    print("-" * 85)
    for r in rows:
        status = '⭐ promoted' if r['promoted'] else 'active'
        created = r['created_at'][:10] if r['created_at'] else 'unknown'
        print(f"{r['skill_name']:<30} {r['confidence']:>5.2f} {r['times_used']:>5} "
              f"{r['times_updated']:>7} {status:<10} {created:<12}")
        if r['description']:
            print(f"  └─ {r['description'][:80]}")


def show_stats():
    """Show auto-skill statistics."""
    conn = get_db()

    total = conn.execute('SELECT COUNT(*) as cnt FROM kali_auto_skills').fetchone()['cnt']
    promoted = conn.execute('SELECT COUNT(*) as cnt FROM kali_auto_skills WHERE promoted = 1').fetchone()['cnt']
    avg_conf = conn.execute('SELECT AVG(confidence) as avg FROM kali_auto_skills').fetchone()['avg'] or 0
    total_uses = conn.execute('SELECT SUM(times_used) as s FROM kali_auto_skills').fetchone()['s'] or 0

    # Disk check
    disk_count = 0
    if AUTO_SKILLS_DIR.exists():
        disk_count = len([d for d in AUTO_SKILLS_DIR.iterdir() if d.is_dir()])

    print("=== AUTO-SKILL STATISTICS ===")
    print(f"  Total skills in DB: {total}")
    print(f"  Skills on disk: {disk_count}")
    print(f"  Promoted to main: {promoted}")
    print(f"  Average confidence: {avg_conf:.2f}")
    print(f"  Total times used: {total_uses}")

    # Task log stats for context
    tasks = conn.execute('SELECT COUNT(*) as cnt FROM kali_task_log').fetchone()['cnt']
    qualifying = conn.execute('''
        SELECT COUNT(*) as cnt FROM kali_task_log
        WHERE commands_count >= 3 OR (had_errors = 1 AND had_recovery = 1) OR user_correction = 1
    ''').fetchone()['cnt']
    print(f"\n  Total tasks logged: {tasks}")
    print(f"  Tasks qualifying for skill creation: {qualifying}")

    conn.close()


def promote_skill(name):
    """Move an auto-skill to main skills directory."""
    conn = get_db()
    row = conn.execute('SELECT * FROM kali_auto_skills WHERE skill_name = ?', (name,)).fetchone()
    if not row:
        print(f"Skill '{name}' not found in database.")
        conn.close()
        return

    src = AUTO_SKILLS_DIR / name
    dst = MAIN_SKILLS_DIR / name

    if not src.exists():
        print(f"Skill directory not found: {src}")
        conn.close()
        return

    if dst.exists():
        print(f"Main skill '{name}' already exists. Choose a different name.")
        conn.close()
        return

    import shutil
    shutil.move(str(src), str(dst))

    conn.execute('''
        UPDATE kali_auto_skills
        SET promoted = 1, skill_path = ?, confidence = 0.9
        WHERE skill_name = ?
    ''', (f"skills/{name}/SKILL.md", name))
    conn.commit()
    conn.close()

    print(f"✅ Skill '{name}' promoted to main skills directory.")


def delete_skill(name):
    """Remove an auto-skill from disk and database."""
    conn = get_db()

    skill_dir = AUTO_SKILLS_DIR / name
    if skill_dir.exists():
        import shutil
        shutil.rmtree(str(skill_dir))
        print(f"Removed directory: {skill_dir}")

    conn.execute('DELETE FROM kali_auto_skills WHERE skill_name = ?', (name,))
    conn.commit()
    conn.close()
    print(f"✅ Skill '{name}' deleted.")


def cleanup():
    """Remove skills with low confidence that haven't been used."""
    conn = get_db()
    stale = conn.execute('''
        SELECT skill_name FROM kali_auto_skills
        WHERE confidence < 0.3 AND times_used = 0
          AND created_at < datetime('now', '-30 days')
    ''').fetchall()

    for row in stale:
        delete_skill(row['skill_name'])

    if not stale:
        print("No stale skills to clean up.")
    else:
        print(f"Cleaned up {len(stale)} stale skill(s).")

    conn.close()


def seed_from_history():
    """Seed auto-skills by scanning task history for qualifying patterns."""
    print("Scanning task history for skill-worthy patterns...")
    sys.path.insert(0, str(WORKSPACE))

    conn = get_db()

    # Find sessions with 3+ successful commands
    sessions = conn.execute('''
        SELECT session_id, COUNT(*) as cnt,
               GROUP_CONCAT(command, ' | ') as commands,
               MIN(created_at) as first_cmd
        FROM kali_task_log
        WHERE exit_code = 0 AND session_id IS NOT NULL AND session_id != ''
        GROUP BY session_id
        HAVING COUNT(*) >= 3
        ORDER BY COUNT(*) DESC
        LIMIT 20
    ''').fetchall()

    print(f"Found {len(sessions)} sessions with 3+ successful commands.")

    from kali_skill_creator import SkillCreator
    sc = SkillCreator()
    created = 0

    for sess in sessions:
        # Get the first task in this session
        task = conn.execute('''
            SELECT * FROM kali_task_log
            WHERE session_id = ? AND exit_code = 0
            ORDER BY created_at ASC
            LIMIT 1
        ''', (sess['session_id'],)).fetchone()

        if task:
            try:
                result = sc.evaluate_for_skill(task['id'])
                if result:
                    created += 1
                    print(f"  ✅ Created skill from session {sess['session_id'][:8]}... ({sess['cnt']} commands)")
            except Exception as e:
                print(f"  ❌ Failed for session {sess['session_id'][:8]}...: {e}")

    sc.close()
    conn.close()
    print(f"\nSeeded {created} auto-skill(s) from task history.")


if __name__ == '__main__':
    if '--list' in sys.argv:
        list_skills()
    elif '--stats' in sys.argv:
        show_stats()
    elif '--promote' in sys.argv:
        idx = sys.argv.index('--promote')
        if idx + 1 < len(sys.argv):
            promote_skill(sys.argv[idx + 1])
        else:
            print("Usage: --promote <skill_name>")
    elif '--delete' in sys.argv:
        idx = sys.argv.index('--delete')
        if idx + 1 < len(sys.argv):
            delete_skill(sys.argv[idx + 1])
        else:
            print("Usage: --delete <skill_name>")
    elif '--cleanup' in sys.argv:
        cleanup()
    elif '--seed' in sys.argv:
        seed_from_history()
    else:
        print("Usage: python3 kali_auto_skills.py [--list|--stats|--promote|--delete|--cleanup|--seed]")
