#!/usr/bin/env python3
"""
╔══════════════════════════════════════════════════════════════════╗
║  DASHBOARD BRIDGE SERVICE - Bidirectional Kali Chat Bridge      ║
║  Master <-> Dashboard <-> Bridge <-> OpenClaw Webchat <-> Kali  ║
╚══════════════════════════════════════════════════════════════════╝

This service creates seamless bidirectional communication:
- Master's dashboard messages → Forwarded to Kali webchat
- Kali's webchat replies → Forwarded to dashboard chat file

Run this as a background service:
  python3 dashboard_bridge_service.py
"""

import json
import time
import subprocess
import threading
from pathlib import Path
from datetime import datetime
from collections import deque

# ═══════════════════════════════════════════════════════════════════
# CONFIGURATION
# ═══════════════════════════════════════════════════════════════════
CHAT_FILE = Path("/home/kali/.openclaw/workspace/dashboard_chat_history.json")
OPENCLAW_BIN = "/home/kali/.npm-global/bin/openclaw"
SESSION_KEY = "agent:main:main"  # Main webchat session
DASHBOARD_POLL_INTERVAL = 1      # Check dashboard for new messages every 1s
WEBCHAT_POLL_INTERVAL = 3        # Check webchat for Kali replies every 3s
MAX_HISTORY = 100                # Keep last 100 messages

# ═══════════════════════════════════════════════════════════════════
# DASHBOARD BRIDGE SERVICE
# ═══════════════════════════════════════════════════════════════════
class DashboardBridgeService:
    def __init__(self):
        self.known_dashboard_ids = set()
        self.known_webchat_messages = set()
        self.running = True
        self.message_queue = deque()
        self.stats = {
            'dashboard_to_webchat': 0,
            'webchat_to_dashboard': 0,
            'errors': 0,
            'start_time': datetime.now()
        }
        
        self._ensure_chat_file()
        self._load_baseline()
    
    def _ensure_chat_file(self):
        """Create chat file if it doesn't exist"""
        if not CHAT_FILE.exists():
            CHAT_FILE.parent.mkdir(parents=True, exist_ok=True)
            CHAT_FILE.write_text(json.dumps([]))
            print(f"[Bridge] Created new chat file: {CHAT_FILE}")
    
    def _load_baseline(self):
        """Load existing messages to avoid re-processing"""
        try:
            if CHAT_FILE.exists():
                history = json.loads(CHAT_FILE.read_text())
                for msg in history:
                    msg_id = msg.get('id', '')
                    if msg_id:
                        self.known_dashboard_ids.add(msg_id)
                    # Also track webchat messages by content hash
                    if msg.get('sender') == 'Kali':
                        content_hash = hash(msg.get('text', '')) % 100000
                        self.known_webchat_messages.add(content_hash)
                print(f"[Bridge] Loaded baseline: {len(history)} messages")
        except Exception as e:
            print(f"[Bridge] Baseline error: {e}")
    
    # ═══════════════════════════════════════════════════════════════
    # WEBCHAT → DASHBOARD (Get Kali's replies)
    # ═══════════════════════════════════════════════════════════════
    def get_webchat_history(self, limit=15):
        """Fetch recent messages from OpenClaw webchat session"""
        try:
            result = subprocess.run(
                [OPENCLAW_BIN, "sessions", "history", SESSION_KEY, "--limit", str(limit)],
                capture_output=True,
                text=True,
                timeout=10,
                cwd="/home/kali",
                env={**subprocess.os.environ, 'HOME': '/home/kali'}
            )
            
            if result.returncode != 0:
                self.stats['errors'] += 1
                return []
            
            lines = result.stdout.strip().split('\n')
            kali_replies = []
            
            for line in lines:
                if not line.strip():
                    continue
                
                # Parse format: [timestamp] model | Kali> message
                if 'Kali>' in line:
                    parts = line.split('|', 1)
                    if len(parts) == 2:
                        meta = parts[0].strip()
                        content = parts[1].strip()
                        
                        # Extract timestamp from meta
                        timestamp = meta.split(']')[0].replace('[', '') if '[' in meta else datetime.now().isoformat()
                        
                        # Get message text
                        if content.startswith('Kali>'):
                            text = content[5:].strip()
                            
                            # Skip system/internal messages
                            if self._should_skip_message(text):
                                continue
                            
                            kali_replies.append({
                                'timestamp': timestamp,
                                'text': text,
                                'hash': hash(text) % 100000
                            })
            
            return kali_replies
            
        except subprocess.TimeoutExpired:
            print("[Bridge] ⚠️ Timeout fetching webchat history")
            self.stats['errors'] += 1
            return []
        except Exception as e:
            print(f"[Bridge] ⚠️ Error fetching history: {e}")
            self.stats['errors'] += 1
            return []
    
    def _should_skip_message(self, text):
        """Filter out system/utility messages"""
        skip_patterns = [
            'HEARTBEAT_OK',
            'NO_REPLY',
            '[subagent]',
            '[tool]',
            '[thinking]',
            'A background task',
            'Findings:',
            'Stats: runtime',
            'Summarize this',
            '```',
            '(no output)',
            '─' * 20,
        ]
        
        # Skip short messages
        if len(text) < 3:
            return True
        
        # Skip system patterns
        for pattern in skip_patterns:
            if pattern in text:
                return True
        
        # Skip command-like messages
        if text.startswith('/') or text.startswith('['):
            return True
        
        return False
    
    def poll_webchat_and_forward(self):
        """Continuously poll webchat for Kali's replies"""
        while self.running:
            try:
                messages = self.get_webchat_history(limit=20)
                
                for msg in messages:
                    msg_hash = msg['hash']
                    
                    # Check if we've seen this message
                    if msg_hash not in self.known_webchat_messages:
                        self.known_webchat_messages.add(msg_hash)
                        
                        # Add to dashboard
                        if self._add_dashboard_message(msg['text'], 'Kali'):
                            self.stats['webchat_to_dashboard'] += 1
                            print(f"📨 [Bridge] Kali → Dashboard: {msg['text'][:60]}...")
                
                time.sleep(WEBCHAT_POLL_INTERVAL)
                
            except Exception as e:
                print(f"[Bridge] ⚠️ Webchat poll error: {e}")
                time.sleep(5)
    
    # ═══════════════════════════════════════════════════════════════
    # DASHBOARD → WEBCHAT (Forward Master messages)
    # ═══════════════════════════════════════════════════════════════
    def get_dashboard_messages(self):
        """Get messages from dashboard chat file"""
        try:
            if CHAT_FILE.exists():
                return json.loads(CHAT_FILE.read_text())
            return []
        except:
            return []
    
    def forward_to_webchat(self, message_text):
        """Forward Master message to Kali via OpenClaw"""
        try:
            subprocess.Popen(
                [OPENCLAW_BIN, "sessions", "send", SESSION_KEY, message_text],
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
                cwd="/home/kali",
                env={
                    **subprocess.os.environ, 
                    'HOME': '/home/kali',
                    'PATH': '/home/kali/.npm-global/bin:' + subprocess.os.environ.get('PATH', '')
                }
            )
            return True
        except Exception as e:
            print(f"[Bridge] ⚠️ Forward error: {e}")
            self.stats['errors'] += 1
            return False
    
    def poll_dashboard_and_forward(self):
        """Continuously poll dashboard for new Master messages"""
        while self.running:
            try:
                messages = self.get_dashboard_messages()
                
                for msg in messages:
                    msg_id = msg.get('id', '')
                    
                    # Check if this is a new message from Master
                    if msg_id and msg_id not in self.known_dashboard_ids:
                        self.known_dashboard_ids.add(msg_id)
                        
                        if msg.get('sender') == 'Master':
                            text = msg.get('text', '')
                            print(f"📨 [Bridge] Dashboard → Webchat: {text[:60]}...")
                            
                            if self.forward_to_webchat(text):
                                self.stats['dashboard_to_webchat'] += 1
                
                time.sleep(DASHBOARD_POLL_INTERVAL)
                
            except Exception as e:
                print(f"[Bridge] ⚠️ Dashboard poll error: {e}")
                time.sleep(2)
    
    def _add_dashboard_message(self, text, sender):
        """Add a message to dashboard chat file"""
        try:
            history = []
            if CHAT_FILE.exists():
                try:
                    history = json.loads(CHAT_FILE.read_text())
                except:
                    history = []
            
            # Generate unique ID
            msg_id = f"{sender.lower()}-{int(time.time())}-{hash(text) % 10000}"
            
            new_msg = {
                'id': msg_id,
                'sender': sender,
                'text': text,
                'timestamp': datetime.now().isoformat(),
                'source': 'bridge-service'
            }
            
            history.append(new_msg)
            history = history[-MAX_HISTORY:]  # Keep last 100
            CHAT_FILE.write_text(json.dumps(history, indent=2))
            
            # Track in known sets
            if sender == 'Kali':
                self.known_webchat_messages.add(hash(text) % 100000)
            else:
                self.known_dashboard_ids.add(msg_id)
            
            return True
            
        except Exception as e:
            print(f"[Bridge] ⚠️ Add message error: {e}")
            self.stats['errors'] += 1
            return False
    
    def print_stats(self):
        """Print statistics every minute"""
        while self.running:
            time.sleep(60)
            uptime = (datetime.now() - self.stats['start_time']).total_seconds()
            print(f"\n📊 [Bridge Stats] Uptime: {int(uptime/60)}m | "
                  f"Dashboard→Webchat: {self.stats['dashboard_to_webchat']} | "
                  f"Webchat→Dashboard: {self.stats['webchat_to_dashboard']} | "
                  f"Errors: {self.stats['errors']}\n")
    
    def start(self):
        """Start the bridge service"""
        print("╔" + "═"*68 + "╗")
        print("║" + " "*20 + "🤖 DASHBOARD BRIDGE SERVICE" + " "*21 + "║")
        print("╠" + "═"*68 + "╣")
        print("║  Bidirectional: Dashboard ↔ Webchat ↔ Kali AI" + " "*25 + "║")
        print("╚" + "═"*68 + "╝")
        print()
        print(f"💾 Chat file: {CHAT_FILE}")
        print(f"🎯 Target session: {SESSION_KEY}")
        print(f"⏱️  Dashboard check: every {DASHBOARD_POLL_INTERVAL}s")
        print(f"⏱️  Webchat check: every {WEBCHAT_POLL_INTERVAL}s")
        print()
        print("🔄 Starting bridge service...")
        print("-" * 70)
        
        # Start threads
        dashboard_thread = threading.Thread(
            target=self.poll_dashboard_and_forward, 
            daemon=True,
            name="DashboardPoller"
        )
        
        webchat_thread = threading.Thread(
            target=self.poll_webchat_and_forward,
            daemon=True,
            name="WebchatPoller"
        )
        
        stats_thread = threading.Thread(
            target=self.print_stats,
            daemon=True,
            name="StatsPrinter"
        )
        
        dashboard_thread.start()
        webchat_thread.start()
        stats_thread.start()
        
        print("✅ Dashboard poller started")
        print("✅ Webchat poller started")
        print("✅ Stats monitor started")
        print("\n👀 Bridge is running! Master can now chat from dashboard.")
        print("   Press Ctrl+C to stop\n")
        
        # Keep main thread alive
        try:
            while True:
                time.sleep(1)
        except KeyboardInterrupt:
            print("\n\n👋 Shutting down bridge service...")
            self.running = False
            time.sleep(1)
            print("✅ Bridge service stopped. Goodbye Master!")

# ═══════════════════════════════════════════════════════════════════
# MAIN
# ═══════════════════════════════════════════════════════════════════
if __name__ == '__main__':
    service = DashboardBridgeService()
    service.start()
