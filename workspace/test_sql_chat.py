#!/usr/bin/env python3
"""Test SQL Chat System"""
import sys
sys.path.insert(0, '/home/kali/.openclaw/workspace')
from memory_system.db.connection import get_db
import json

db = get_db()
DASHBOARD_CHAT_SESSION = "dashboard_chat_realtime"

print("🧪 Testing SQL Chat System\n")

# 1. Create/verify session
print("1. Creating dashboard chat session...")
session_id, created = db.get_or_create_session(
    DASHBOARD_CHAT_SESSION,
    label="Dashboard Real-Time Chat",
    channel="dashboard_websocket"
)
print(f"   Session ID: {session_id}, Created new: {created}")

# 2. Store a test message from Master
print("\n2. Storing test message from Master...")
msg_id = db.store_message(
    session_key=DASHBOARD_CHAT_SESSION,
    role='user',
    content='Hello Kali, this is a test message from SQL chat!',
    metadata={
        'source': 'dashboard_websocket',
        'message_type': 'text',
        'delivery_status': 'pending',
        'dashboard_msg_id': 'test123'
    }
)
print(f"   Message stored with ID: {msg_id}")

# 3. Query pending messages
print("\n3. Querying pending messages...")
with db._get_connection() as conn:
    rows = conn.execute(
        """SELECT m.* FROM messages m
           JOIN sessions s ON m.session_id = s.id
           WHERE s.session_key = ? 
           AND m.role = 'user'
           AND json_extract(m.metadata, '$.delivery_status') = 'pending'
           ORDER BY m.timestamp DESC
           LIMIT 5""",
        (DASHBOARD_CHAT_SESSION,)
    ).fetchall()
    
    for row in rows:
        print(f"   Pending: {row['content'][:50]}... (ID: {row['id']})")

# 4. Store agent response
print("\n4. Storing agent response...")
resp_id = db.store_message(
    session_key=DASHBOARD_CHAT_SESSION,
    role='assistant',
    content='🤖 Hello Master! I received your SQL message! The chat system is working!',
    metadata={
        'source': 'openclaw_agent',
        'message_type': 'text',
        'delivery_status': 'new',
        'reply_to_msg_id': msg_id
    }
)
print(f"   Response stored with ID: {resp_id}")

# 5. Query new responses
print("\n5. Querying new (undelivered) responses...")
with db._get_connection() as conn:
    rows = conn.execute(
        """SELECT m.* FROM messages m
           JOIN sessions s ON m.session_id = s.id
           WHERE s.session_key = ? 
           AND m.role = 'assistant'
           AND json_extract(m.metadata, '$.delivery_status') = 'new'
           ORDER BY m.timestamp DESC""",
        (DASHBOARD_CHAT_SESSION,)
    ).fetchall()
    
    for row in rows:
        print(f"   New response: {row['content'][:50]}... (ID: {row['id']})")

# 6. Mark as delivered
print("\n6. Marking response as delivered...")
with db._get_connection() as conn:
    row = conn.execute(
        "SELECT metadata FROM messages WHERE id = ?",
        (resp_id,)
    ).fetchone()
    
    if row:
        meta = json.loads(row['metadata'] or '{}')
        meta['delivery_status'] = 'delivered'
        conn.execute(
            "UPDATE messages SET metadata = ? WHERE id = ?",
            (json.dumps(meta), resp_id)
        )
        conn.commit()
        print(f"   Message {resp_id} marked as delivered")

# 7. Get full conversation
print("\n7. Getting full conversation...")
conversation = db.get_conversation(DASHBOARD_CHAT_SESSION)
print(f"   Total messages in conversation: {len(conversation)}")
for msg in conversation:
    role = "👤 Master" if msg['role'] == 'user' else "🤖 Kali"
    print(f"   {role}: {msg['content'][:60]}...")

# 8. Get stats
print("\n8. Database stats:")
stats = db.get_stats()
print(f"   Total sessions: {stats['total_sessions']}")
print(f"   Total messages: {stats['total_messages']}")
print(f"   Messages by role: {stats['messages_by_role']}")

print("\n✅ SQL Chat System Test Complete!")
