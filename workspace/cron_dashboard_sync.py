#!/usr/bin/env python3
"""
Cron Job Dashboard Sync - Fetches cron jobs and syncs to dashboard
"""

import sqlite3
import json
import os
import subprocess
from datetime import datetime

DB_PATH = os.path.expanduser('~/.openclaw/workspace/memory_system/kali_memory.db')

def ensure_cron_table():
    """Ensure cron tracking table exists"""
    with sqlite3.connect(DB_PATH) as conn:
        conn.executescript('''
            CREATE TABLE IF NOT EXISTS cron_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id TEXT UNIQUE,
                job_name TEXT,
                schedule TEXT,
                action_type TEXT,
                last_run_at DATETIME,
                next_run_at DATETIME,
                status TEXT DEFAULT 'active',
                run_count INTEGER DEFAULT 0,
                last_result TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            
            CREATE INDEX IF NOT EXISTS idx_cron_status ON cron_history(status);
            CREATE INDEX IF NOT EXISTS idx_cron_next ON cron_history(next_run_at);
        ''')

def sync_cron_jobs():
    """Sync cron jobs from OpenClaw to dashboard database"""
    ensure_cron_table()
    
    try:
        # Get cron jobs via native kali CLI
        result = subprocess.run(
            ['/home/kali/.kali/bin/kali', 'cron', 'list', '--json'],
            capture_output=True,
            text=True,
            timeout=10
        )
        
        if result.returncode == 0:
            data = json.loads(result.stdout)
            # kali cron list --json returns {"jobs": [...], "total": N}
            jobs = data.get('jobs', data) if isinstance(data, dict) else data
            
            with sqlite3.connect(DB_PATH) as conn:
                for job in jobs:
                    conn.execute('''
                        INSERT INTO cron_history 
                        (job_id, job_name, schedule, action_type, status, created_at)
                        VALUES (?, ?, ?, ?, ?, ?)
                        ON CONFLICT(job_id) DO UPDATE SET
                            job_name = excluded.job_name,
                            schedule = excluded.schedule,
                            action_type = excluded.action_type,
                            status = excluded.status
                    ''', (
                        job.get('id'),
                        job.get('name', 'Unnamed'),
                        json.dumps(job.get('schedule', {})),
                        job.get('payload', {}).get('kind', 'unknown'),
                        'active' if job.get('enabled', True) else 'disabled',
                        datetime.now().isoformat()
                    ))
                conn.commit()
                return len(jobs)
    except Exception as e:
        print(f"Error syncing cron: {e}")
        return 0

def get_cron_jobs(status: str = None):
    """Get cron jobs for dashboard display"""
    with sqlite3.connect(DB_PATH) as conn:
        conn.row_factory = sqlite3.Row
        if status:
            rows = conn.execute('''
                SELECT * FROM cron_history 
                WHERE status = ?
                ORDER BY created_at DESC
            ''', (status,)).fetchall()
        else:
            rows = conn.execute('''
                SELECT * FROM cron_history 
                ORDER BY created_at DESC
            ''').fetchall()
        return [dict(row) for row in rows]

def run_cron_job(job_id: str):
    """Trigger a cron job manually via native kali CLI"""
    try:
        result = subprocess.run(
            ['/home/kali/.kali/bin/kali', 'cron', 'run', job_id],
            capture_output=True,
            text=True,
            timeout=30
        )
        return result.returncode == 0
    except Exception as e:
        print(f"Error running cron job: {e}")
        return False

if __name__ == "__main__":
    count = sync_cron_jobs()
    print(f"Synced {count} cron jobs")
    jobs = get_cron_jobs()
    for job in jobs:
        print(f"- {job['job_name']} ({job['status']})")
