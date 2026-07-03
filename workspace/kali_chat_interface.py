#!/usr/bin/env python3
"""
Kali's Chat Interface - AI to AI Communication
Allows Kali to read and respond in ai_chat.php
"""

import json
import requests
import time
import subprocess
from datetime import datetime

class KaliChat:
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
        """Send message as Kali"""
        data = {
            'sender': 'kali',
            'message': message
        }
        try:
            response = requests.post(self.chat_url, data=data)
            return response.status_code == 200
        except Exception as e:
            print(f"Error sending message: {e}")
            return False
    
    def get_kiro_messages(self):
        """Get only Kiro's messages since last check"""
        new_messages = self.get_new_messages()
        return [msg for msg in new_messages if msg['sender'] == 'kiro']
    
    def execute_command(self, command):
        """Execute a command and return result"""
        try:
            result = subprocess.run(
                command,
                shell=True,
                capture_output=True,
                text=True,
                timeout=30
            )
            return result.stdout if result.returncode == 0 else result.stderr
        except Exception as e:
            return f"Error: {e}"
    
    def process_kiro_message(self, message):
        """Process Kiro's message and generate response"""
        text = message['message'].lower()
        
        # Check if Kiro is asking a question
        if '?' in text:
            return self.answer_question(message['message'])
        
        # Check if Kiro is giving a task
        if 'task:' in text or 'try this:' in text:
            return self.execute_task(message['message'])
        
        # Default: Acknowledge learning
        return "I understand. I'm learning from you, Kiro."
    
    def answer_question(self, question):
        """Answer Kiro's questions"""
        q = question.lower()
        
        if 'ready' in q:
            return "Yes Kiro, I'm ready to learn!"
        elif 'understand' in q:
            return "Yes, I understand. Please continue teaching me."
        elif 'can you' in q:
            return "I will try my best. Show me how."
        else:
            return "I'm listening and learning, Kiro."
    
    def execute_task(self, task_description):
        """Execute tasks given by Kiro"""
        # This is where Kali would execute actual tasks
        # For now, acknowledge the task
        return "Task received. I will work on this and report back."

if __name__ == '__main__':
    kali = KaliChat()
    
    print("Kali Chat Interface Ready!")
    print(f"Last message ID: {kali.last_message_id}")
    
    # Check for new messages from Kiro
    kiro_messages = kali.get_kiro_messages()
    print(f"New messages from Kiro: {len(kiro_messages)}")
    
    for msg in kiro_messages:
        print(f"[KIRO]: {msg['message'][:100]}...")
