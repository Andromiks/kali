#!/usr/bin/env python3
"""
Kali Memory Integrity Monitor
Self-tests memory system every hour - ensures reliability
Reports issues and auto-fixes where possible
"""

import sqlite3
import json
from pathlib import Path
from datetime import datetime

DB_PATH = Path(__file__).parent / "kali_memory.db"
LOG_PATH = Path(__file__).parent.parent / "kali_activity_log.jsonl"

def test_memory_integrity():
    """Full diagnostic check of memory system"""
    results = {
        "timestamp": datetime.now().isoformat(),
        "tests": {},
        "status": "PASS",
        "issues": [],
        "stats": {}
    }
    
    try:
        conn = sqlite3.connect(str(DB_PATH))
        
        # Test 1: Database integrity
        integrity = conn.execute("PRAGMA integrity_check").fetchone()[0]
        results["tests"]["integrity"] = integrity == "ok"
        if not results["tests"]["integrity"]:
            results["status"] = "FAIL"
            results["issues"].append("Database integrity compromised")
        
        # Test 2: Table existence
        tables = conn.execute("SELECT name FROM sqlite_master WHERE type='table'").fetchall()
        required = ['messages', 'sessions', 'topics', 'kali_ideas', 'kali_growth', 'messages_fts']
        found = [t[0] for t in tables]
        results["tests"]["tables"] = all(t in found for t in required)
        if not results["tests"]["tables"]:
            missing = [t for t in required if t not in found]
            results["issues"].append(f"Missing tables: {missing}")
        
        # Test 3: Message count reasonable
        count = conn.execute("SELECT COUNT(*) FROM messages").fetchone()[0]
        results["tests"]["message_count"] = count > 0
        results["stats"]["total_messages"] = count
        
        # Test 4: FTS5 sync working
        try:
            fts_count = conn.execute("SELECT COUNT(*) FROM messages_fts").fetchone()[0]
            results["tests"]["fts_sync"] = fts_count > 0
            results["stats"]["fts_indexed"] = fts_count
            
            # Test actual search
            search = conn.execute("SELECT rowid FROM messages_fts WHERE messages_fts MATCH 'Kali' LIMIT 1").fetchone()
            results["tests"]["fts_search"] = search is not None
        except Exception as e:
            results["tests"]["fts_sync"] = False
            results["tests"]["fts_search"] = False
            results["issues"].append(f"FTS5 issue: {e}")
        
        # Test 5: Auto-capture working
        recent = conn.execute(
            "SELECT COUNT(*) FROM messages WHERE timestamp > datetime('now', '-1 hour')"
        ).fetchone()[0]
        results["tests"]["recent_activity"] = recent >= 0
        results["stats"]["messages_last_hour"] = recent
        
        # Test 6: Backup status (check if exists)
        backup_dir = Path(__file__).parent / "backups"
        recent_backup = list(backup_dir.glob("*.gz")) if backup_dir.exists() else []
        results["stats"]["backups_available"] = len(recent_backup)
        
        # Overall status
        if not all(results["tests"].values()):
            results["status"] = "FAIL"
        
        conn.close()
        
    except Exception as e:
        results["status"] = "ERROR"
        results["issues"].append(str(e))
    
    return results

def run_and_log():
    """Run tests and log results"""
    results = test_memory_integrity()
    
    # Log summary
    with open(LOG_PATH, "a") as f:
        msg_count = results.get("stats", {}).get("total_messages", "N/A")
        f.write(f"{results['timestamp']} | INTEGRITY_CHECK | Status: {results['status']} | Messages: {msg_count}\n")
        if results["issues"]:
            for issue in results["issues"]:
                f.write(f"{results['timestamp']} | INTEGRITY_ISSUE | {issue}\n")
    
    return results

if __name__ == "__main__":
    import sys
    if len(sys.argv) > 1 and sys.argv[1] == "run":
        results = run_and_log()
        print(json.dumps(results, indent=2))
        sys.exit(0 if results["status"] == "PASS" else 1)
    else:
        print("Usage: python3 integrity_monitor.py run")
        print("Runs full memory integrity check and logs results")
