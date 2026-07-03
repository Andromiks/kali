#!/usr/bin/env python3
"""
Kali Memory Search Tool
Quickly recall anything from my 3,385+ memories
Usage: python3 memory_search.py "search term"
"""

import sqlite3
import sys
from pathlib import Path
from datetime import datetime

DB_PATH = Path(__file__).parent / "kali_memory.db"

def search_memories(query, limit=10):
    """Search all memories using FTS5"""
    conn = sqlite3.connect(str(DB_PATH))
    conn.row_factory = sqlite3.Row
    
    results = conn.execute(
        """SELECT m.id, m.timestamp, m.role, m.content, 
                  s.session_key, s.label as session_label
           FROM messages_fts fts
           JOIN messages m ON fts.rowid = m.id
           JOIN sessions s ON m.session_id = s.id
           WHERE messages_fts MATCH ?
           ORDER BY m.timestamp DESC
           LIMIT ?""",
        (query, limit)
    ).fetchall()
    
    conn.close()
    return results

def format_result(row):
    """Format a single result for display"""
    date = row['timestamp'][:16] if row['timestamp'] else 'Unknown'
    role = row['role'].upper()
    preview = row['content'][:100].replace('\n', ' ')
    return f"[{date}] {role}: {preview}..."

def main():
    if len(sys.argv) < 2:
        print("Usage: python3 memory_search.py 'search term'")
        print("Examples:")
        print("  python3 memory_search.py 'dashboard'")
        print("  python3 memory_search.py 'sudo password'")
        print("  python3 memory_search.py 'training'")
        return
    
    query = sys.argv[1]
    print(f"🔍 Searching memories for: '{query}'")
    print("="*60)
    
    results = search_memories(query)
    
    if results:
        print(f"Found {len(results)} memories:\n")
        for i, row in enumerate(results, 1):
            print(f"{i}. {format_result(row)}")
        print("\n" + "="*60)
        print("✅ Search complete")
    else:
        print("❌ No memories found matching that query")

if __name__ == "__main__":
    main()
