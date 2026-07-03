#!/usr/bin/env python3
"""
KALI REPLY FORWARDER - Bidirectional Bridge
Watches Kali's webchat replies and forwards them to dashboard

FLOW:
Dashboard Message → Bridge → OpenClaw Webchat → Kali Reply → Forwarder → Dashboard API
"""

import json
import time
import subprocess
from pathlib import Path
from datetime import datetime
import threading

# Config
CHAT_FILE = Path("/home/kali/.openclaw/workspace/dashboard_chat_history.json")
OPENCLAW_BIN = "/home/kali/.npm-global/bin/openclaw"
SESSION_KEY = "agent:main:main"  # Main webchat session
DASHBOARD_API = "http://localhost:8080/dashboard_api.php"
POLL_INTERVAL = 3  # seconds - check for new messages

class KaliReplyForwarder:
    def __init__(self):
        self.last_processed_time = datetime.now().isoformat()
        self.known_ids = set()
        self.running = True
        self._init_chat_file()
    
    def _init_chat_file(self):
        """Ensure chat file exists"""
        if not CHAT_FILE.exists():
            CHAT_FILE.write_text(json.dumps([]))
    
    def _load_known_ids(self):
        """Load existing message IDs to avoid duplicates"""
        try:
            if CHAT_FILE.exists():
                history = json.loads(CHAT_FILE.read_text())
                for msg in history:
                    msg_id = msg.get('id', '')
                    if msg_id:
                        self.known_ids.add(msg_id)
        except Exception as e:
            print(f"[Forwarder] Error loading known IDs: {e}")
    
    def get_session_history(self, limit=10):
        """Fetch Kali's messages from the webchat session"""
        try:
            result = subprocess.run(
                [OPENCLAW_BIN, "sessions", "history", SESSION_KEY, "--limit", str(limit)],
                capture_output=True,
                text=True,
                timeout=10,
                cwd="/home/kali",
                env={**subprocess.os.environ, 'HOME': '/home/kali'}
             
  )
            
            if result.returncode == 0:
                lines = result.stdout.strip().split('\n')
                kali_messages = []
                
                for line in lines:
                    if line.strip() and 'Kali>' in line:
                        # Parse the message
                        # Format: [timestamp] model | Kali> message text
                        parts = line.split('|', 1)
                        if len(parts) == 2:
                            meta = parts[0].strip()
                            content = parts[1].strip()
                            
                            # Extract message text (after Kali>)
                            if content.startswith('Kali>'):
                                text = content[5:].strip()
                                kali_messages.append({
                                    'timestamp': meta,
                                    'text': text,
                                    'raw_line': line
                                })
                
                return kali_messages
            else:
                print(f"[Forwarder] Error fetching history: {result.stderr}")
                return []
        except Exception as e:
            print(f"[Forwarder] Exception: {e}")
            return []
    
    def get_dashboard_api_history(self):
        """Get current history from dashboard API"""
        try:
            import requests
            response = requests.get(f"{DASHBOARD_API}?action=history", timeout=5)
            if response.status_code == 200:
                return response.json().get('messages', [])
        except Exception as e:
            print(f"[Forwarder] API fetch error: {e}")
            return []
        return []
    
    def add_reply_to_dashboard(self, message_text):
        """Add Kali's reply to the dashboard chat file"""
        try:
            # Load existing
            history = []
            if CHAT_FILE.exists():
                try:
                    history = json.loads(CHAT_FILE.read_text())
                except:
                    history = []
            
            # Generate unique ID based on content + time
            msg_id = f"kali-{int(time.time())}-{hash(message_text) % 10000}"
            
            # Check for duplicates
            if msg_id in self.known_ids:
                return False
            
            new_msg = {
                'id': msg_id,
                'sender': 'Kali',
                'text': message_text,
                'timestamp': datetime.now().isoformat(),
                'source': 'kali-reply-forwarder'
            }
            
            history.append(new_msg)
            history = history[-100:]  # Keep last 100
            CHAT_FILE.write_text(json.dumps(history, indent=2))
            self.known_ids.add(msg_id)
            
            print(f"✅ [Forwarder] Added Kali reply to dashboard")
            print(f"   Text: {message_text[:80]}...")
            return True
            
        except Exception as e:
            print(f"❌ [Forwarder] Error adding reply: {e}")
            return False
    
    def run(self):
        """Main loop"""
        print("="*70)
        print("🤖 KALI REPLY FORWARDER")
        print("   Forwards Kali's webchat replies to dashboard")
        print("="*70)
        print(f"💾 Chat file: {CHAT_FILE}")
        print(f"🎯 Session: {SESSION_KEY}")
        print(f"⏱️  Poll interval: {POLL_INTERVAL}s")
        print("="*70)
        print("🔄 Starting monitoring...\n")
        
        messages_buffer = []
        
        while self.running:
            try:
                # Get current session history
                messages = self.get_session_history(limit=20)
                
                for msg in messages:
                    # Create unique ID from content
                    msg_id = f"kali-{hash(msg['text']) % 100000}"
                    
                    if msg_id not in self.known_ids:
                        self.known_ids.add(msg_id)
                        
                        # Skip system messages
                        text = msg['text']
                        if any(skip in text for skip in ['HEARTBEAT_OK', '[subagent]', '[tool]', '[thinking]']):
                            continue
                        
                        # Skip if it's just a command or internal
                        if text.startswith('/') or len(text) < 5:
                            continue
                        
                        print(f"📨 [Forwarder] Detected Kali reply")
                        self.add_reply_to_dashboard(text)
                
                time.sleep(POLL_INTERVAL)
                
            except KeyboardInterrupt:
                print("\n\n👋 Forwarder stopped by user")
                break
            except Exception as e:
                print(f"⚠️ [Forwarder] Error: {e}")
                time.sleep(5)

if __name__ == '__main__':
    forwarder = KaliReplyForwarder()
    forwarder._load_known_ids()
    forwarder.run()
