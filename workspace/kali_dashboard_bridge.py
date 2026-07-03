#!/usr/bin/env python3
"""
Kali Dashboard Bridge - Bidirectional communication
- Watches dashboard_chat_history.json for new messages
- Forwards user messages to Kali webchat session
- Receives Kali replies and writes them back to dashboard
"""

import json
import time
import threading
from pathlib import Path
import subprocess
from datetime import datetime

# Config
CHAT_FILE = Path("/home/kali/.openclaw/workspace/dashboard_chat_history.json")
OPENCLAW_BIN = "/home/kali/.npm-global/bin/openclaw"
SESSION_KEY = "agent:main:main"  # Main webchat session
POLL_INTERVAL = 2  # seconds

class DashboardBridge:
    def __init__(self):
        self.last_seen_id = None
        self.known_ids = set()
        self.running = True
        
        # Load existing messages to establish baseline
        self._load_baseline()
    
    def _load_baseline(self):
        """Load existing messages so we only process new ones"""
        if CHAT_FILE.exists():
            try:
                history = json.loads(CHAT_FILE.read_text())
                for msg in history:
                    self.known_ids.add(msg.get('id', ''))
                print(f"[Bridge] Baseline: {len(self.known_ids)} messages known")
            except Exception as e:
                print(f"[Bridge] Error loading baseline: {e}")
    
    def forward_to_kali(self, message_text):
        """Send user message to Kali via OpenClaw CLI"""
        try:
            cmd = [
                OPENCLAW_BIN, 
                "sessions", "send", 
                SESSION_KEY,
                message_text
            ]
            proc = subprocess.Popen(
                cmd,
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
                cwd="/home/kali",
                env={**subprocess.os.environ, 'HOME': '/home/kali', 'PATH': '/home/kali/.npm-global/bin:' + subprocess.os.environ.get('PATH', '')}
            )
            print(f"[Bridge] Forwarded to Kali: {message_text[:50]}...")
            return True
        except Exception as e:
            print(f"[Bridge] Forward error: {e}")
            return False
    
    def add_kali_reply(self, message_text):
        """Add a Kali reply to the chat file"""
        try:
            history = []
            if CHAT_FILE.exists():
                try:
                    history = json.loads(CHAT_FILE.read_text())
                except:
                    history = []
            
            new_msg = {
                'id': f"kali-{datetime.now().strftime('%Y%m%d%H%M%S')}-{int(time.time())}",
                'sender': 'Kali',
                'text': message_text,
                'timestamp': datetime.now().isoformat(),
                'source': 'bridge'
            }
            
            history.append(new_msg)
            history = history[-100:]  # Keep last 100
            CHAT_FILE.write_text(json.dumps(history, indent=2))
            self.known_ids.add(new_msg['id'])
            print(f"[Bridge] Added Kali reply: {message_text[:50]}...")
            return True
        except Exception as e:
            print(f"[Bridge] Add reply error: {e}")
            return False
    
    def poll_and_forward(self):
        """Main loop - check for new messages and forward them"""
        while self.running:
            try:
                if CHAT_FILE.exists():
                    history = json.loads(CHAT_FILE.read_text())
                    
                    for msg in history:
                        msg_id = msg.get('id', '')
                        
                        # Check if this is a new message from Master
                        if msg_id and msg_id not in self.known_ids:
                            self.known_ids.add(msg_id)
                            
                            if msg.get('sender') == 'Master':
                                print(f"[Bridge] New Master message detected: {msg.get('text', '')[:50]}...")
                                # Forward to Kali webchat
                                self.forward_to_kali(msg.get('text', ''))
                
                time.sleep(POLL_INTERVAL)
                
            except Exception as e:
                print(f"[Bridge] Poll error: {e}")
                time.sleep(5)  # Wait longer on error
    
    def start(self):
        """Start the bridge"""
        print("="*60)
        print("[Bridge] Kali Dashboard Bridge Starting")
        print(f"[Bridge] Chat file: {CHAT_FILE}")
        print(f"[Bridge] Target session: {SESSION_KEY}")
        print(f"[Bridge] Poll interval: {POLL_INTERVAL}s")
        print("="*60)
        
        # Start polling thread
        poll_thread = threading.Thread(target=self.poll_and_forward, daemon=True)
        poll_thread.start()
        
        # Keep main thread alive
        try:
            while True:
                time.sleep(1)
        except KeyboardInterrupt:
            print("\n[Bridge] Shutting down...")
            self.running = False

if __name__ == '__main__':
    bridge = DashboardBridge()
    bridge.start()
