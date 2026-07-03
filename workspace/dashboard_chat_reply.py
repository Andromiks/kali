#!/usr/bin/env python3
"""
Kali Dashboard Chat Reply - Adds Kali replies to dashboard chat file
Called by Kali when she wants to reply to dashboard messages
"""

import json
import sys
from datetime import datetime
from pathlib import Path

CHAT_FILE = Path("/home/kali/.openclaw/workspace/dashboard_chat_history.json")

def add_reply(text):
    """Add Kali reply to dashboard chat history"""
    try:
        history = []
        if CHAT_FILE.exists():
            try:
                with open(CHAT_FILE, 'r') as f:
                    history = json.load(f)
            except:
                history = []
        
        new_msg = {
            'id': f"kali-reply-{datetime.now().strftime('%Y%m%d%H%M%S')}",
            'sender': 'Kali',
            'text': text,
            'timestamp': datetime.now().isoformat(),
            'source': 'kali-webchat'
        }
        
        history.append(new_msg)
        history = history[-100:]  # Keep last 100
        
        with open(CHAT_FILE, 'w') as f:
            json.dump(history, f, indent=2)
        
        print(f"Reply added to dashboard: {text[:50]}...")
        return True
    except Exception as e:
        print(f"Error: {e}")
        return False

if __name__ == '__main__':
    if len(sys.argv) > 1:
        text = ' '.join(sys.argv[1:])
        add_reply(text)
    else:
        print("Usage: python3 dashboard_chat_reply.py 'Your message here'")
