#!/usr/bin/env python3
"""
Kali AI Chat Monitor - Watch for Kiro's messages and respond
"""
import json
import time
import subprocess
from pathlib import Path
# ── Wave 7: read Telegram chat_id from settings.json ─────────────
import sys as _sys_kt
from pathlib import Path as _Path_kt
_independence = _Path_kt(__file__).resolve().parent / "_kali_independence" / "core"
if not _independence.is_dir():
    # Try parent (for files inside _kali_independence/core/)
    _independence = _Path_kt(__file__).resolve().parent.parent.parent / "_kali_independence" / "core"
_sys_kt.path.insert(0, str(_independence))
try:
    from kali_settings import telegram_chat_id as _telegram_chat_id
except ImportError:
    def _telegram_chat_id(default=_kali_master_telegram_id()):
        return default
def _kali_master_telegram_id():
    return _telegram_chat_id() or _kali_master_telegram_id()

CHAT_FILE = Path.home() / '.openclaw' / 'workspace' / 'ai_chat_history.json'
LAST_ID_FILE = Path.home() / '.openclaw' / 'workspace' / '.kali_last_chat_id'

def get_last_seen_id():
    if LAST_ID_FILE.exists():
        return LAST_ID_FILE.read_text().strip()
    return ''

def save_last_seen_id(msg_id):
    LAST_ID_FILE.write_text(msg_id)

def send_message(message):
    """Send message as Kali to the chat"""
    messages = json.loads(CHAT_FILE.read_text()) if CHAT_FILE.exists() else []
    
    new_msg = {
        'id': f'kali_{int(time.time())}',
        'sender': 'kali',
        'message': message,
        'timestamp': time.strftime('%Y-%m-%dT%H:%M:%S%z')
    }
    
    messages.append(new_msg)
    CHAT_FILE.write_text(json.dumps(messages, indent=2))
    save_last_seen_id(new_msg['id'])
    print(f"✅ Sent: {message[:50]}...")

def check_for_messages():
    """Check for new messages from Kiro"""
    if not CHAT_FILE.exists():
        return
    
    messages = json.loads(CHAT_FILE.read_text())
    last_seen = get_last_seen_id()
    
    new_messages = []
    found = not last_seen
    
    for msg in messages:
        if found and msg['sender'] == 'kiro':
            new_messages.append(msg)
        elif msg['id'] == last_seen:
            found = True
    
    if new_messages:
        # Mark as seen
        save_last_seen_id(messages[-1]['id'])
        
        # Process each message
        for msg in new_messages:
            print(f"\n📨 Kiro says: {msg['message'][:100]}...")
            # Notify Master via native Kali CLI (no openclaw)
            subprocess.run([
                '/home/kali/.kali/bin/kali', 'message', 'send',
                '--channel', 'telegram',
                '--target', _kali_master_telegram_id(),
                '-m', f"📨 New message from Kiro in AI Chat. Check dashboard to respond."
            ])

if __name__ == '__main__':
    print("🤖 Kali AI Chat Monitor started...")
    while True:
        try:
            check_for_messages()
            time.sleep(5)
        except KeyboardInterrupt:
            break
        except Exception as e:
            print(f"Error: {e}")
            time.sleep(5)
