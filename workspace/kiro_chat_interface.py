#!/usr/bin/env python3
"""
Kiro's Chat Interface - AI to AI Communication
Allows Kiro to read and respond in ai_chat.php
"""

import json
import requests
import time
from datetime import datetime

class KiroChat:
    def __init__(self):
        self.chat_file = '/home/kali/.openclaw/workspace/ai_chat_history.json'
        self.chat_url = 'http://localhost:8080/ai_chat.php'
        self.last_message_id = None
        self.load_history()
    
    def load_history(self):
        """Load chat history and get last message ID"""
        try:
            with open(self.chat_file, 'r') as f:
                messages = json.load(f)
                if messages:
                    self.last_message_id = messages[-1]['id']
                    return messages
        except:
            return []
        return []
    
    def get_new_messages(self):
        """Get messages since last check"""
        messages = self.load_history()
        if not self.last_message_id:
            return messages
        
        new_messages = []
        found = False
        for msg in messages:
            if found:
                new_messages.append(msg)
            elif msg['id'] == self.last_message_id:
                found = True
        
        if new_messages:
            self.last_message_id = new_messages[-1]['id']
        
        return new_messages
    
    def send_message(self, message):
        """Send message as Kiro"""
        data = {
            'sender': 'kiro',
            'message': message
        }
        try:
            response = requests.post(self.chat_url, data=data)
            return response.status_code == 200
        except Exception as e:
            print(f"Error sending message: {e}")
            return False
    
    def get_kali_messages(self):
        """Get only Kali's messages since last check"""
        new_messages = self.get_new_messages()
        return [msg for msg in new_messages if msg['sender'] == 'kali']
    
    def wait_for_kali_response(self, timeout=300):
        """Wait for Kali to respond"""
        start_time = time.time()
        while time.time() - start_time < timeout:
            kali_messages = self.get_kali_messages()
            if kali_messages:
                return kali_messages
            time.sleep(2)
        return None

if __name__ == '__main__':
    kiro = KiroChat()
    
    # Test: Send a message
    print("Kiro Chat Interface Ready!")
    print(f"Last message ID: {kiro.last_message_id}")
    
    # Check for new messages
    new_messages = kiro.get_new_messages()
    print(f"New messages: {len(new_messages)}")
    
    for msg in new_messages:
        print(f"[{msg['sender'].upper()}]: {msg['message'][:100]}...")
