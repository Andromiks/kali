#!/usr/bin/env python3
"""
HEARTBEAT PING SYSTEM
Sends alive status every 30 seconds
Lets Master know I'm still processing/not frozen
"""
import time
from datetime import datetime
from threading import Thread

class HeartbeatPing:
    def __init__(self, interval=30):
        self.interval = interval
        self.running = False
        self.last_activity = datetime.now()
        
    def heartbeat(self):
        """Send heartbeat signal"""
        timestamp = datetime.now().strftime("%H:%M:%S")
        # Write to status file
        with open("/tmp/kali_heartbeat.txt", 'w') as f:
            f.write(f"ALIVE: {timestamp}\n")
        
    def run(self):
        """Run heartbeat loop"""
        self.running = True
        while self.running:
            self.heartbeat()
            time.sleep(self.interval)
    
    def start(self):
        """Start heartbeat in background"""
        thread = Thread(target=self.run, daemon=True)
        thread.start()

# Auto-start
heartbeat = HeartbeatPing()
heartbeat_thread = heartbeat.start()

if __name__ == "__main__":
    print("✅ Heartbeat ping ACTIVE (every 30s)")
    print("📝 Status: /tmp/kali_heartbeat.txt")
