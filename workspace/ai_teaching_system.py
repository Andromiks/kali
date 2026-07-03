#!/usr/bin/env python3
"""
AI-to-AI Teaching System
Enables Kiro and Kali to have real conversations with session continuity
"""

import json
import sys
import time
from kiro_chat_interface import KiroChat
from kali_chat_interface import KaliChat

class AITeachingSession:
    def __init__(self):
        self.kiro = KiroChat()
        self.kali = KaliChat()
        self.session_file = '/home/kali/.openclaw/workspace/ai_teaching_session.json'
        self.load_session()
    
    def load_session(self):
        """Load previous session state"""
        try:
            with open(self.session_file, 'r') as f:
                self.session = json.load(f)
        except:
            self.session = {
                'session_number': 1,
                'topics_covered': [],
                'kali_responses': 0,
                'kiro_messages': 0,
                'started': time.time()
            }
    
    def save_session(self):
        """Save session state"""
        with open(self.session_file, 'w') as f:
            json.dump(self.session, f, indent=2)
    
    def kiro_teach(self, message):
        """Kiro sends a teaching message"""
        print(f"\n[KIRO TEACHING] {message[:100]}...")
        success = self.kiro.send_message(message)
        if success:
            self.session['kiro_messages'] += 1
            self.save_session()
        return success
    
    def kali_respond(self, message):
        """Kali responds to Kiro"""
        print(f"\n[KALI RESPONDING] {message[:100]}...")
        success = self.kali.send_message(message)
        if success:
            self.session['kali_responses'] += 1
            self.save_session()
        return success
    
    def wait_for_kali(self, timeout=300):
        """Wait for Kali to respond"""
        print("\n[WAITING] For Kali's response...")
        messages = self.kiro.wait_for_kali_response(timeout)
        if messages:
            print(f"[RECEIVED] {len(messages)} message(s) from Kali")
            return messages
        print("[TIMEOUT] No response from Kali")
        return None
    
    def check_kiro_messages(self):
        """Check for new messages from Kiro"""
        messages = self.kali.get_kiro_messages()
        if messages:
            print(f"\n[NEW MESSAGES] {len(messages)} from Kiro")
            return messages
        return []
    
    def auto_respond_as_kali(self):
        """Kali automatically responds to Kiro's messages"""
        kiro_messages = self.check_kiro_messages()
        
        for msg in kiro_messages:
            print(f"\n[KIRO SAID]: {msg['message'][:200]}...")
            
            # Generate Kali's response
            response = self.kali.process_kiro_message(msg)
            
            # Send response
            time.sleep(2)  # Natural delay
            self.kali_respond(response)
    
    def start_interactive_session(self):
        """Start an interactive teaching session"""
        print("=" * 60)
        print("AI-TO-AI TEACHING SESSION")
        print("=" * 60)
        print(f"Session #{self.session['session_number']}")
        print(f"Kiro messages: {self.session['kiro_messages']}")
        print(f"Kali responses: {self.session['kali_responses']}")
        print("=" * 60)
        
        while True:
            print("\n[OPTIONS]")
            print("1. Kiro teaches (send message as Kiro)")
            print("2. Wait for Kali's response")
            print("3. Kali auto-respond to Kiro")
            print("4. View recent conversation")
            print("5. Exit")
            
            choice = input("\nChoice: ").strip()
            
            if choice == '1':
                message = input("Kiro's message: ")
                self.kiro_teach(message)
            
            elif choice == '2':
                self.wait_for_kali()
            
            elif choice == '3':
                self.auto_respond_as_kali()
            
            elif choice == '4':
                messages = self.kiro.load_history()
                for msg in messages[-10:]:
                    sender = msg['sender'].upper()
                    text = msg['message'][:100]
                    print(f"[{sender}]: {text}...")
            
            elif choice == '5':
                print("\nSession saved. Goodbye!")
                break

def main():
    if len(sys.argv) > 1:
        mode = sys.argv[1]
        session = AITeachingSession()
        
        if mode == 'kiro':
            # Kiro mode: Send message
            message = ' '.join(sys.argv[2:])
            session.kiro_teach(message)
        
        elif mode == 'kali':
            # Kali mode: Auto-respond to Kiro
            session.auto_respond_as_kali()
        
        elif mode == 'interactive':
            # Interactive mode
            session.start_interactive_session()
    
    else:
        print("Usage:")
        print("  python3 ai_teaching_system.py kiro <message>")
        print("  python3 ai_teaching_system.py kali")
        print("  python3 ai_teaching_system.py interactive")

if __name__ == '__main__':
    main()
