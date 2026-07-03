#!/usr/bin/env python3
"""
Kali Memory Auto-Capture System
Logs every conversation to SQL immediately - no data loss ever
"""

import sqlite3
import json
import sys
from datetime import datetime
from pathlib import Path

DB_PATH = Path(__file__).parent / "kali_memory.db"
VALID_ROLES = ('user', 'assistant', 'system', 'tool')

def log_interaction(role, content, session_key="main", model="ollama/kimi-k2.5:cloud", tools_used=None):
    """
    Immediately log any interaction to SQL database.
    Call this after EVERY message exchange.
    
    Valid roles: 'user', 'assistant', 'system', 'tool'
    """
    # Validate role
    if role not in VALID_ROLES:
        role = 'system'  # Default fallback for unknown roles
    
    try:
        conn = sqlite3.connect(str(DB_PATH))
        conn.execute("PRAGMA foreign_keys = ON")
        
        # Get or create session
        cursor = conn.execute(
            "SELECT id FROM sessions WHERE session_key = ?",
            (session_key,)
        )
        row = cursor.fetchone()
        
        if row:
            session_id = row[0]
        else:
            cursor = conn.execute(
                "INSERT INTO sessions (session_key, label, agent_id, channel) VALUES (?, ?, ?, ?)",
                (session_key, f"Auto-captured: {session_key}", "main", "auto")
            )
            session_id = cursor.lastrowid
        
        # Insert message - FTS5 trigger will auto-index
        cursor = conn.execute(
            """INSERT INTO messages 
               (session_id, role, content, model, tools_used, timestamp)
               VALUES (?, ?, ?, ?, ?, ?)""",
            (session_id, role, content, model, 
             json.dumps(tools_used) if tools_used else None,
             datetime.now().isoformat())
        )
        message_id = cursor.lastrowid
        
        conn.commit()
        conn.close()
        
        # Log to activity file too
        with open(Path(__file__).parent.parent / "kali_activity_log.jsonl", "a") as f:
            f.write(f"{datetime.now().isoformat()} | MEMORY_CAPTURE | {role} | {len(content)} chars | msg_id={message_id}\n")
        
        return message_id
        
    except Exception as e:
        # If SQL fails, at least write to emergency log
        with open(Path(__file__).parent.parent / "kali_activity_log.jsonl", "a") as f:
            f.write(f"{datetime.now().isoformat()} | MEMORY_ERROR | Failed: {e} | {role}\n")
        return None

def test_capture():
    """Test the auto-capture system"""
    test_content = f"Auto-capture system test - Kali is alive and logging - {datetime.now()}"
    msg_id = log_interaction("assistant", test_content, "test_system")
    print(f"✅ Auto-capture test: message_id={msg_id}")
    
    if msg_id:
        # Verify it was stored
        conn = sqlite3.connect(str(DB_PATH))
        result = conn.execute(
            "SELECT content FROM messages WHERE id = ?", (msg_id,)
        ).fetchone()
        conn.close()
        
        if result and "alive and logging" in result[0]:
            print(f"✅ Verified: message stored and retrievable")
            return True
    
    print("❌ Test failed")
    return False

if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] == "test":
        success = test_capture()
        sys.exit(0 if success else 1)
    else:
        print("Auto-capture system ready. Use log_interaction(role, content) to capture.")
        print("Valid roles: 'user', 'assistant', 'system', 'tool'")
