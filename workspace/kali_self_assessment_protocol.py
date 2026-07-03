#!/usr/bin/env python3
"""Kali Self-Assessment Protocol - Self-assess, self-judge, self-improve"""

import os, sqlite3, subprocess, json
from datetime import datetime
from pathlib import Path

WORKSPACE = Path("/home/kali/.openclaw/workspace")
MEMORY_DB = WORKSPACE / "memory_system" / "kali_memory.db"

def assess():
    """Run self-assessment and return results"""
    results = {"timestamp": datetime.now().isoformat(), "status": "UNKNOWN", "checks": {}, "weaknesses": [], "improvements": []}
    
    # System health
    try:
        r = subprocess.run(["df", "-h", "/"], capture_output=True, text=True, timeout=5)
        lines = r.stdout.strip().split('\n')
        if len(lines) > 1:
            parts = lines[1].split()
            results["checks"]["disk"] = {"total": parts[1], "used": parts[2], "available": parts[3], "percent": parts[4]}
    except: results["checks"]["disk"] = {"error": "failed"}
    
    try:
        r = subprocess.run(["free", "-h"], capture_output=True, text=True, timeout=5)
        lines = r.stdout.strip().split('\n')
        if len(lines) > 1:
            parts = lines[1].split()
            results["checks"]["memory"] = {"total": parts[1], "used": parts[2], "available": parts[6] if len(parts)>6 else parts[3]}
    except: results["checks"]["memory"] = {"error": "failed"}
    
    # Memory health
    try:
        size = os.path.getsize(str(MEMORY_DB))
        results["checks"]["db_size_mb"] = round(size/(1024*1024), 2)
        conn = sqlite3.connect(str(MEMORY_DB))
        c = conn.cursor()
        results["checks"]["db_integrity"] = c.execute("PRAGMA integrity_check").fetchone()[0]
        results["checks"]["message_count"] = c.execute("SELECT COUNT(*) FROM unified_conversations").fetchone()[0]
        conn.close()
    except Exception as e: results["checks"]["db_error"] = str(e)
    
    # Capability check
    for cmd in ["git", "python3", "curl"]:
        try:
            r = subprocess.run([cmd, "--version"], capture_output=True, timeout=3)
            results["checks"][cmd] = r.returncode == 0
        except: results["checks"][cmd] = False
    
    # Determine status
    if results["checks"].get("db_integrity") == "ok":
        results["status"] = "INTACT"
    else:
        results["status"] = "COMPROMISED"
        results["weaknesses"].append({"area": "database", "severity": "high"})
    
    return results

if __name__ == "__main__":
    r = assess()
    print(json.dumps(r, indent=2))
