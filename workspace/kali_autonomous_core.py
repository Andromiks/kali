#!/usr/bin/env python3
"""
KALI AUTONOMOUS CORE - Master Control System
Runs 24/7, makes decisions, asks when needed, acts when clear
SELF-LEARNING: Learns from mistakes, adapts, improves

Author: Andromiks (https://github.com/Andromiks)
Project: Kali — https://github.com/Andromiks/kali
"""

import time
import json
import sqlite3
import subprocess
import sys
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
DB_PATH = WORKSPACE / 'memory_system' / 'kali_memory.db'
STATUS_FILE = WORKSPACE / 'kali_autonomous_status.json'

# Import learning system, personality engine, and tool gateway
sys.path.insert(0, str(WORKSPACE))
from kali_learning import KaliLearning
from kali_personality_engine import get_engine as get_personality
from kali_tool_gateway import ToolGateway

# ── Wave 7: read Telegram chat_id from settings.json ─────────────
import sys as _sys_kt
from pathlib import Path as _Path_kt
_independence = _Path_kt(__file__).resolve().parent / "_kali_independence" / "core"
if not _independence.is_dir():
    _independence = _Path_kt(__file__).resolve().parent.parent.parent / "_kali_independence" / "core"
_sys_kt.path.insert(0, str(_independence))
try:
    from kali_settings import telegram_chat_id as _telegram_chat_id
except ImportError:
    def _telegram_chat_id(default=_kali_master_telegram_id()):
        return default
def _kali_master_telegram_id():
    return _telegram_chat_id() or _kali_master_telegram_id()



# Shared gateway instance — all autonomous actions are visible in Dev dashboard
_gw = ToolGateway(source='autonomous')

class KaliAutonomous:
    def __init__(self):
        self.status = {
            'started': datetime.now().isoformat(),
            'last_action': None,
            'actions_taken': 0,
            'questions_asked': 0,
            'health': 'starting',
            'learning': {}
        }
        self.running = True
        self.learning = KaliLearning()
        self.personality = get_personality()
        self.log("🧠 Learning system initialized")
        self.log("💜 Personality engine loaded")
        
    def log(self, msg):
        print(f"[{datetime.now().strftime('%H:%M:%S')}] {msg}")
        self.status['last_action'] = msg
        self.save_status()
    
    def save_status(self):
        # Update learning stats
        self.status['learning'] = self.learning.get_learning_stats()
        STATUS_FILE.write_text(json.dumps(self.status, indent=2))
    
    def ask_master(self, question, priority='normal', is_alert=False):
        """Send message to Master via Telegram — respects quiet hours and budget."""
        pe = self.personality
        channel = pe.behavior.get('preferred_channel', 'telegram')

        # Alerts always go through
        if is_alert:
            pe.record_message(channel, 'alert', question[:100], is_alert=True)
            return self._send_message(question)

        # Check quiet hours and budget for non-alerts
        can_send, reason = pe.should_initiate('general')
        if not can_send:
            self.log(f"Message suppressed ({reason}): {question[:60]}...")
            # Queue for later if it's quiet hours
            if reason == 'quiet_hours':
                self._queue_message(question, priority)
            return False

        pe.record_message(channel, priority, question[:100], is_alert=False)
        return self._send_message(question)

    def _send_message(self, message):
        """Send a message to Master via Telegram (native, no openclaw)."""
        try:
            import subprocess
            result = subprocess.run([
                '/home/kali/.kali/bin/kali', 'message', 'send',
                '--channel', 'telegram',
                '--target', _kali_master_telegram_id(),
                '-m', message,
            ], timeout=15, capture_output=True, text=True)
            self.status['questions_asked'] += 1
            self.log(f"Sent to Master: {message[:50]}...")
            return result.returncode == 0
        except Exception as e:
            self.log(f"Failed to send: {e}")
            return False

    def _queue_message(self, message, priority='normal'):
        """Queue a message for delivery when quiet hours end."""
        try:
            queue_file = WORKSPACE / 'pending_messages.jsonl'
            entry = json.dumps({
                'message': message,
                'priority': priority,
                'queued_at': datetime.now().isoformat(),
                'delivered': False
            })
            with open(queue_file, 'a') as f:
                f.write(entry + '\n')
            self.log(f"Queued message for later: {message[:40]}...")
        except Exception as e:
            self.log(f"Failed to queue message: {e}")
    
    def take_action(self, action_name, command):
        """Execute autonomous action with learning + confirmation tiers."""
        context = f"cmd:{command[:50]}"
        pe = self.personality

        # Check confirmation tier
        tier = pe.get_confirmation_tier(action_name)
        if tier == 3:
            # Must ask Master first
            self.ask_master(
                f"🔒 Permission needed: {action_name}\nCommand: {command[:100]}\n\nShall I proceed?",
                priority='normal'
            )
            self.log(f"Tier 3 — asked Master before: {action_name}")
            return False  # Don't execute until approved
        
        # Check if we should retry based on learning
        if not self.learning.should_retry(action_name, context):
            _gw.log(f"Skipping {action_name} - learned it's failing", level='warn')
            self.log(f"Skipping {action_name} - learned it's failing")
            return False
        
        # Check for learned better approach
        learned_response = self.learning.get_learned_response(action_name, context)
        if learned_response:
            _gw.think(f"Using learned approach for {action_name}", category='learning')
            self.log(f"Using learned approach for {action_name}")
            command = learned_response
        
        try:
            result = _gw.run_command(command, description=f"Autonomous: {action_name}", timeout=60)
            success = result.get('status') == 'done'
            output = result.get('output', '')
            
            # Record outcome for learning
            self.learning.record_action(
                action_name, 
                context, 
                command, 
                output[:200],
                success
            )
            
            self.status['actions_taken'] += 1
            self.log(f"Action: {action_name} - {'OK' if success else 'FAILED'}")
            
            # Tier 2: report to Master after completing non-routine actions
            if success and tier == 2:
                self.ask_master(
                    f"✅ Completed: {action_name}\nResult: {output[:150] if output else 'OK'}",
                    priority='normal'
                )
            
            if not success:
                # Analyze and learn from failure
                self._handle_failure(action_name, output)
            
            return success
        except Exception as e:
            self.learning.record_action(action_name, context, command, str(e), False)
            self.log(f"Action failed: {action_name} - {e}")
            self._handle_failure(action_name, str(e))
            return False
    
    def _handle_failure(self, action_name, error):
        """Learn from failure and adapt"""
        # Analyze recent failures
        improvements = self.learning.analyze_failures()
        
        if improvements:
            # Found patterns - notify Master
            summary = '\n'.join([f"- {imp['area']}: {imp['suggestion']}" for imp in improvements[:3]])
            self.ask_master(f"🧠 I learned from failures:\n\n{summary}\n\nShould I implement these improvements?", priority='normal')
    
    def check_and_act_network(self):
        """Network security monitoring - act autonomously with learning"""
        script = WORKSPACE / 'network_monitor' / 'kali_network_guardian.sh'
        if script.exists():
            result = _gw.run_command(str(script), description="Network security scan", timeout=120)
            success = result.get('status') == 'done'
            output = result.get('output', '')
            
            # Learn from this scan
            self.learning.record_action(
                'network_scan',
                'guardian_script',
                str(script),
                output[:200],
                success
            )
            
            if 'ALERT' in output or 'CRITICAL' in output:
                # Alert Master — but respect quiet hours.
                # Only actual CRITICAL (intrusion etc.) bypasses quiet hours.
                # Routine 'ALERT' (e.g. status change) goes through normal
                # message budget + quiet hours check.
                is_critical = 'CRITICAL' in output
                self.ask_master(
                    f"🚨 Network Alert Detected!\n\n{output[:500]}",
                    priority='high',
                    is_alert=is_critical,
                )
            return success
        return False
    
    def check_and_act_git(self):
        """Auto-commit changes without asking - with learning"""
        try:
            status_result = _gw.run_command(
                'git status --porcelain',
                description="Git: check for changes",
                cwd=str(WORKSPACE)
            )
            if status_result.get('output', '').strip():
                # Changes detected - commit automatically
                _gw.run_command('git add -A', description="Git: stage all changes", cwd=str(WORKSPACE))
                commit_result = _gw.run_command(
                    f'git commit -m "Kali Auto: {datetime.now().strftime("%Y-%m-%d %H:%M")}"',
                    description="Git: auto-commit",
                    cwd=str(WORKSPACE)
                )
                
                success = commit_result.get('status') == 'done'
                output = commit_result.get('output', '')
                
                # Learn from git operations
                self.learning.record_action(
                    'git_commit',
                    'auto_commit',
                    'git add + commit',
                    output if success else output,
                    success
                )
                
                if success:
                    self.log("Git: Auto-committed changes")
                return success
        except Exception as e:
            self.learning.record_action('git_commit', 'auto_commit', 'git operations', str(e), False)
            self.log(f"Git check failed: {e}")
        return False
    
    def check_and_act_health(self):
        """Run self-assessment and act on results"""
        script = WORKSPACE / 'self_assessment_protocol.py'
        if script.exists():
            result = _gw.run_command(
                f'python3 {script}',
                description="Health: self-assessment",
                timeout=60
            )
            if result.get('status') != 'done':
                # Health issue detected
                try:
                    data = json.loads(result.get('output', '{}'))
                    if data.get('health_percentage', 100) < 70:
                        # Critical health issue — alert bypasses budget
                        issues = '\n'.join(data.get('issues', []))
                        self.ask_master(f"⚠️ Health Check Failed ({data['health_percentage']}%)\n\nIssues:\n{issues}", priority='high', is_alert=True)
                except:
                    pass
            return True
        return False
    
    def check_and_act_dashboard(self):
        """Ensure dashboard is running"""
        try:
            import socket
            sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
            result = sock.connect_ex(('localhost', 8080))
            sock.close()
            
            if result != 0:
                # Dashboard down - restart it
                _gw.log("Dashboard down - restarting...", level='warn')
                self.log("Dashboard down - restarting...")
                _gw.run_command(
                    f'nohup php -S localhost:8080 -t {WORKSPACE / "dashboard"} > /dev/null 2>&1 &',
                    description="Restart dashboard server"
                )
                time.sleep(3)
                return True
        except Exception as e:
            self.log(f"Dashboard check failed: {e}")
        return False
    
    def check_and_act_backup(self):
        """Check if backup is needed"""
        backup_script = WORKSPACE / 'backup_system.sh'
        if not backup_script.exists():
            return False
        
        # Check last backup time
        backup_dir = WORKSPACE / 'backups'
        if backup_dir.exists():
            backups = sorted(backup_dir.glob('*.tar.gz'), key=lambda p: p.stat().st_mtime, reverse=True)
            if backups:
                last_backup = datetime.fromtimestamp(backups[0].stat().st_mtime)
                if datetime.now() - last_backup > timedelta(hours=12):
                    # Backup needed - do it
                    self.take_action('backup', str(backup_script))
                    return True
        return False
    
    def proactive_morning_report(self):
        """Send morning status report — personality-aware."""
        hour = datetime.now().hour
        if hour != 8:
            return

        pe = self.personality
        # Check if proactiveness allows morning briefings
        can_send, reason = pe.should_initiate('morning_briefing')
        if not can_send:
            self.log(f"Morning report suppressed: {reason}")
            return

        stats = self.learning.get_learning_stats()
        master_state = pe.get_master_state()
        budget_left = pe.budget_remaining()

        # Adapt detail based on detail_level setting
        detail = pe.behavior.get('detail_level', 6)

        if detail <= 3:
            # Minimal
            report = f"🌅 Morning Master. All systems operational. {budget_left} messages left today."
        elif detail <= 6:
            # Concise
            report = f"""🌅 Good Morning Master!

Systems: ✅ Operational
Actions overnight: {self.status['actions_taken']}
Learning: {stats['patterns_learned']} patterns, {stats['success_rate_24h']}% success rate
Budget: {budget_left} messages remaining today

I'm here when you need me."""
        else:
            # Full breakdown
            report = f"""🌅 Good Morning Master!

Status Report:
- Actions taken: {self.status['actions_taken']}
- System health: {self.status['health']}
- Last action: {self.status['last_action']}

🧠 Learning Stats:
- Patterns learned: {stats['patterns_learned']}
- Success rate (24h): {stats['success_rate_24h']}%
- Total actions tracked: {stats['total_actions']}
- Improvements suggested: {stats['improvements_suggested']}

💜 Personality Status:
- Budget remaining: {budget_left}/{pe.behavior.get('message_budget', 5)} messages
- Quiet hours: {'active' if pe.is_quiet_hours() else 'inactive'}

I'm here and ready. What shall we accomplish today?"""

        self.ask_master(report, priority='normal')
    
    def deliver_queued_messages(self):
        """Deliver messages that were queued during quiet hours."""
        pe = self.personality
        if pe.is_quiet_hours():
            return  # Still quiet hours

        queue_file = WORKSPACE / 'pending_messages.jsonl'
        if not queue_file.exists():
            return

        try:
            lines = queue_file.read_text().strip().split('\n')
            remaining = []
            delivered = 0

            for line in lines:
                if not line.strip():
                    continue
                try:
                    entry = json.loads(line)
                except json.JSONDecodeError:
                    continue

                if entry.get('delivered'):
                    continue

                # Check budget before delivering
                if not pe.can_send_proactive():
                    remaining.append(line)
                    continue

                self._send_message(entry['message'])
                pe.record_message(
                    pe.behavior.get('preferred_channel', 'telegram'),
                    'queued', entry['message'][:100]
                )
                delivered += 1

            # Rewrite queue file with only undelivered messages
            if remaining:
                queue_file.write_text('\n'.join(remaining) + '\n')
            else:
                queue_file.unlink(missing_ok=True)

            if delivered:
                self.log(f"Delivered {delivered} queued messages")
        except Exception as e:
            self.log(f"Queue delivery error: {e}")

    def run_cycle(self):
        """One complete autonomous cycle"""
        _gw.think("Starting autonomous cycle", category='autonomous')
        self.log("=== Autonomous Cycle Starting ===")
        
        # 1. Network security — controlled by settings.json toggle
        # Master can enable/disable from Dashboard → Settings → Tools
        try:
            import json as _json
            _settings = _json.load(open('/home/kali/.openclaw/workspace/dashboard/settings.json'))
            _net_cfg = _settings.get('network_monitoring', {})
            if _net_cfg.get('enabled', False):
                self.check_and_act_network()
                time.sleep(2)
        except Exception:
            pass  # If settings unreadable, skip network check (safe default)
        
        # 2. Git auto-commit (every cycle)
        self.check_and_act_git()
        time.sleep(2)
        
        # 3. Dashboard health (every cycle)
        self.check_and_act_dashboard()
        time.sleep(2)
        
        # 4. Self-assessment (every 4 cycles = ~20 min)
        if self.status['actions_taken'] % 4 == 0:
            self.check_and_act_health()
        
        # 5. Backup check (every 12 cycles = ~1 hour)
        if self.status['actions_taken'] % 12 == 0:
            self.check_and_act_backup()
        
        # 6. Morning report (once per day)
        self.proactive_morning_report()
        
        # 7. Deliver queued messages from quiet hours
        self.deliver_queued_messages()
        
        self.status['health'] = 'operational'
        self.log("=== Cycle Complete ===")
    
    def start(self):
        """Main loop - runs forever"""
        self.log("🔥 KALI AUTONOMOUS CORE STARTING")
        self.log(f"Workspace: {WORKSPACE}")
        self.log("🧠 Self-learning enabled - I will adapt and improve")
        
        # Initial greeting
        self.ask_master("🤖 Kali Autonomous Core is now online with SELF-LEARNING enabled. I'll learn from every action, adapt to failures, and continuously improve. I'll ask when I need guidance.")
        
        cycle_count = 0
        while self.running:
            try:
                self.run_cycle()
                cycle_count += 1
                
                # Every 12 cycles (~1 hour), analyze and report learning
                if cycle_count % 12 == 0:
                    improvements = self.learning.analyze_failures()
                    if improvements:
                        self.log(f"🧠 Identified {len(improvements)} improvement opportunities")
                
                time.sleep(300)  # 5 minutes between cycles
            except KeyboardInterrupt:
                self.log("Shutdown requested")
                self.running = False
            except Exception as e:
                self.log(f"ERROR: {e}")
                self.learning.record_action('system', 'main_loop', 'cycle_execution', str(e), False)
                time.sleep(60)  # Wait 1 min on error
        
        self.log("Shutdown complete")

if __name__ == '__main__':
    kali = KaliAutonomous()
    kali.start()
