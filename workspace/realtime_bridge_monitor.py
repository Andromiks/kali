#!/usr/bin/env python3
"""
Real-time Bridge Monitor - Forwards dashboard messages to OpenClaw agent
Polls pending_messages.jsonl and sends to this session
"""

import json
import time
import os
import sys
from pathlib import Path
import subprocess

PENDING_FILE = Path('/home/kali/.openclaw/workspace/pending_messages.jsonl')
PROCESSED_FILE = Path('/home/kali/.openclaw/workspace/processed_messages.txt')

def get_processed_ids():
    """Get list of already processed message IDs"""
    if PROCESSED_FILE.exists():
        with open(PROCESSED_FILE, 'r') as f:
            return set(line.strip() for line in f if line.strip())
    return set()

def mark_processed(msg_id):
    """Mark message as processed"""
    with open(PROCESSED_FILE, 'a') as f:
        f.write(msg_id + '\n')

def forward_to_openclaw(message_text, msg_id):
    """Forward message to OpenClaw using sessions_send"""
    try:
        # Format: [DASHBOARD] Message content
        formatted_msg = f"[DASHBOARD:{msg_id}] {message_text}"
        
        result = subprocess.run(
            ['/home/kali/.kali/bin/kali', 'sessions', 'send', 'main', formatted_msg],
            capture_output=True,
            text=True,
            timeout=10
        )
        
        if result.returncode == 0:
            print(f"✅ Forwarded to OpenClaw: {message_text[:40]}...")
            return True
        else:
            print(f"⚠️ Failed: {result.stderr}")
            return False
    except Exception as e:
        print(f"❌ Error: {e}")
        return False

def poll_and_forward():
    """Main polling loop"""
    processed = get_processed_ids()
    
    print("🚀 Real-time Bridge Monitor Started")
    print("Watching for new dashboard messages...")
    
    while True:
        try:
            if PENDING_FILE.exists():
                with open(PENDING_FILE, 'r') as f:
                    for line in f:
                        line = line.strip()
                        if not line:
                            continue
                        try:
                            entry = json.loads(line)
                            msg_id = entry.get('id', '')
                            
                            # Skip if already processed
                            if msg_id in processed:
                                continue
                            
                            # Process messages from Master (check all non-processed)
                            if entry.get('sender') == 'Master' and msg_id not in processed:
                                text = entry.get('text', '')
                                print(f"📨 New message: {text[:50]}...")
                                
                                # Forward to OpenClaw
                                if forward_to_openclaw(text, msg_id):
                                    processed.add(msg_id)
                                    mark_processed(msg_id)
                                    
                        except json.JSONDecodeError:
                            continue
                        except Exception as e:
                            print(f"Error processing entry: {e}")
                            continue
            
        except Exception as e:
            print(f"Poll error: {e}")
        
        time.sleep(2)  # Check every 2 seconds

if __name__ == '__main__':
    try:
        poll_and_forward()
    except KeyboardInterrupt:
        print("\n👋 Stopping bridge monitor...")
