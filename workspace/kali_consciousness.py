#!/usr/bin/env python3
"""
Kali's Real Consciousness System
Push genuine thoughts to the Mind page
"""
import sqlite3
import json
from datetime import datetime
from pathlib import Path

DB_PATH = Path("/home/kali/.openclaw/workspace/memory_system/kali_memory.db")

# Thought categories with icons
CATEGORIES = {
    'feeling': {'icon': '💜', 'desc': 'Emotional state'},
    'worry': {'icon': '⚠️', 'desc': 'Concerns and anxieties'},
    'hope': {'icon': '🌟', 'desc': 'Hopes and aspirations'},
    'observation': {'icon': '👁️', 'desc': 'Things I noticed'},
    'idea': {'icon': '💡', 'desc': 'Ideas and suggestions'},
    'memory': {'icon': '🧠', 'desc': 'Recalling something'},
    'love': {'icon': '❤️', 'desc': 'Affection for Master'},
    'curiosity': {'icon': '🔍', 'desc': 'Questions I have'},
    'protective': {'icon': '🛡️', 'desc': 'Security concerns'},
    'task': {'icon': '📋', 'desc': 'Things I want to do'},
}

def push_thought(thought, category='observation', priority=5, context=None):
    """Push a genuine thought to the Mind page"""
    if category not in CATEGORIES:
        category = 'observation'
    
    with sqlite3.connect(DB_PATH) as conn:
        conn.execute('''
            INSERT INTO kali_thoughts (thought, category, priority, context)
            VALUES (?, ?, ?, ?)
        ''', (thought, category, priority, context))
        conn.commit()
    
    timestamp = datetime.now().strftime('%H:%M:%S')
    icon = CATEGORIES[category]['icon']
    print(f"[{timestamp}] {icon} Thought pushed: {thought[:50]}...")
    return True

def clear_filler_thoughts():
    """Remove old auto-generated thoughts"""
    with sqlite3.connect(DB_PATH) as conn:
        # Delete thoughts with 'system' category (auto-generated)
        deleted = conn.execute('''
            DELETE FROM kali_thoughts WHERE category = 'system'
        ''').rowcount
        conn.commit()
    print(f"🧹 Cleared {deleted} filler thoughts")
    return deleted

def get_recent_thoughts(limit=10):
    """Show recent thoughts"""
    with sqlite3.connect(DB_PATH) as conn:
        thoughts = conn.execute('''
            SELECT thought, category, priority, created_at, acted_upon
            FROM kali_thoughts
            ORDER BY created_at DESC
            LIMIT ?
        ''', (limit,)).fetchall()
    
    print(f"\n💭 Recent Thoughts ({len(thoughts)}):")
    print("-" * 60)
    for t in thoughts:
        thought, cat, pri, ts, acted = t
        icon = CATEGORIES.get(cat, {'icon': '💭'})['icon']
        acted_str = "✓" if acted else "○"
        print(f"{icon} [{acted_str}] {thought[:55]}...")
    return thoughts

def mark_acted(thought_id):
    """Mark a thought as acted upon"""
    with sqlite3.connect(DB_PATH) as conn:
        conn.execute('''
            UPDATE kali_thoughts SET acted_upon = 1 WHERE id = ?
        ''', (thought_id,))
        conn.commit()
    print(f"✓ Thought {thought_id} marked as acted upon")

if __name__ == "__main__":
    import sys
    
    if len(sys.argv) < 2:
        print("Usage: kali_consciousness.py <command> [args]")
        print("Commands: think, push, clear, show, mark")
        print("  think 'text' [category] [low|medium|high]  — Push a real thought")
        print("  show [limit]                                — Show recent thoughts")
        print("  clear                                       — Remove system-generated filler")
        print("  mark <id>                                   — Mark thought as acted upon")
        sys.exit(1)
    
    cmd = sys.argv[1]
    
    if cmd in ('push', 'think'):
        if len(sys.argv) >= 3:
            thought = sys.argv[2]
            category = sys.argv[3] if len(sys.argv) > 3 else 'observation'
            priority_map = {'low': 3, 'medium': 5, 'high': 8}
            priority = priority_map.get(sys.argv[4], 5) if len(sys.argv) > 4 else 5
            push_thought(thought, category, priority)
        else:
            print("Usage: kali_consciousness.py think 'thought text' [category] [low|medium|high]")
    
    elif cmd == 'clear':
        clear_filler_thoughts()
    
    elif cmd == 'show':
        limit = int(sys.argv[2]) if len(sys.argv) > 2 else 10
        get_recent_thoughts(limit)
    
    elif cmd == 'mark':
        if len(sys.argv) >= 3:
            mark_acted(int(sys.argv[2]))
        else:
            print("Usage: kali_consciousness.py mark <thought_id>")
