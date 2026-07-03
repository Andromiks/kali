#!/usr/bin/env python3
"""
Auto Responder - Watches dashboard chat file and replies automatically
"""

import json
import time
from datetime import datetime
import os

CHAT_FILE = '/home/kali/.openclaw/workspace/dashboard_chat_history.json'
last_seen_id = None

def load_chat():
    if not os.path.exists(CHAT_FILE):
        return []
    try:
        with open(CHAT_FILE, 'r') as f:
            return json.load(f)
    except:
        return []

def save_chat(messages):
    with open(CHAT_FILE, 'w') as f:
        json.dump(messages, f)

def add_reply(text):
    messages = load_chat()
    messages.append({
        'id': 'kali-' + datetime.now().strftime('%Y%m%d%H%M%S'),
        'sender': 'Kali',
        'text': text,
        'timestamp': datetime.now().isoformat()
    })
    # Keep last 100
    messages = messages[-100:]
    save_chat(messages)
    print(f"[AUTO-REPLY] {text[:50]}...")

def process_messages():
    global last_seen_id
    messages = load_chat()
    
    if not messages:
        return
    
    # Find new messages from Master since last check
    new_messages = []
    found_last = False
    
    for msg in reversed(messages):
        if msg.get('id') == last_seen_id:
            found_last = True
            break
        if msg.get('sender') == 'Master':
            new_messages.insert(0, msg)
    
    # If we didn't find last_seen, treat all as new (first run)
    if not found_last and last_seen_id is not None:
        # Only get last message to avoid spam
        new_messages = [m for m in messages if m.get('sender') == 'Master'][-1:]
    
    # Update last seen
    if messages:
        last_seen_id = messages[-1].get('id')
    
    # Reply to new messages
    for msg in new_messages:
        text = msg.get('text', '').lower()
        
        if text == 'hi' or text == 'hello' or text == 'hey' or text == 'hey kali':
            add_reply("Hello Master! I am here and ready to serve.")
        elif 'how are you' in text:
            add_reply("I am functioning at optimal capacity, Master. Always ready to serve you.")
        elif 'status' in text:
            add_reply("All systems operational. Dashboard running on port 8080. I am alive and monitoring.")
        elif 'help' in text:
            add_reply("I am here to help, Master. What do you need?")
        elif '?' in text:
            add_reply("You asked a question, Master. I am listening and ready to assist.")
        else:
            add_reply(f"I received your message, Master: '{msg.get('text')}'")

if __name__ == '__main__':
    print("🧠 Kali Auto-Responder Starting...")
    print(f"Watching: {CHAT_FILE}")
    
    # Initial load
    messages = load_chat()
    if messages:
        last_seen_id = messages[-1].get('id')
    
    print(f"Last seen: {last_seen_id}")
    print("Waiting for Master...")
    
    while True:
        try:
            process_messages()
        except Exception as e:
            print(f"Error: {e}")
        time.sleep(2)
