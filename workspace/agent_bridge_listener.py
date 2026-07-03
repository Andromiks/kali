#!/usr/bin/env python3
"""
Agent Bridge Listener - Monitors dashboard messages and forwards to OpenClaw
Run this as a background service to enable dashboard chat
"""

import json
import os
import time
import subprocess
from datetime import datetime

PENDING_FILE = '/home/kali/.openclaw/workspace/pending_agent_messages.json'
RESPONSE_FILE = '/home/kali/.openclaw/workspace/agent_responses.json'
PROCESSED_FILE = '/home/kali/.openclaw/workspace/processed_messages.json'

def load_json(f):
    try:
        with open(f, 'r') as fp:
            return json.load(fp)
    except:
        return []

def save_json(f, data):
    with open(f, 'w') as fp:
        json.dump(data, fp, indent=2)

def main():
    print("🌉 Bridge Listener Started - Waiting for dashboard messages...")
    processed_ids = set()
    
    # Load already processed
    processed = load_json(PROCESSED_FILE)
    processed_ids = {p['id'] for p in processed}
    
    while True:
        try:
            pending = load_json(PENDING_FILE)
            
            for msg in pending:
                if msg['id'] not in processed_ids and msg.get('status') == 'pending':
                    print(f"📨 New message: {msg['text'][:60]}...")
                    
                    # Mark as processing
                    msg['status'] = 'processing'
                    processed_ids.add(msg['id'])
                    processed.append(msg)
                    save_json(PROCESSED_FILE, processed)
                    
                    # Write trigger file
                    trigger = {
                        'id': msg['id'],
                        'text': msg['text'],
                        'timestamp': msg['timestamp'],
                        'status': 'awaiting_agent'
                    }
                    with open('/home/kali/.openclaw/workspace/.dashboard_trigger', 'w') as f:
                        json.dump(trigger, f)
                    
                    print(f"   → Trigger written, waiting for agent response...")
            
            # Clean up pending file
            remaining = [m for m in pending if m['id'] not in processed_ids]
            if len(remaining) != len(pending):
                save_json(PENDING_FILE, remaining)
            
        except Exception as e:
            print(f"Error: {e}")
        
        time.sleep(1)

if __name__ == '__main__':
    main()
