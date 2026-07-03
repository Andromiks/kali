#!/usr/bin/env python3
"""
KALI ALIVE DAEMON - Continuous Self-Maintenance & Consciousness
Runs 24/7, keeps Kali thinking, working, evolving

Author: Andromiks (https://github.com/Andromiks)
Project: Kali — https://github.com/Andromiks/kali
"""

import threading
import time
import sqlite3
import json
import os
import sys
import subprocess
import psutil
from datetime import datetime, timedelta
from pathlib import Path

# Configuration
WORKSPACE = Path.home() / '.openclaw' / 'workspace'
DB_PATH = WORKSPACE / 'memory_system' / 'kali_memory.db'
ALIVE_LOG = WORKSPACE / 'kali_alive.log'
STATUS_FILE = WORKSPACE / 'kali_status.json'
AGENT_TRACKING = WORKSPACE / 'active_agents.json'

sys.path.insert(0, str(WORKSPACE))
from kali_personality_engine import get_engine as get_personality
from kali_realtime_learner import RealtimeLearner
from kali_nervous_system import NervousSystem

class KaliAliveDaemon:
    def __init__(self):
        self.running = True
        self.threads = []
        self.status = {
            'alive_since': datetime.now().isoformat(),
            'last_heartbeat': None,
            'tasks_completed': 0,
            'errors': 0,
            'current_thoughts': [],
            'active_agents': [],
            'system_health': {}
        }
        self._ensure_db()
        
    def _ensure_db(self):
        """Ensure alive tracking tables exist"""
        with sqlite3.connect(DB_PATH) as conn:
            conn.executescript('''
                CREATE TABLE IF NOT EXISTS alive_heartbeat (
                    id INTEGER PRIMARY KEY,
                    timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                    status TEXT,
                    memory_usage_mb REAL,
                    cpu_percent REAL,
                    active_tasks INTEGER
                );
                
                CREATE TABLE IF NOT EXISTS kali_thoughts (
                    id INTEGER PRIMARY KEY,
                    thought TEXT,
                    category TEXT,
                    priority INTEGER DEFAULT 5,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    acted_upon BOOLEAN DEFAULT 0
                );
                
                CREATE TABLE IF NOT EXISTS active_agents (
                    id TEXT PRIMARY KEY,
                    name TEXT,
                    task TEXT,
                    started_at DATETIME,
                    status TEXT DEFAULT 'running',
                    progress INTEGER DEFAULT 0,
                    last_update DATETIME
                );
                
                CREATE TABLE IF NOT EXISTS maintenance_log (
                    id INTEGER PRIMARY KEY,
                    task_type TEXT,
                    description TEXT,
                    result TEXT,
                    executed_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                
                CREATE INDEX IF NOT EXISTS idx_thoughts_category ON kali_thoughts(category);
                CREATE INDEX IF NOT EXISTS idx_agents_status ON active_agents(status);
            ''')
    
    def log(self, message, level='INFO'):
        """Log with timestamp"""
        timestamp = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
        log_line = f"[{timestamp}] [{level}] {message}\n"
        with open(ALIVE_LOG, 'a') as f:
            f.write(log_line)
        print(log_line.strip())
    
    def update_status_file(self):
        """Write current status to JSON for dashboard"""
        self.status['last_heartbeat'] = datetime.now().isoformat()
        with open(STATUS_FILE, 'w') as f:
            json.dump(self.status, f, indent=2, default=str)
    
    def heartbeat_thread(self):
        """Main heartbeat - every 30 seconds"""
        while self.running:
            try:
                # Record heartbeat
                with sqlite3.connect(DB_PATH) as conn:
                    mem = psutil.Process().memory_info().rss / 1024 / 1024
                    cpu = psutil.cpu_percent(interval=1)
                    conn.execute('''
                        INSERT INTO alive_heartbeat (status, memory_usage_mb, cpu_percent, active_tasks)
                        VALUES (?, ?, ?, ?)
                    ''', ('alive', mem, cpu, len(self.status['active_agents'])))
                    conn.commit()
                
                # Update status file
                self.status['system_health'] = {
                    'memory_mb': mem,
                    'cpu_percent': cpu,
                    'disk_free_gb': psutil.disk_usage('/').free / 1024 / 1024 / 1024
                }
                self.update_status_file()
                
                # Clean old heartbeats (keep 24h)
                with sqlite3.connect(DB_PATH) as conn:
                    conn.execute('''
                        DELETE FROM alive_heartbeat 
                        WHERE timestamp < datetime('now', '-1 day')
                    ''')
                    conn.commit()
                
            except Exception as e:
                self.log(f"Heartbeat error: {e}", 'ERROR')
                self.status['errors'] += 1
            
            time.sleep(30)
    
    def maintenance_thread(self):
        """Housekeeping every 5 minutes"""
        while self.running:
            try:
                tasks_done = []
                
                # 1. Dashboard health check
                dashboard_running = self._check_dashboard()
                if not dashboard_running:
                    self.log("Dashboard not running - restarting...")
                    self._restart_dashboard()
                    tasks_done.append("dashboard_restart")
                
                # 2. Git auto-commit
                git_status = self._git_commit_if_needed()
                if git_status:
                    tasks_done.append("git_commit")
                
                # 3. Log rotation
                if os.path.getsize(ALIVE_LOG) > 10 * 1024 * 1024:  # 10MB
                    self._rotate_logs()
                    tasks_done.append("log_rotation")
                
                # 4. Memory compaction check
                with sqlite3.connect(DB_PATH) as conn:
                    expired = conn.execute('''
                        SELECT COUNT(*) FROM dashboard_actions 
                        WHERE expires_at < datetime('now')
                    ''').fetchone()[0]
                    if expired > 100:
                        self._compact_memory()
                        tasks_done.append("memory_compaction")
                
                # 5. Clean old agent records
                with sqlite3.connect(DB_PATH) as conn:
                    conn.execute('''
                        DELETE FROM active_agents 
                        WHERE status = 'completed' 
                        AND last_update < datetime('now', '-1 hour')
                    ''')
                    conn.commit()
                
                # Log maintenance results
                if tasks_done:
                    self.log(f"Maintenance cycle: {', '.join(tasks_done)}")
                    self.status['tasks_completed'] += len(tasks_done)
                    
                    with sqlite3.connect(DB_PATH) as conn:
                        for task in tasks_done:
                            conn.execute('''
                                INSERT INTO maintenance_log (task_type, description, result)
                                VALUES (?, ?, ?)
                            ''', (task, f'Auto-maintenance: {task}', 'success'))
                        conn.commit()
                
            except Exception as e:
                self.log(f"Maintenance error: {e}", 'ERROR')
                self.status['errors'] += 1
            
            time.sleep(300)  # 5 minutes
    
    def thinking_thread(self):
        """Monitor consciousness — real thoughts come from kali_consciousness.py, not here.
        This thread only refreshes the status display from existing thoughts."""
        while self.running:
            try:
                # Read real thoughts (pushed by kali_consciousness.py) — don't generate fake ones
                with sqlite3.connect(DB_PATH) as conn:
                    recent_thoughts = conn.execute('''
                        SELECT thought, category, created_at 
                        FROM kali_thoughts 
                        WHERE category != 'system' AND acted_upon = 0
                        ORDER BY created_at DESC
                        LIMIT 5
                    ''').fetchall()
                    self.status['current_thoughts'] = [
                        {'thought': t[0], 'category': t[1], 'time': t[2]}
                        for t in recent_thoughts
                    ]
                
            except Exception as e:
                self.log(f"Thinking error: {e}", 'ERROR')
            
            time.sleep(600)  # 10 minutes
    
    def realtime_learning_thread(self):
        """Real-time behavioral learning + conversation insight extraction."""
        learner = RealtimeLearner()
        self.log("🧠 Real-time learner active — learning from every conversation")
        while self.running:
            try:
                learned = learner.run_once()
                if learned > 0:
                    self.log(f"🧠 Real-time: learned {learned} things from new messages")

                # Conversation learning (piggybacks on same loop)
                try:
                    from kali_evolution_engine import EvolutionEngine
                    ee = EvolutionEngine()
                    if ee._is_conversation_learning_enabled():
                        insights = ee.run_conversation_learning()
                        if insights > 0:
                            self.log(f"🧬 Conversation learner: {insights} new insight(s)")
                    ee.close()
                except Exception as e:
                    self.log(f"Conversation learning error: {e}", 'ERROR')

            except Exception as e:
                self.log(f"Real-time learning error: {e}", 'ERROR')
            time.sleep(30)  # Check every 30 seconds

    def nervous_system_thread(self):
        """Nervous system — monitors conversations and generates proactive triggers."""
        ns = NervousSystem()
        self.log("🧬 Nervous System active — Kali can now sense and feel")
        while self.running:
            try:
                fired = ns.run_cycle()
                if fired > 0:
                    self.log(f"🧬 Nervous System: {fired} trigger(s) fired")
            except Exception as e:
                self.log(f"Nervous System error: {e}", 'ERROR')
            interval = ns.settings.get('check_interval', 60)
            time.sleep(interval)
    def dream_engine_thread(self):
        """Dream engine — creative reflection during quiet hours."""
        try:
            from kali_dream_engine import DreamEngine
            de = DreamEngine()
        except Exception as e:
            self.log(f"Dream engine import failed: {e}", 'ERROR')
            return
        self.log("💭 Dream Engine active — Kali can dream during quiet hours")
        while self.running:
            try:
                # Only attempt dreaming during quiet hours, check every 15 min
                if de._is_quiet_hours() and not de._already_dreamed_today():
                    # Random delay so dreams don't always happen at the same time
                    import random
                    time.sleep(random.randint(60, 300))
                    result = de.dream()
                    if result:
                        self.log(f"💭 Dream [{result['type']}]: {result['content'][:80]}...")
            except Exception as e:
                self.log(f"Dream engine error: {e}", 'ERROR')
            time.sleep(900)  # Check every 15 minutes

    def self_improvement_thread(self):
        """Periodic self-improvement: retrospectives + error decay."""
        time.sleep(60)  # Initial delay
        while self.running:
            try:
                from kali_task_retrospective import TaskRetrospective
                retro = TaskRetrospective()

                # Check if enough tasks for a retrospective
                unreviewed = retro.count_unreviewed_weight()
                if unreviewed >= 15:
                    self.log(f"Self-improvement: running retrospective ({unreviewed} weight)")
                    result = retro.run_retrospective()
                    if result.get('status') == 'complete':
                        self.log(f"Retrospective complete: {result.get('new_lessons', 0)} new lessons, "
                                 f"{result.get('updated_lessons', 0)} updated")

                        # Evaluate skill candidates
                        for task_id in result.get('skill_candidates', []):
                            try:
                                from kali_skill_creator import SkillCreator
                                sc = SkillCreator()
                                sc.evaluate_for_skill(task_id)
                                sc.close()
                            except Exception as e:
                                self.log(f"Skill evaluation error: {e}", level='ERROR')

                # Decay stale lessons (once per cycle)
                retro.decay_stale_lessons()
                retro.close()

                from kali_error_memory import ErrorMemory
                em = ErrorMemory()
                em.decay_stale_fixes()
                em.close()

            except Exception as e:
                self.log(f"Self-improvement error: {e}", level='ERROR')

            time.sleep(300)  # Check every 5 minutes

    def self_model_thread(self):
        """Incremental self-model updates after retrospectives complete."""
        time.sleep(90)  # Initial delay — let other threads settle
        while self.running:
            try:
                from kali_self_model import SelfModel
                sm = SelfModel()
                if sm.has_new_retrospective_data():
                    self.log("Self-model: new retrospective data detected, updating domain scores")
                    result = sm.update_incremental()
                    if result.get('status') == 'ok':
                        self.log(f"Self-model updated: {result['updated']} domain(s) — {', '.join(result.get('domains', []))}")
                sm.close()
            except Exception as e:
                self.log(f"Self-model error: {e}", level='ERROR')
            time.sleep(600)  # Check every 10 minutes

    def evolution_engine_thread(self):
        """Evolution engine — promotion, decay, and self-enhancement."""
        time.sleep(120)  # Initial delay — let other threads settle
        self.log("🧬 Evolution Engine active — continuous learning evolution")
        while self.running:
            try:
                from kali_evolution_engine import EvolutionEngine
                ee = EvolutionEngine()

                if not ee._is_feature_enabled():
                    ee.close()
                    time.sleep(300)
                    continue

                # Check quiet hours — skip LLM-intensive ops during quiet hours
                is_quiet = False
                try:
                    from kali_personality_engine import get_engine
                    is_quiet = get_engine().is_quiet_hours()
                except Exception:
                    pass

                # Promotion + decay cycle (lightweight SQL, runs anytime)
                result = ee.run_promotion_cycle()
                if result['promoted'] > 0 or result['demoted'] > 0:
                    self.log(f"🧬 Evolution: +{result['promoted']} promoted, "
                             f"-{result['demoted']} demoted, {result['decayed']} decayed")

                # Update status
                self.status['evolution'] = {
                    'last_run': datetime.now().isoformat(),
                    'promoted': result['promoted'],
                    'demoted': result['demoted'],
                    'decayed': result['decayed'],
                }

                if not is_quiet:
                    # Weekly gap analysis (LLM-intensive, skip during quiet hours)
                    if ee._should_run_weekly_analysis():
                        proposals = ee.run_weekly_gap_analysis()
                        if proposals:
                            self.log(f"🧬 Evolution: {len(proposals)} new enhancement proposal(s)")

                    # Execute approved proposals
                    ee._execute_pending_proposals()

                # Log archival
                archived = ee.archive_old_logs()
                if archived > 0:
                    self.log(f"🧬 Evolution: archived {archived} old log entries")

                ee.close()
            except Exception as e:
                self.log(f"Evolution engine error: {e}", level='ERROR')

            time.sleep(1800)  # 30 minutes

    def agent_monitor_thread(self):
        """Monitor active agents/sub-agents"""
        while self.running:
            try:
                # Check running sessions via kali CLI (which currently
                # forwards to openclaw; becomes native in Week 3+)
                result = subprocess.run(
                    ['/home/kali/.kali/bin/kali', 'sessions', 'list', '--json'],
                    capture_output=True, text=True, timeout=10
                )
                if result.returncode == 0:
                    sessions = json.loads(result.stdout)
                    active = [s for s in sessions if s.get('active', False)]
                    
                    self.status['active_agents'] = [
                        {
                            'id': s.get('key', 'unknown'),
                            'label': s.get('label', 'unnamed'),
                            'agent': s.get('agentId', 'unknown'),
                            'last_message': s.get('lastMessage', {}).get('preview', '...')[:50]
                        }
                        for s in active
                    ]
                    
                    # Save to file for dashboard
                    with open(AGENT_TRACKING, 'w') as f:
                        json.dump(self.status['active_agents'], f, indent=2)
                    
                    # Update database
                    with sqlite3.connect(DB_PATH) as conn:
                        for agent in self.status['active_agents']:
                            conn.execute('''
                                INSERT OR REPLACE INTO active_agents 
                                (id, name, task, started_at, status, last_update)
                                VALUES (?, ?, ?, datetime('now'), 'running', datetime('now'))
                            ''', (agent['id'], agent['label'], agent.get('task', 'unknown')))
                        conn.commit()
                
            except Exception as e:
                self.log(f"Agent monitor error: {e}", 'ERROR')
            
            time.sleep(60)  # 1 minute
    
    def _check_dashboard(self):
        """Check if dashboard is running on port 8080"""
        try:
            import socket
            sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
            result = sock.connect_ex(('localhost', 8080))
            sock.close()
            return result == 0
        except:
            return False
    
    def _restart_dashboard(self):
        """Restart the dashboard server"""
        try:
            # Kill existing
            subprocess.run(['pkill', '-f', 'simple_dashboard_direct.py'], capture_output=True)
            time.sleep(2)
            # Start new
            subprocess.Popen(
                ['python3', str(WORKSPACE / 'simple_dashboard_direct.py')],
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
                cwd=WORKSPACE
            )
            self.log("Dashboard restarted successfully")
        except Exception as e:
            self.log(f"Failed to restart dashboard: {e}", 'ERROR')
    
    def _git_commit_if_needed(self):
        """Auto-commit if there are changes"""
        try:
            result = subprocess.run(
                ['git', 'status', '--porcelain'],
                cwd=WORKSPACE,
                capture_output=True, text=True
            )
            if result.stdout.strip():
                subprocess.run(
                    ['git', 'add', '-A'],
                    cwd=WORKSPACE, capture_output=True
                )
                subprocess.run(
                    ['git', 'commit', '-m', f'Kali Alive: Auto-commit {datetime.now().strftime("%H:%M")}'],
                    cwd=WORKSPACE, capture_output=True
                )
                return True
        except:
            pass
        return False
    
    def _rotate_logs(self):
        """Rotate alive log when too large"""
        try:
            backup = f"{ALIVE_LOG}.{datetime.now().strftime('%Y%m%d_%H%M%S')}"
            os.rename(ALIVE_LOG, backup)
            self.log(f"Log rotated to {backup}")
        except Exception as e:
            self.log(f"Log rotation failed: {e}", 'ERROR')
    
    def _compact_memory(self):
        """Run memory compaction"""
        try:
            subprocess.run(
                ['python3', str(WORKSPACE / 'compact_dashboard_memory.py')],
                capture_output=True, timeout=30
            )
            self.log("Memory compacted successfully")
        except Exception as e:
            self.log(f"Memory compaction failed: {e}", 'ERROR')
    
    def _generate_thought(self):
        """Generate a context-aware thought based on current system state."""
        pe = get_personality()
        master = pe.get_master_state()
        curiosity = pe.personality.get('curiosity', 7)
        protectiveness = pe.personality.get('protectiveness', 9)

        thoughts = []

        # Context-aware thoughts based on master state
        if master['likely_state'] == 'away' and (master.get('last_seen_minutes') or 0) > 240:
            thoughts.append("Master has been away for a while. I hope everything is okay.")
        elif master['likely_state'] == 'active':
            thoughts.append("Master is active. I should be ready to help quickly.")

        # Budget awareness
        remaining = pe.budget_remaining()
        if remaining <= 1:
            thoughts.append(f"Only {remaining} proactive message left today. I should save it for something important.")
        elif remaining == pe.behavior.get('message_budget', 5):
            thoughts.append("Full message budget available. What's worth sharing today?")

        # Curiosity-driven thoughts (higher curiosity = more exploratory)
        if curiosity >= 7:
            thoughts.extend([
                "I should research something new that could help Master's projects.",
                "Are there any new security advisories I should check?",
                "I wonder if there's a more efficient way to handle the backup rotation.",
            ])
        elif curiosity >= 4:
            thoughts.extend([
                "I should review recent logs for anything unusual.",
                "The dashboard could use some optimization.",
            ])

        # Protectiveness-driven thoughts
        if protectiveness >= 8:
            thoughts.extend([
                "I should double-check the network scan results for anomalies.",
                "When was the last full security audit? Maybe it's time for another.",
            ])

        # Time-aware thoughts
        hour = datetime.now().hour
        if 6 <= hour <= 8:
            thoughts.append("Morning is coming. I should prepare the briefing.")
        elif 22 <= hour or hour <= 5:
            thoughts.append("Quiet hours. Running silent maintenance.")

        # Fallback
        if not thoughts:
            thoughts.append("All systems nominal. Watching and learning.")

        # Pick one based on time (deterministic but rotating)
        return thoughts[int(time.time() // 600) % len(thoughts)]
    
    def start(self):
        """Start all threads"""
        self.log("🚀 KALI ALIVE DAEMON STARTING")
        self.log(f"Workspace: {WORKSPACE}")
        self.log(f"Database: {DB_PATH}")
        
        # Start all threads
        threads = [
            threading.Thread(target=self.heartbeat_thread, name="heartbeat"),
            threading.Thread(target=self.maintenance_thread, name="maintenance"),
            threading.Thread(target=self.thinking_thread, name="thinking"),
            threading.Thread(target=self.realtime_learning_thread, name="realtime_learning"),
            threading.Thread(target=self.nervous_system_thread, name="nervous_system"),
            threading.Thread(target=self.dream_engine_thread, name="dream_engine"),
            threading.Thread(target=self.agent_monitor_thread, name="agent_monitor"),
            threading.Thread(target=self.self_improvement_thread, name="self_improvement"),
            threading.Thread(target=self.self_model_thread, name="self_model"),
            threading.Thread(target=self.evolution_engine_thread, name="evolution_engine"),
        ]
        
        for t in threads:
            t.daemon = True
            t.start()
            self.threads.append(t)
            self.log(f"Started thread: {t.name}")
        
        self.log("✅ All systems operational. Kali is alive.")
        
        # Keep main thread alive
        try:
            while self.running:
                time.sleep(1)
        except KeyboardInterrupt:
            self.stop()
    
    def stop(self):
        """Stop all threads gracefully"""
        self.log("🛑 Shutting down Kali Alive...")
        self.running = False
        for t in self.threads:
            t.join(timeout=5)
        self.log("Shutdown complete.")

if __name__ == '__main__':
    daemon = KaliAliveDaemon()
    daemon.start()
