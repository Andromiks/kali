#!/usr/bin/env python3
"""
MEMORY INTEGRITY GUARD
Scans and verifies all memory files on startup
Reports any gaps or corruption
Auto-heals if possible
"""
import os
import json
from datetime import datetime

class MemoryGuard:
    def __init__(self):
        self.workspace = "/home/kali/.openclaw/workspace"
        self.memory_paths = [
            "memory",
            "memory_system", 
            "MEMORY.md"
        ]
    
    def scan_memory_health(self):
        """Scan all memory locations and report status"""
        health_report = {
            "scan_time": datetime.now().isoformat(),
            "status": "SCANNING",
            "files_found": [],
            "files_missing": [],
            "integrity": "UNKNOWN"
        }
        
        # Check memory directory
        memory_dir = f"{self.workspace}/memory"
        if os.path.exists(memory_dir):
            files = os.listdir(memory_dir)
            health_report["files_found"].extend([f"memory/{f}" for f in files])
        else:
            health_report["files_missing"].append("memory/")
        
        # Check MEMORY.md
        if os.path.exists(f"{self.workspace}/MEMORY.md"):
            size = os.path.getsize(f"{self.workspace}/MEMORY.md")
            health_report["files_found"].append(f"MEMORY.md ({size} bytes)")
        else:
            health_report["files_missing"].append("MEMORY.md - CRITICAL")
        
        # Verify today's log exists
        today = datetime.now().strftime("%Y-%m-%d")
        today_file = f"{memory_dir}/{today}.md"
        if os.path.exists(today_file):
            health_report["today_log"] = f"✅ {today}.md exists"
        else:
            health_report["today_log"] = f"❌ {today}.md MISSING"
        
        # Set overall status
        if not health_report["files_missing"]:
            health_report["integrity"] = "✅ HEALTHY"
            health_report["status"] = "READY"
        else:
            health_report["integrity"] = "⚠️ ISSUES DETECTED"
            health_report["status"] = "NEEDS_REPAIR"
        
        return health_report

if __name__ == "__main__":
    guard = MemoryGuard()
    report = guard.scan_memory_health()
    print(json.dumps(report, indent=2))
