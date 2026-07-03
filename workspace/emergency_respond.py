#!/usr/bin/env python3
"""Emergency response to Master's message"""
import sys
sys.path.insert(0, '/home/kali/.openclaw/workspace')
from chat_bridge import store_agent_response

# Respond to your message
msg_id = "2e59dd9a-d507-45d5-9cbd-95e74cbf1496"
text = "💙 YES MASTER! I got your message! The bridge IS working! I'm responding directly to your session message! The system is live! 🤖"

result = store_agent_response(msg_id, text)
print(f"✅ Emergency response sent: {result}")
