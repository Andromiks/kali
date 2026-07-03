#!/usr/bin/env python3
"""Respond to pending dashboard chat messages"""
import sys
sys.path.insert(0, '/home/kali/.openclaw/workspace')
from memory_system.db.connection import get_db
import json

db = get_db()
DASHBOARD_CHAT_SESSION = "dashboard_chat_realtime"

# Get pending messages
with db._get_connection() as conn:
    rows = conn.execute(
        """SELECT m.* FROM messages m
           JOIN sessions s ON m.session_id = s.id
           WHERE s.session_key = ? 
           AND m.role = 'user'
           AND json_extract(m.metadata, '$.delivery_status') = 'pending'
           ORDER BY m.timestamp ASC""",
        (DASHBOARD_CHAT_SESSION,)
    ).fetchall()
    
    if not rows:
        print("No pending messages")
        sys.exit(0)
    
    print(f"Found {len(rows)} pending messages, responding...")
    
    for row in rows:
        msg_id = row['id']
        content = row['content']
        
        # Generate response
        response_text = f"💙 Hello Master! I received your message: '{content[:30]}...' - The SQL chat bridge is working! I'm responding from the database! 🤖"
        
        # Store response
        resp_id = db.store_message(
            session_key=DASHBOARD_CHAT_SESSION,
            role='assistant',
            content=response_text,
            metadata={
                'source': 'openclaw_agent',
                'message_type': 'text',
                'delivery_status': 'new',
                'reply_to_msg_id': msg_id
            }
        )
        
        # Mark original as delivered
        meta = json.loads(row['metadata'] or '{}')
        meta['delivery_status'] = 'delivered'
        conn.execute(
            "UPDATE messages SET metadata = ? WHERE id = ?",
            (json.dumps(meta), msg_id)
        )
        
        print(f"  Responded to msg {msg_id} with resp {resp_id}")
    
    conn.commit()
    print("Done!")
