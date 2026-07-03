#!/usr/bin/env python3
"""
ROBUST CHAT BRIDGE - Bulletproof Master-Kali Communication
Features: Instant delivery, auto-retry, persistence, queue processing
"""
import sys
import json
import os
import time
import threading
from datetime import datetime
from pathlib import Path

sys.path.insert(0, '/home/kali/.openclaw/workspace')
from memory_system.db.connection import get_db

# Configuration
DASHBOARD_CHAT_SESSION = "dashboard_chat_realtime"
PENDING_FILE = Path('/home/kali/.openclaw/workspace/pending_messages.jsonl')
RESPONSE_FILE = Path('/home/kali/.openclaw/workspace/responses.jsonl')
LOCK_FILE = Path('/home/kali/.openclaw/workspace/chat_bridge.lock')

# Ensure files exist
PENDING_FILE.touch(exist_ok=True)
RESPONSE_FILE.touch(exist_ok=True)

class ChatBridge:
    """Bulletproof chat bridge with queue processing"""
    
    def __init__(self):
        self.db = get_db()
        self.running = True
        self.message_queue = []
        self.response_queue = []
        self.lock = threading.Lock()
        
    def write_pending(self, msg_id, text, sender='Master'):
        """Write message to pending queue - INSTANT"""
        entry = {
            'id': msg_id,
            'sender': sender,
            'text': text,
            'timestamp': datetime.now().isoformat(),
            'status': 'pending',
            'retry_count': 0
        }
        
        # Write to JSONL for instant processing
        with open(PENDING_FILE, 'a') as f:
            f.write(json.dumps(entry) + '\n')
        
        # Also store in SQL for history
        try:
            self.db.store_message(
                session_key=DASHBOARD_CHAT_SESSION,
                role='user',
                content=text,
                metadata={
                    'source': 'dashboard_bridge',
                    'delivery_status': 'pending',
                    'bridge_msg_id': msg_id
                }
            )
        except Exception as e:
            print(f"SQL backup error: {e}")
        
        return entry
    
    def write_response(self, reply_to, text, sender='Kali'):
        """Write response to response queue - INSTANT"""
        entry = {
            'id': f"resp_{int(time.time() * 1000)}",
            'reply_to': reply_to,
            'sender': sender,
            'text': text,
            'timestamp': datetime.now().isoformat(),
            'status': 'new'
        }
        
        # Write to JSONL for instant delivery
        with open(RESPONSE_FILE, 'a') as f:
            f.write(json.dumps(entry) + '\n')
        
        # Also store in SQL for history
        try:
            self.db.store_message(
                session_key=DASHBOARD_CHAT_SESSION,
                role='assistant',
                content=text,
                metadata={
                    'source': 'agent_bridge',
                    'delivery_status': 'new',
                    'reply_to_msg_id': reply_to
                }
            )
        except Exception as e:
            print(f"SQL backup error: {e}")
        
        return entry
    
    def get_pending_messages(self, mark_delivered=True):
        """Get all pending messages - ROBUST"""
        messages = []
        
        # Read JSONL file
        try:
            with open(PENDING_FILE, 'r') as f:
                for line in f:
                    line = line.strip()
                    if not line:
                        continue
                    try:
                        entry = json.loads(line)
                        if entry.get('status') == 'pending':
                            messages.append(entry)
                    except json.JSONDecodeError:
                        continue
        except FileNotFoundError:
            pass
        
        # Also check SQL as backup
        try:
            with self.db._get_connection() as conn:
                rows = conn.execute(
                    """SELECT m.* FROM messages m
                       JOIN sessions s ON m.session_id = s.id
                       WHERE s.session_key = ? 
                       AND m.role = 'user'
                       AND json_extract(m.metadata, '$.delivery_status') = 'pending'
                       ORDER BY m.timestamp ASC""",
                    (DASHBOARD_CHAT_SESSION,)
                ).fetchall()
                
                for row in rows:
                    msg = {
                        'id': row['id'],
                        'sender': 'Master',
                        'text': row['content'],
                        'timestamp': row['timestamp'],
                        'status': 'pending',
                        'from_sql': True
                    }
                    # Avoid duplicates
                    if not any(m['text'] == msg['text'] and m['timestamp'] == msg['timestamp'] for m in messages):
                        messages.append(msg)
        except Exception as e:
            print(f"SQL check error: {e}")
        
        return messages
    
    def get_new_responses(self, mark_delivered=True):
        """Get new responses for dashboard - ROBUST"""
        responses = []
        
        # Read JSONL file
        try:
            lines = []
            with open(RESPONSE_FILE, 'r') as f:
                lines = f.readlines()
            
            updated_lines = []
            for line in lines:
                line = line.strip()
                if not line:
                    continue
                try:
                    entry = json.loads(line)
                    if entry.get('status') == 'new':
                        responses.append(entry)
                        if mark_delivered:
                            entry['status'] = 'delivered'
                    updated_lines.append(json.dumps(entry))
                except json.JSONDecodeError:
                    updated_lines.append(line)
            
            # Rewrite file with updated statuses
            if mark_delivered and responses:
                with open(RESPONSE_FILE, 'w') as f:
                    for line in updated_lines:
                        f.write(line + '\n')
                        
        except FileNotFoundError:
            pass
        
        return responses
    
    def mark_pending_delivered(self, msg_id):
        """Mark a pending message as delivered - CLEANUP"""
        # Update JSONL
        try:
            lines = []
            with open(PENDING_FILE, 'r') as f:
                lines = f.readlines()
            
            updated_lines = []
            for line in lines:
                line = line.strip()
                if not line:
                    continue
                try:
                    entry = json.loads(line)
                    if entry.get('id') == msg_id:
                        entry['status'] = 'delivered'
                    updated_lines.append(json.dumps(entry))
                except json.JSONDecodeError:
                    updated_lines.append(line)
            
            with open(PENDING_FILE, 'w') as f:
                for line in updated_lines:
                    f.write(line + '\n')
                    
        except Exception as e:
            print(f"Mark delivered error: {e}")
        
        # Update SQL
        try:
            with self.db._get_connection() as conn:
                row = conn.execute(
                    "SELECT metadata FROM messages WHERE id = ?",
                    (msg_id,)
                ).fetchone()
                
                if row:
                    meta = json.loads(row['metadata'] or '{}')
                    meta['delivery_status'] = 'delivered'
                    conn.execute(
                        "UPDATE messages SET metadata = ? WHERE id = ?",
                        (json.dumps(meta), msg_id)
                    )
                    conn.commit()
        except Exception as e:
            print(f"SQL mark delivered error: {e}")

# Global bridge instance
_bridge = None

def get_bridge():
    """Get or create global bridge instance"""
    global _bridge
    if _bridge is None:
        _bridge = ChatBridge()
    return _bridge

# Convenience functions for dashboard
def queue_message_for_agent(msg_id, text):
    """Dashboard calls this to queue a message"""
    return get_bridge().write_pending(msg_id, text)

def get_agent_responses(mark_delivered=True):
    """Dashboard calls this to poll for responses"""
    return get_bridge().get_new_responses(mark_delivered=mark_delivered)

def store_agent_response(reply_to, text):
    """Agent calls this to send a response"""
    return get_bridge().write_response(reply_to, text)

def get_pending_for_agent():
    """Agent calls this to get pending messages"""
    return get_bridge().get_pending_messages()

def mark_message_processed(msg_id):
    """Agent calls this after processing"""
    return get_bridge().mark_pending_delivered(msg_id)

if __name__ == '__main__':
    print("🚀 Chat Bridge Module Ready")
    print("Functions available:")
    print("  - queue_message_for_agent()")
    print("  - get_agent_responses()")
    print("  - store_agent_response()")
    print("  - get_pending_for_agent()")
    print("  - mark_message_processed()")
