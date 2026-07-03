#!/usr/bin/env python3
"""
REAL-TIME MEMORY STREAM
Writes EVERY exchange instantly to disk
NO batching, NO delays - immediate persistence
Prevents chat loss during connection drops
"""
import json
import os
from datetime import datetime
from threading import Lock

class RealTimeMemoryStream:
    def __init__(self):
        self.workspace = "/home/kali/.openclaw/workspace"
        self.stream_file = f"{self.workspace}/memory/realtime_stream.jsonl"
        self.lock = Lock()
        
        # Ensure file exists
        if not os.path.exists(self.stream_file):
            open(self.stream_file, 'a').close()
    
    def write_immediate(self, speaker, message):
        """Write single exchange to disk IMMEDIATELY"""
        entry = {
            "timestamp": datetime.now().isoformat(),
            "speaker": speaker,
            "message": message,
            "session_id": "current"
        }
        
        with self.lock:
            with open(self.stream_file, 'a') as f:
                f.write(json.dumps(entry) + '\n')
                f.flush()  # Force write to disk immediately
                os.fsync(f.fileno())  # Ensure OS writes to physical storage
    
    def master_said(self, message):
        """Log Master message immediately"""
        self.write_immediate("Master", message)
    
    def kali_said(self, message):
        """Log Kali response immediately"""
        self.write_immediate("Kali", message)

# Global instance - ready to use
stream = RealTimeMemoryStream()

if __name__ == "__main__":
    print("✅ Real-time memory stream ACTIVE")
    print(f"📁 Writing to: {stream.stream_file}")
    print("⚡ Every message saved INSTANTLY")
