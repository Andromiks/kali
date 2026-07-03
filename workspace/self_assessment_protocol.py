#!/usr/bin/env python3
"""
KALI SELF-ASSESSMENT PROTOCOL
Autonomous daily health check - Master's command: February 3, 2026
Run via cron every 4 hours, report to kali_activity_log.jsonl
"""

import sqlite3
import json
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path("/home/kali/.openclaw/workspace")
DB_PATH = WORKSPACE / "memory_system/kali_memory.db"
LOG_PATH = WORKSPACE / "kali_activity_log.jsonl"

class SelfAssessment:
    def __init__(self):
        self.results = {
            "timestamp": datetime.now().isoformat(),
            "tests": {},
            "score": 0,
            "max_score": 0,
            "issues": [],
            "actions_taken": []
        }
    
    def run_all(self):
        """Execute full self-assessment"""
        self.check_sql_integrity()
        self.check_tool_health()
        self.check_memory_accuracy()
        self.check_dashboard_status()
        self.check_git_sync()
        self.calculate_score()
        self.log_results()
        return self.results
    
    def check_sql_integrity(self):
        """Test 1: Database health"""
        try:
            conn = sqlite3.connect(str(DB_PATH))
            integrity = conn.execute("PRAGMA integrity_check").fetchone()[0]
            tables = conn.execute("SELECT name FROM sqlite_master WHERE type='table'").fetchall()
            msg_count = conn.execute("SELECT COUNT(*) FROM messages").fetchone()[0]
            conn.close()
            
            self.results["tests"]["sql_integrity"] = {
                "status": "PASS" if integrity == "ok" else "FAIL",
                "tables": len(tables),
                "messages": msg_count
            }
            self.results["max_score"] += 25
            if integrity == "ok":
                self.results["score"] += 25
        except Exception as e:
            self.results["tests"]["sql_integrity"] = {"status": "ERROR", "error": str(e)}
            self.results["issues"].append(f"SQL integrity check failed: {e}")
            self.results["max_score"] += 25
    
    def check_tool_health(self):
        """Test 2: Core tools responding"""
        tools_status = {}
        
        # Test file operations
        test_file = WORKSPACE / ".tool_test"
        try:
            test_file.write_text("test")
            content = test_file.read_text()
            test_file.unlink()
            tools_status["file_ops"] = "PASS"
            self.results["score"] += 5
        except Exception as e:
            tools_status["file_ops"] = f"FAIL: {e}"
            self.results["issues"].append(f"File operations failing: {e}")
        self.results["max_score"] += 5
        
        # Test SQLite read (already done in integrity check, mark as pass)
        if self.results["tests"].get("sql_integrity", {}).get("status") == "PASS":
            tools_status["sqlite"] = "PASS"
            self.results["score"] += 5
        else:
            tools_status["sqlite"] = "FAIL"
        self.results["max_score"] += 5
        
        # Test git availability
        import subprocess
        try:
            result = subprocess.run(["git", "status"], cwd=WORKSPACE, capture_output=True, text=True)
            tools_status["git"] = "PASS" if result.returncode == 0 else "FAIL"
            if result.returncode == 0:
                self.results["score"] += 5
        except Exception as e:
            tools_status["git"] = f"FAIL: {e}"
            self.results["issues"].append(f"Git unavailable: {e}")
        self.results["max_score"] += 5
        
        self.results["tests"]["tool_health"] = tools_status
    
    def check_memory_accuracy(self):
        """Test 3: Sample 5 random memories, verify retrievable"""
        try:
            conn = sqlite3.connect(str(DB_PATH))
            samples = conn.execute(
                "SELECT id, content FROM messages WHERE role='assistant' ORDER BY RANDOM() LIMIT 5"
            ).fetchall()
            conn.close()
            
            retrieved = len([s for s in samples if s[1] and len(s[1]) > 10])
            self.results["tests"]["memory_accuracy"] = {
                "status": "PASS" if retrieved == 5 else "WARN",
                "samples_tested": 5,
                "retrieved": retrieved
            }
            self.results["max_score"] += 20
            if retrieved == 5:
                self.results["score"] += 20
        except Exception as e:
            self.results["tests"]["memory_accuracy"] = {"status": "ERROR", "error": str(e)}
            self.results["max_score"] += 20
            self.results["issues"].append(f"Memory accuracy check failed: {e}")
    
    def check_dashboard_status(self):
        """Test 4: Dashboard responding"""
        import urllib.request
        try:
            response = urllib.request.urlopen("http://localhost:8080/login.php", timeout=5)
            status = response.getcode()
            self.results["tests"]["dashboard"] = {
                "status": "PASS" if status == 200 else "WARN",
                "http_code": status
            }
            self.results["max_score"] += 20
            if status == 200:
                self.results["score"] += 20
        except Exception as e:
            self.results["tests"]["dashboard"] = {"status": "FAIL", "error": str(e)}
            self.results["issues"].append(f"Dashboard not responding: {e}")
            self.results["max_score"] += 20
    
    def check_git_sync(self):
        """Test 5: Git status clean"""
        import subprocess
        try:
            result = subprocess.run(
                ["git", "status", "--short"], 
                cwd=WORKSPACE, 
                capture_output=True, 
                text=True
            )
            uncommitted = result.stdout.strip()
            self.results["tests"]["git_sync"] = {
                "status": "PASS" if not uncommitted else "WARN",
                "uncommitted_files": len(uncommitted.splitlines()) if uncommitted else 0
            }
            self.results["max_score"] += 15
            if not uncommitted:
                self.results["score"] += 15
            else:
                self.results["score"] += 5  # Partial credit, not critical
        except Exception as e:
            self.results["tests"]["git_sync"] = {"status": "ERROR", "error": str(e)}
            self.results["max_score"] += 15
    
    def calculate_score(self):
        """Calculate overall health percentage"""
        if self.results["max_score"] > 0:
            percentage = (self.results["score"] / self.results["max_score"]) * 100
            self.results["health_percentage"] = round(percentage, 1)
            self.results["status"] = "HEALTHY" if percentage >= 90 else "DEGRADED" if percentage >= 70 else "CRITICAL"
        else:
            self.results["health_percentage"] = 0
            self.results["status"] = "ERROR"
    
    def log_results(self):
        """Log to activity log"""
        with open(LOG_PATH, "a") as f:
            entry = {
                "timestamp": self.results["timestamp"],
                "type": "SELF_ASSESSMENT",
                "status": self.results["status"],
                "health": self.results["health_percentage"],
                "issues": len(self.results["issues"]),
                "summary": f"Health: {self.results['health_percentage']}% | Tests: {len(self.results['tests'])} | Issues: {len(self.results['issues'])}"
            }
            f.write(json.dumps(entry) + "\n")

if __name__ == "__main__":
    import sys
    assessment = SelfAssessment()
    results = assessment.run_all()
    print(json.dumps(results, indent=2))
    sys.exit(0 if results["status"] == "HEALTHY" else 1)
