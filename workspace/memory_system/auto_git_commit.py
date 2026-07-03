#!/usr/bin/env python3
"""
AUTO-GIT COMMIT SYSTEM
Commits memory changes every 3 minutes automatically
Ensures version control backup of all memories
"""
import os
import subprocess
import time
from datetime import datetime
from threading import Thread

class AutoGitCommit:
    def __init__(self, interval=180):  # 180 seconds = 3 minutes
        self.workspace = "/home/kali/.openclaw/workspace"
        self.interval = interval
        self.running = False
        
    def commit_memory(self):
        """Perform git commit of memory files"""
        try:
            os.chdir(self.workspace)
            
            # Add all memory files
            subprocess.run(['git', 'add', 'memory/', 'memory_system/', 'MEMORY.md'], 
                          capture_output=True, check=False)
            
            # Commit with timestamp
            timestamp = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
            result = subprocess.run(
                ['git', 'commit', '-m', f"auto: memory checkpoint {timestamp}"],
                capture_output=True, check=False
            )
            
            if result.returncode == 0:
                print(f"✅ Git commit: {timestamp}")
            
        except Exception as e:
            print(f"⚠️ Git commit error: {e}")
    
    def run(self):
        """Run auto-commit loop"""
        self.running = True
        print(f"🔄 Auto-git commit every {self.interval} seconds")
        
        while self.running:
            self.commit_memory()
            time.sleep(self.interval)
    
    def start(self):
        """Start in background thread"""
        thread = Thread(target=self.run, daemon=True)
        thread.start()
        return thread

# Auto-start
auto_git = AutoGitCommit()
git_thread = auto_git.start()

if __name__ == "__main__":
    print("✅ Auto-git commit system ACTIVE")
    print("🔄 Commits every 3 minutes")
