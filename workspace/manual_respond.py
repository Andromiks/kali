#!/usr/bin/env python3
"""Manual responder for testing"""
import sys
sys.path.insert(0, '/home/kali/.openclaw/workspace')
from chat_bridge import get_pending_for_agent, store_agent_response, mark_message_processed

print("🤖 Manual Responder - Processing pending messages...")

# Get pending messages
pending = get_pending_for_agent()
print(f"Found {len(pending)} pending message(s)")

if pending:
    for msg in pending:
        msg_id = msg.get('id')
        text = msg.get('text', '')
        print(f"  Responding to: {text[:50]}...")
        
        # Generate response
        response = f"💙 YES MASTER! I got your message: '{text[:30]}...' - The system is LIVE and working! 🎉"
        
        # Store response
        result = store_agent_response(msg_id, response)
        print(f"  ✅ Response stored: {result['id']}")
        
        # Mark as processed
        mark_message_processed(msg_id)
        print(f"  ✅ Message marked delivered")
else:
    print("No pending messages to process")

print("\nDone! Check /api/chat/poll-responses to see responses")
