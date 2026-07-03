#!/usr/bin/env python3
"""
OpenClaw Agent Chat Monitor
This script runs continuously to:
1. Check for messages from the dashboard
2. Forward them to the OpenClaw agent (via sessions_send or similar)
3. Write responses back for the dashboard to display

Run this in the background to enable dashboard chat connectivity.
"""

import json
import os
import time
import subprocess
from datetime import datetime

# File paths
PENDING_MESSAGES_FILE = '/home/kali/.openclaw/workspace/pending_agent_messages.json'
AGENT_RESPONSES_FILE = '/home/kali/.openclaw/workspace/agent_responses.json'
PROCESSED_MESSAGES_FILE = '/home/kali/.openclaw/workspace/processed_messages.json'

def load_json(file_path):
    try:
        with open(file_path, 'r') as f:
            return json.load(f)
    except:
        return []

def save_json(file_path, data):
    with open(file_path, 'w') as f:
        json.dump(data, f, indent=2)

def check_and_process_messages():
    """Check for pending messages and process them"""
    pending = load_json(PENDING_MESSAGES_FILE)
    processed = load_json(PROCESSED_MESSAGES_FILE)
    responses = load_json(AGENT_RESPONSES_FILE)
    
    # Get list of already processed message IDs
    processed_ids = {p['id'] for p in processed}
    
    new_messages = [m for m in pending if m['id'] not in processed_ids and m.get('status') == 'pending']
    
    for msg in new_messages:
        print(f"📨 New message from Master: {msg['text'][:80]}...")
        
        # Mark as processing
        msg['status'] = 'processing'
        processed.append(msg)
        save_json(PROCESSED_MESSAGES_FILE, processed)
        
        # Write to a trigger file that OpenClaw can detect
        trigger_file = '/home/kali/.openclaw/workspace/dashboard_message_trigger.json'
        trigger_data = {
            'message_id': msg['id'],
            'sender': msg['sender'],
            'text': msg['text'],
            'timestamp': msg['timestamp'],
            'status': 'waiting_for_agent'
        }
        save_json(trigger_file, trigger_data)
        
        print(f"   → Trigger file created: {trigger_file}")
        print(f"   → Waiting for OpenClaw agent to respond...")
    
    # Clear processed messages from pending file
    remaining = [m for m in pending if m['id'] not in processed_ids]
    save_json(PENDING_MESSAGES_FILE, remaining)

def main():
    print("🤖 OpenClaw Agent Chat Monitor Started")
    print(f"   Watching: {PENDING_MESSAGES_FILE}")
    print(f"   Responses: {AGENT_RESPONSES_FILE}")
    print("   Press Ctrl+C to stop\n")
    
    # Initialize files
    for f in [PENDING_MESSAGES_FILE, AGENT_RESPONSES_FILE, PROCESSED_MESSAGES_FILE]:
        if not os.path.exists(f):
            save_json(f, [])
    
    try:
        while True:
            check_and_process_messages()
            time.sleep(1)  # Check every second
    except KeyboardInterrupt:
        print("\n👋 Chat monitor stopped")

if __name__ == '__main__':
    main()
