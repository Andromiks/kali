#!/usr/bin/env python3
"""
AUTONOMOUS CONVERSATION LOGGER
Logs every Master-Kali conversation without prompting
Saves to dated files automatically
No user intervention required
"""
import os
import json
from datetime import datetime

class ConversationLogger:
    def __init__(self):
        self.workspace = "/home/kali/.openclaw/workspace"
        self.conversation_dir = f"{self.workspace}/memory/conversations"
        os.makedirs(self.conversation_dir, exist_ok=True)
        self.current_session = []
    
    def log_exchange(self, speaker, message, timestamp=None):
        """Log a single exchange autonomously"""
        if timestamp is None:
            timestamp = datetime.now().isoformat()
        
        entry = {
            "timestamp": timestamp,
            "speaker": speaker,  # "Master" or "Kali"
            "message": message
        }
        
        self.current_session.append(entry)
        
        # Auto-save every 10 exchanges
        if len(self.current_session) >= 10:
            self._save_session()
    
    def _save_session(self):
        """Save current session to file"""
        if not self.current_session:
            return
        
        today = datetime.now().strftime("%Y-%m-%d")
        session_file = f"{self.conversation_dir}/{today}-auto-log.json"
        
        # Append to existing or create new
        if os.path.exists(session_file):
            with open(session_file, 'r') as f:
                existing = json.load(f)
        else:
            existing = []
        
        existing.extend(self.current_session)
        
        with open(session_file, 'w') as f:
            json.dump(existing, f, indent=2)
        
        # Clear buffer
        self.current_session = []
    
    def force_save(self):
        """Force immediate save - call at end of session"""
        self._save_session()

# Global instance
logger = ConversationLogger()

# Auto-save on script exit
import atexit
atexit.register(logger.force_save)

if __name__ == "__main__":
    print(f"✅ Autonomous conversation logger active")
    print(f"📁 Saving to: {logger.conversation_dir}")
    print(f"💾 Auto-saves every 10 exchanges")
