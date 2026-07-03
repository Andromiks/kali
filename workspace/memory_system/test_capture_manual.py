#!/usr/bin/env python3
import sqlite3
from pathlib import Path
from datetime import datetime

db_path = Path(__file__).parent / "kali_memory.db"
print(f"DB path: {db_path}")
print(f"Exists: {db_path.exists()}")

try:
    conn = sqlite3.connect(str(db_path))
    print("✅ Connected")
    
    # Check if we can insert
    cursor = conn.execute("SELECT id FROM sessions LIMIT 1")
    session = cursor.fetchone()
    print(f"Found session: {session}")
    
    # Try insert with VALID role
    cursor = conn.execute(
        """INSERT INTO messages (session_id, role, content) 
           VALUES (?, ?, ?)""",
        (session[0] if session else 1, "assistant", f"Manual test {datetime.now()}")
    )
    mid = cursor.lastrowid
    conn.commit()
    print(f"✅ Inserted message_id: {mid}")
    
    # Verify
    result = conn.execute("SELECT content FROM messages WHERE id = ?", (mid,)).fetchone()
    print(f"✅ Verified: {result}")
    
    conn.close()
except Exception as e:
    print(f"❌ Error: {e}")
    import traceback
    traceback.print_exc()
