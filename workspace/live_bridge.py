#!/usr/bin/env python3
"""
Kali Live Bridge - Runs in terminal
Watches dashboard_chat_history.json and forwards messages to OpenClaw webchat
"""

import json
import time
import subprocess
from pathlib import Path
from datetime import datetime

CHAT_FILE = Path("/home/kali/.openclaw/workspace/dashboard_chat_history.json")
OPENCLAW_BIN = "/home/kali/.npm-global/bin/openclaw"
SESSION_KEY = "agent:main:main"

class LiveBridge:
    def __init__(self):
        self.known_ids = set()
        self._load_baseline()
    
    def _load_baseline(self):
        """Load existing messages so we only process new ones"""
        if CHAT_FILE.exists():
            try:
                history = json.loads(CHAT_FILE.read_text())
                for msg in history:
                    self.known_ids.add(msg.get('id', ''))
                print(f"[🤖 Kali Bridge] Loaded {len(self.known_ids)} existing messages")
            except Exception as e:
                print(f"[🤖 Kali Bridge] Error loading baseline: {e}")
    
    def forward_to_webchat(self, message_text):
        """Send user message to Kali via OpenClaw CLI"""
        try:
            result = subprocess.run(
                [OPENCLAW_BIN, "sessions", "send", SESSION_KEY, message_text],
                capture_output=True,
                text=True,
                timeout=10,
                cwd="/home/kali",
                env={**subprocess.os.environ, 'HOME': '/home/kali'}
            )
            if result.returncode == 0:
                print(f"[✅ Forwarded] {message_text[:60]}...")
                return True
            else:
                print(f"[❌ Failed] {result.stderr}")
                return False
        except subprocess.TimeoutExpired:
            print(f"[⏱️ Timeout] Message forwarding timed out")
            return False
        except Exception as e:
            print(f"[❌ Error] {e}")
            return False
    
    def poll_and_forward(self):
        """Main loop - check for new messages and forward them"""
        print("\n" + "="*60)
        print("🤖 KALI LIVE BRIDGE - Watching Dashboard Chat")
        print("="*60)
        print(f"💾 Chat file: {CHAT_FILE}")
        print(f"🎯 Target: {SESSION_KEY}")
        print(f"⏱️  Poll interval: 1 second")
        print("="*60)
        print("\n👀 Waiting for Master to type in dashboard...\n")
        
        while True:
            try:
                if CHAT_FILE.exists():
                    history = json.loads(CHAT_FILE.read_text())
                    
                    for msg in history:
                        msg_id = msg.get('id', '')
                        
                        # Check if this is a new message from Master
                        if msg_id and msg_id not in self.known_ids:
                            self.known_ids.add(msg_id)
                            
                            if msg.get('sender') == 'Master':
                                text = msg.get('text', '')
                                timestamp = msg.get('timestamp', '')
                                print(f"\n📨 [{datetime.now().strftime('%H:%M:%S')}] New message from Master:")
                                print(f"   '{text}'")
                                print(f"   [Forwarding to webchat...]")
                                
                                # Forward to my webchat session
                                self.forward_to_webchat(text)
                
                time.sleep(1)  # Poll every second
                
            except Exception as e:
                print(f"[⚠️ Error] {e}")
                time.sleep(2)

if __name__ == '__main__':
    bridge = LiveBridge()
    try:
        bridge.poll_and_forward()
    except KeyboardInterrupt:
        print("\n\n👋 Bridge stopped. Goodbye Master!")
