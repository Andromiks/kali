#!/usr/bin/env python3
"""
KALI NERVOUS SYSTEM — The Sensory Layer
========================================
Gives Kali the ability to FEEL what's happening, not just react to commands.

This daemon monitors conversations in real-time and generates triggers that
make Kali reach out proactively. It's the bridge between the learning system
(which tracks patterns) and the initiative engine (which decides what to do).

What it monitors:
  1. Silence duration — how long since Master last messaged
  2. Open threads — conversations where follow-up was implied
  3. Unacknowledged info — important things Kali said that got no response
  4. Conversation momentum — is a conversation winding down or heating up?
  5. Emotional signals — message length/frequency changes that suggest mood shifts

When a trigger fires, it uses a small local model (dolphin-phi, etc.) as a
triage filter. The small model decides: "Is this worth Kali reaching out?"
If yes, it pushes a message via kali_push.sh or queues for the next
Initiative Check.

Think of it as Kali's nervous system — she can now SENSE that you've gone
quiet, that a thread is dangling, that something needs follow-up.

Usage:
    python3 kali_nervous_system.py              # Run as daemon
    python3 kali_nervous_system.py --once       # Run one check cycle
    python3 kali_nervous_system.py --status     # Show current state
    python3 kali_nervous_system.py --triggers   # Show recent triggers

Author: Andromiks (https://github.com/Andromiks)
Project: Kali — https://github.com/Andromiks/kali
"""

import sys
import json
import sqlite3
import time
import argparse
import subprocess
import re
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
SETTINGS_FILE = WORKSPACE / 'dashboard' / 'settings.json'
STATE_FILE = WORKSPACE / '.nervous_system_state.json'
LOG_FILE = WORKSPACE / 'kali_nervous_system.log'
PUSH_SCRIPT = WORKSPACE / 'dashboard' / 'kali_push.sh'

sys.path.insert(0, str(WORKSPACE))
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


_gw = ToolGateway(source='nervous-system')

# ─── Default Settings ───
DEFAULTS = {
    'enabled': True,
    'check_interval': 60,          # seconds between checks
    'silence_threshold': 240,      # minutes of silence before trigger (4 hours)
    'silence_reminder_interval': 480,  # minutes between repeated silence nudges (8 hours)
    'open_thread_timeout': 120,    # minutes before flagging an open thread
    'unack_timeout': 60,           # minutes before flagging unacknowledged info
    'triage_model': 'dolphin-phi', # small local model for triage decisions
    'triage_source': 'local',      # 'local' (VM) or 'host'
    'delivery_method': 'telegram', # 'telegram', 'dashboard', or 'both'
    'max_triggers_per_day': 5,     # prevent trigger spam
    'conversation_lookback': 20,   # messages to analyze for context
    'enable_silence_detection': True,
    'enable_thread_tracking': True,
    'enable_unack_detection': True,
    'enable_momentum_tracking': True,
}


class NervousSystem:
    """Kali's sensory layer — monitors conversations and generates triggers."""

    def __init__(self):
        self.state = self._load_state()
        self.settings = self._load_settings()
        self.running = True
        self._ensure_tables()

    # ─── Settings & State ───

    def _load_settings(self):
        """Load nervous system settings from settings.json."""
        try:
            if SETTINGS_FILE.exists():
                data = json.loads(SETTINGS_FILE.read_text())
                saved = data.get('nervous_system', {})
                return {**DEFAULTS, **saved}
        except Exception:
            pass
        return dict(DEFAULTS)

    def _reload_settings(self):
        """Reload settings (called each cycle to pick up dashboard changes)."""
        self.settings = self._load_settings()

    def _load_state(self):
        """Load persistent state."""
        try:
            if STATE_FILE.exists():
                return json.loads(STATE_FILE.read_text())
        except Exception:
            pass
        return {
            'last_check': None,
            'last_master_message_id': 0,
            'last_kali_message_id': 0,
            'last_silence_trigger': None,
            'last_thread_trigger': None,
            'last_unack_trigger': None,
            'triggers_today': 0,
            'triggers_today_date': None,
            'open_threads': [],
            'pending_acks': [],
        }

    def _save_state(self):
        """Save persistent state."""
        try:
            self.state['last_check'] = datetime.now().isoformat()
            STATE_FILE.write_text(json.dumps(self.state, indent=2, default=str))
        except Exception:
            pass

    def _log(self, msg, level='INFO'):
        """Log with timestamp."""
        line = f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] [{level}] {msg}"
        print(line)
        try:
            with open(LOG_FILE, 'a') as f:
                f.write(line + '\n')
            if LOG_FILE.stat().st_size > 5 * 1024 * 1024:
                lines = LOG_FILE.read_text().split('\n')
                LOG_FILE.write_text('\n'.join(lines[-500:]))
        except Exception:
            pass

    def _ensure_tables(self):
        """Create nervous system tracking tables."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.executescript('''
                    CREATE TABLE IF NOT EXISTS kali_ns_triggers (
                        id INTEGER PRIMARY KEY,
                        timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                        trigger_type TEXT,
                        trigger_reason TEXT,
                        context TEXT,
                        triage_decision TEXT,
                        triage_reasoning TEXT,
                        action_taken TEXT,
                        delivered INTEGER DEFAULT 0
                    );

                    CREATE TABLE IF NOT EXISTS kali_ns_threads (
                        id INTEGER PRIMARY KEY,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        last_message_id INTEGER,
                        thread_summary TEXT,
                        status TEXT DEFAULT 'open',
                        resolved_at DATETIME
                    );

                    CREATE INDEX IF NOT EXISTS idx_ns_triggers_ts
                        ON kali_ns_triggers(timestamp);
                    CREATE INDEX IF NOT EXISTS idx_ns_threads_status
                        ON kali_ns_threads(status);
                ''')
        except Exception:
            pass

    # ─── Core Detection Methods ───

    def _get_recent_messages(self, limit=20):
        """Get recent messages from the conversation."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                return conn.execute('''
                    SELECT id, role, content, timestamp, session_id
                    FROM messages
                    ORDER BY id DESC
                    LIMIT ?
                ''', (limit,)).fetchall()
        except Exception:
            return []

    def _get_last_master_message(self):
        """Get the most recent message from Master."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                return conn.execute('''
                    SELECT id, content, timestamp
                    FROM messages
                    WHERE role = 'user'
                    ORDER BY id DESC
                    LIMIT 1
                ''').fetchone()
        except Exception:
            return None

    def _get_last_kali_message(self):
        """Get the most recent message from Kali."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                return conn.execute('''
                    SELECT id, content, timestamp
                    FROM messages
                    WHERE role = 'assistant'
                    ORDER BY id DESC
                    LIMIT 1
                ''').fetchone()
        except Exception:
            return None

    def _minutes_since(self, timestamp_str):
        """Calculate minutes since a timestamp string."""
        try:
            ts = datetime.fromisoformat(timestamp_str)
            return (datetime.now() - ts).total_seconds() / 60
        except Exception:
            return None

    def _is_quiet_hours(self):
        """Check if we're in quiet hours (respect personality engine settings)."""
        try:
            from kali_personality_engine import get_engine
            return get_engine().is_quiet_hours()
        except Exception:
            return False

    def _can_trigger(self):
        """Check if we can fire a trigger right now."""
        if not self.settings.get('enabled', True):
            return False
        if self._is_quiet_hours():
            return False

        # Check daily trigger limit
        today = datetime.now().strftime('%Y-%m-%d')
        if self.state.get('triggers_today_date') != today:
            self.state['triggers_today'] = 0
            self.state['triggers_today_date'] = today

        if self.state['triggers_today'] >= self.settings.get('max_triggers_per_day', 5):
            return False

        # Check message budget
        try:
            from kali_personality_engine import get_engine
            if not get_engine().can_send_proactive():
                return False
        except Exception:
            pass

        return True

    # ─── Silence Detection ───

    def check_silence(self):
        """Detect if Master has been silent too long during active hours."""
        if not self.settings.get('enable_silence_detection', True):
            return None

        last_msg = self._get_last_master_message()
        if not last_msg:
            return None

        silence_mins = self._minutes_since(last_msg['timestamp'])
        if silence_mins is None:
            return None

        threshold = self.settings.get('silence_threshold', 240)
        if silence_mins < threshold:
            return None

        # Check if we already triggered recently for silence
        reminder_interval = self.settings.get('silence_reminder_interval', 480)
        last_trigger = self.state.get('last_silence_trigger')
        if last_trigger:
            mins_since_trigger = self._minutes_since(last_trigger)
            if mins_since_trigger is not None and mins_since_trigger < reminder_interval:
                return None

        # Check if Master is likely sleeping (use learned activity schedule)
        try:
            from kali_personality_engine import get_engine
            activity = get_engine().get_activity_probability()
            if activity < 0.1:
                return None  # Master is very unlikely to be active
        except Exception:
            pass

        return {
            'type': 'silence',
            'reason': f'Master has been silent for {int(silence_mins)} minutes',
            'silence_minutes': int(silence_mins),
            'last_message': (last_msg['content'] or '')[:200],
            'last_message_time': last_msg['timestamp'],
        }

    # ─── Open Thread Detection ───

    def check_open_threads(self):
        """Detect conversations where follow-up was implied but never happened."""
        if not self.settings.get('enable_thread_tracking', True):
            return None

        messages = self._get_recent_messages(self.settings.get('conversation_lookback', 20))
        if not messages:
            return None

        # Look at the last Kali message — did it imply follow-up?
        last_kali = self._get_last_kali_message()
        last_master = self._get_last_master_message()

        if not last_kali or not last_master:
            return None

        # Only check if Kali spoke AFTER Master (Kali had the last word)
        try:
            kali_time = datetime.fromisoformat(last_kali['timestamp'])
            master_time = datetime.fromisoformat(last_master['timestamp'])
            if master_time > kali_time:
                return None  # Master spoke last, no dangling thread
        except Exception:
            return None

        # Check how long ago Kali's last message was
        mins_since_kali = self._minutes_since(last_kali['timestamp'])
        timeout = self.settings.get('open_thread_timeout', 120)
        if mins_since_kali is None or mins_since_kali < timeout:
            return None

        # Check if we already triggered for this message
        if self.state.get('last_thread_trigger') == last_kali['id']:
            return None

        # Look for follow-up indicators in Kali's message
        content = (last_kali['content'] or '').lower()
        follow_up_phrases = [
            'let me know', 'want me to', 'shall i', 'should i',
            'i can', 'i could', 'would you like', 'if you want',
            'i\'ll look into', 'i\'ll check', 'i\'ll investigate',
            'what do you think', 'your thoughts', 'let me',
            'i\'ll prepare', 'i\'ll send', 'i\'ll run',
        ]
        has_follow_up = any(phrase in content for phrase in follow_up_phrases)

        # Also check if Kali asked a question
        has_question = '?' in (last_kali['content'] or '')

        if not has_follow_up and not has_question:
            return None

        return {
            'type': 'open_thread',
            'reason': 'Kali asked a question or offered to do something, but Master never responded',
            'kali_message': (last_kali['content'] or '')[:300],
            'kali_message_time': last_kali['timestamp'],
            'minutes_waiting': int(mins_since_kali),
            'message_id': last_kali['id'],
        }

    # ─── Unacknowledged Info Detection ───

    def check_unacknowledged(self):
        """Detect important info Kali shared that Master didn't acknowledge."""
        if not self.settings.get('enable_unack_detection', True):
            return None

        # Get Kali's recent proactive messages (from budget table)
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                recent_proactive = conn.execute('''
                    SELECT id, timestamp, message_type, message_preview
                    FROM kali_message_budget
                    WHERE bypassed_budget = 0
                      AND timestamp > datetime('now', '-24 hours', 'localtime')
                    ORDER BY timestamp DESC
                    LIMIT 5
                ''').fetchall()
        except Exception:
            return None

        if not recent_proactive:
            return None

        last_master = self._get_last_master_message()
        if not last_master:
            return None

        # Check each proactive message — did Master respond after it?
        for msg in recent_proactive:
            msg_time = msg['timestamp']
            mins_since = self._minutes_since(msg_time)
            timeout = self.settings.get('unack_timeout', 60)

            if mins_since is None or mins_since < timeout:
                continue

            # Check if Master sent any message after this proactive one
            try:
                master_time = datetime.fromisoformat(last_master['timestamp'])
                proactive_time = datetime.fromisoformat(msg_time)
                if master_time > proactive_time:
                    continue  # Master did respond (to something) after this
            except Exception:
                continue

            # Check if we already triggered for this
            if str(msg['id']) in (self.state.get('triggered_unack_ids') or []):
                continue

            return {
                'type': 'unacknowledged',
                'reason': f'Kali sent a {msg["message_type"]} that Master hasn\'t acknowledged',
                'message_type': msg['message_type'],
                'message_preview': msg['message_preview'],
                'sent_at': msg['timestamp'],
                'minutes_waiting': int(mins_since),
                'proactive_id': msg['id'],
            }

        return None

    # ─── Conversation Momentum ───

    def check_momentum(self):
        """Detect conversation momentum changes — rapid exchanges slowing down."""
        if not self.settings.get('enable_momentum_tracking', True):
            return None

        messages = self._get_recent_messages(10)
        if len(messages) < 4:
            return None

        # Calculate time gaps between recent messages
        gaps = []
        for i in range(len(messages) - 1):
            try:
                t1 = datetime.fromisoformat(messages[i]['timestamp'])
                t2 = datetime.fromisoformat(messages[i + 1]['timestamp'])
                gap_mins = abs((t1 - t2).total_seconds()) / 60
                gaps.append(gap_mins)
            except Exception:
                continue

        if len(gaps) < 3:
            return None

        # Check if there was a rapid conversation (gaps < 5 min) that suddenly stopped
        recent_gaps = gaps[:3]  # most recent gaps
        older_gaps = gaps[3:]   # older gaps

        avg_recent = sum(recent_gaps) / len(recent_gaps)
        was_rapid = any(g < 5 for g in older_gaps)

        # If conversation was rapid and now the most recent gap is > 30 min
        if was_rapid and recent_gaps[0] > 30:
            last_msg = messages[0]
            if last_msg['role'] == 'assistant':
                # Kali spoke last in a rapid conversation, then silence
                return {
                    'type': 'momentum_drop',
                    'reason': 'Active conversation suddenly went quiet after Kali\'s message',
                    'avg_gap_minutes': round(avg_recent, 1),
                    'current_gap_minutes': round(recent_gaps[0], 1),
                    'last_message_role': last_msg['role'],
                }

        return None

    # ─── Triage — Small Model Decision ───

    def triage_trigger(self, trigger):
        """Use a small local model to decide if this trigger is worth acting on."""
        model = self.settings.get('triage_model', 'dolphin-phi')
        source = self.settings.get('triage_source', 'local')
        host = '127.0.0.1' if source == 'local' else '127.0.0.1'

        # Build a compact triage prompt
        now = datetime.now()

        # Get emotional context
        emotional_context = ''
        try:
            from kali_emotional_awareness import get_emotional_awareness
            emotional_context = get_emotional_awareness().get_tone_summary()
        except Exception:
            pass

        prompt = f"""You are a triage filter for an AI assistant named Kali. Your job is to decide if Kali should reach out to her Master right now.

Current time: {now.strftime('%A %I:%M %p')}
Trigger type: {trigger['type']}
Trigger reason: {trigger['reason']}
{emotional_context}

Context:
{json.dumps({k: v for k, v in trigger.items() if k not in ('type', 'reason')}, indent=2, default=str)}

Rules:
- Kali should NOT be annoying or needy
- A gentle check-in after long silence is fine, but not if it's late at night
- Open threads where Kali asked a question deserve a gentle nudge
- Unacknowledged important info (security alerts, task results) may need a reminder
- If the trigger seems trivial, say NO
- If Master might genuinely benefit from Kali reaching out, say YES
- If Master seems frustrated or stressed, be extra gentle and only reach out if truly helpful
- If Master seems focused, avoid interrupting unless it's important
- If Master seems tired, keep it very brief or skip entirely

Respond with EXACTLY this format:
DECISION: YES or NO
REASON: one sentence explaining why
MESSAGE: if YES, write a short natural message Kali should send (match Master's current mood — be warm, not robotic)"""

        try:
            url = f'http://{host}:11434/api/generate'
            import urllib.request
            req = urllib.request.Request(url, method='POST')
            req.add_header('Content-Type', 'application/json')
            payload = json.dumps({
                'model': model,
                'prompt': prompt,
                'stream': False,
                'options': {'num_ctx': 2048, 'temperature': 0.7}
            }).encode()

            with urllib.request.urlopen(req, payload, timeout=30) as resp:
                result = json.loads(resp.read().decode())
                response_text = result.get('response', '')

            # Parse the response
            decision = 'NO'
            reason = ''
            message = ''

            for line in response_text.split('\n'):
                line = line.strip()
                if line.upper().startswith('DECISION:'):
                    decision = 'YES' if 'YES' in line.upper() else 'NO'
                elif line.upper().startswith('REASON:'):
                    reason = line.split(':', 1)[1].strip()
                elif line.upper().startswith('MESSAGE:'):
                    message = line.split(':', 1)[1].strip()

            return {
                'decision': decision,
                'reason': reason,
                'message': message,
                'model_used': model,
                'raw_response': response_text[:500],
            }

        except Exception as e:
            self._log(f"Triage model error: {e}", 'WARN')
            # Fallback: simple rule-based triage
            return self._fallback_triage(trigger)

    def _fallback_triage(self, trigger):
        """Rule-based fallback when the triage model is unavailable."""
        t = trigger['type']

        if t == 'silence':
            mins = trigger.get('silence_minutes', 0)
            if mins > 480:  # 8+ hours
                return {
                    'decision': 'YES',
                    'reason': 'Master has been silent for over 8 hours during active time',
                    'message': "Hey Master, just checking in. Everything good? I'm here if you need anything. 💜",
                    'model_used': 'fallback_rules',
                }
            return {'decision': 'NO', 'reason': 'Silence not long enough for rule-based trigger', 'message': '', 'model_used': 'fallback_rules'}

        elif t == 'open_thread':
            return {
                'decision': 'YES',
                'reason': 'Kali asked something and Master never responded',
                'message': "Master, just following up on my earlier message — no rush, just wanted to make sure you saw it. 💜",
                'model_used': 'fallback_rules',
            }

        elif t == 'unacknowledged':
            return {
                'decision': 'YES',
                'reason': 'Important proactive message went unacknowledged',
                'message': "Hey Master, I sent you something earlier — wanted to make sure it didn't get lost. Let me know if you need anything. 💜",
                'model_used': 'fallback_rules',
            }

        return {'decision': 'NO', 'reason': 'Unknown trigger type', 'message': '', 'model_used': 'fallback_rules'}

    # ─── Action — Deliver the Message ───

    def deliver_message(self, message, trigger, triage):
        """Deliver a message to Master via the configured channel + proactive inbox."""
        method = self.settings.get('delivery_method', 'telegram')

        # Record the trigger
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_ns_triggers
                        (trigger_type, trigger_reason, context, triage_decision, triage_reasoning, action_taken, delivered)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ''', (
                    trigger['type'],
                    trigger['reason'],
                    json.dumps(trigger, default=str),
                    triage['decision'],
                    triage.get('reason', ''),
                    f'Delivered via {method}: {message[:100]}',
                ))
                conn.commit()
        except Exception:
            pass

        # Record in message budget
        try:
            from kali_personality_engine import get_engine
            get_engine().record_message(method, f'nervous_system_{trigger["type"]}', message[:200])
        except Exception:
            pass

        # Update state
        self.state['triggers_today'] = self.state.get('triggers_today', 0) + 1

        if trigger['type'] == 'silence':
            self.state['last_silence_trigger'] = datetime.now().isoformat()
        elif trigger['type'] == 'open_thread':
            self.state['last_thread_trigger'] = trigger.get('message_id')
        elif trigger['type'] == 'unacknowledged':
            if 'triggered_unack_ids' not in self.state:
                self.state['triggered_unack_ids'] = []
            self.state['triggered_unack_ids'].append(str(trigger.get('proactive_id')))
            # Keep only last 20
            self.state['triggered_unack_ids'] = self.state['triggered_unack_ids'][-20:]

        # === Write to proactive inbox (cross-session visibility) ===
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_proactive_inbox
                        (message, source, source_id, target_session)
                    VALUES (?, ?, ?, NULL)
                ''', (message, f'nervous_system_{trigger["type"]}', trigger.get('type', '')))
                conn.commit()
        except Exception:
            pass

        # Actually deliver
        if method in ('telegram', 'both'):
            self._send_telegram(message)
        if method in ('dashboard', 'both'):
            self._send_dashboard(message)

        self._log(f"✉️ Delivered [{trigger['type']}]: {message[:80]}...")

    def _send_telegram(self, message):
        """Send via Telegram using native Kali message sender (no openclaw)."""
        try:
            import subprocess
            subprocess.run([
                '/home/kali/.kali/bin/kali', 'message', 'send',
                '--channel', 'telegram',
                '--target', _kali_master_telegram_id(),
                '-m', message,
            ], timeout=15, capture_output=True)
        except Exception as e:
            self._log(f"Telegram delivery error: {e}", 'ERROR')

    def _send_dashboard(self, message):
        """Send via dashboard push."""
        try:
            if PUSH_SCRIPT.exists():
                _gw.run_command(
                    f'bash {PUSH_SCRIPT} {repr(message)}',
                    description="Dashboard push notification",
                    timeout=10
                )
        except Exception as e:
            self._log(f"Dashboard push error: {e}", 'ERROR')

    # ─── Main Check Cycle ───

    def run_cycle(self):
        """Run one complete check cycle."""
        self._reload_settings()

        if not self.settings.get('enabled', True):
            return 0

        # === Unified Memory Sync — runs every cycle ===
        # Syncs Telegram/email/all channel messages into shared SQLite memory
        try:
            _gw.run_command(
                f'python3 {WORKSPACE / "memory_system" / "unified_memory_sync.py"}',
                description="Memory sync: unified channels",
                timeout=10
            )
        except Exception as e:
            self._log(f"Memory sync error (non-fatal): {e}", 'WARN')

        if not self._can_trigger():
            return 0

        # Run emotional tone analysis each cycle
        try:
            from kali_emotional_awareness import get_emotional_awareness
            ea = get_emotional_awareness()
            ea.analyze(use_model=True)
        except Exception as e:
            self._log(f"Emotional awareness error (non-fatal): {e}", 'WARN')

        triggers_fired = 0

        # Check each detection method
        checks = [
            ('silence', self.check_silence),
            ('open_thread', self.check_open_threads),
            ('unacknowledged', self.check_unacknowledged),
            ('momentum', self.check_momentum),
        ]

        for name, check_fn in checks:
            try:
                trigger = check_fn()
                if trigger is None:
                    continue

                self._log(f"🔔 Trigger detected: {name} — {trigger['reason']}")

                # Triage with small model
                triage = self.triage_trigger(trigger)
                self._log(f"   Triage: {triage['decision']} — {triage.get('reason', '')}")

                if triage['decision'] == 'YES' and triage.get('message'):
                    if self._can_trigger():  # Re-check after potential delivery
                        self.deliver_message(triage['message'], trigger, triage)
                        triggers_fired += 1
                else:
                    # Record the suppressed trigger
                    try:
                        with sqlite3.connect(str(MEMORY_DB)) as conn:
                            conn.execute('''
                                INSERT INTO kali_ns_triggers
                                    (trigger_type, trigger_reason, context, triage_decision, triage_reasoning, action_taken, delivered)
                                VALUES (?, ?, ?, ?, ?, 'suppressed', 0)
                            ''', (
                                trigger['type'],
                                trigger['reason'],
                                json.dumps(trigger, default=str),
                                triage['decision'],
                                triage.get('reason', ''),
                            ))
                            conn.commit()
                    except Exception:
                        pass

            except Exception as e:
                self._log(f"Error in {name} check: {e}", 'ERROR')

        self._save_state()
        return triggers_fired

    # ─── Status & Diagnostics ───

    def get_status(self):
        """Get current nervous system status."""
        self._reload_settings()
        last_master = self._get_last_master_message()
        last_kali = self._get_last_kali_message()

        silence_mins = None
        if last_master:
            silence_mins = self._minutes_since(last_master['timestamp'])

        # Get today's triggers
        today_triggers = []
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                today_triggers = conn.execute('''
                    SELECT trigger_type, trigger_reason, triage_decision, action_taken, timestamp
                    FROM kali_ns_triggers
                    WHERE date(timestamp) = date('now', 'localtime')
                    ORDER BY timestamp DESC
                ''').fetchall()
        except Exception:
            pass

        return {
            'enabled': self.settings.get('enabled', True),
            'quiet_hours': self._is_quiet_hours(),
            'silence_minutes': round(silence_mins, 1) if silence_mins else None,
            'silence_threshold': self.settings.get('silence_threshold', 240),
            'triggers_today': self.state.get('triggers_today', 0),
            'max_triggers': self.settings.get('max_triggers_per_day', 5),
            'triage_model': self.settings.get('triage_model', 'dolphin-phi'),
            'triage_source': self.settings.get('triage_source', 'local'),
            'last_master_message': last_master['timestamp'] if last_master else None,
            'last_kali_message': last_kali['timestamp'] if last_kali else None,
            'today_triggers': [
                {
                    'type': t['trigger_type'],
                    'reason': t['trigger_reason'],
                    'decision': t['triage_decision'],
                    'action': t['action_taken'],
                    'time': t['timestamp'],
                }
                for t in today_triggers
            ],
            'settings': self.settings,
        }

    def get_recent_triggers(self, limit=20):
        """Get recent trigger history."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.row_factory = sqlite3.Row
                rows = conn.execute('''
                    SELECT * FROM kali_ns_triggers
                    ORDER BY timestamp DESC
                    LIMIT ?
                ''', (limit,)).fetchall()
                return [dict(r) for r in rows]
        except Exception:
            return []

    # ─── Daemon Loop ───

    def run_once(self):
        """Run a single check cycle."""
        return self.run_cycle()

    def run_daemon(self):
        """Run continuously."""
        interval = self.settings.get('check_interval', 60)
        self._log(f"🧬 Nervous System starting (interval: {interval}s)")
        self._log(f"   Triage model: {self.settings.get('triage_model')} on {self.settings.get('triage_source')}")
        self._log(f"   Silence threshold: {self.settings.get('silence_threshold')}min")
        self._log(f"   Max triggers/day: {self.settings.get('max_triggers_per_day')}")

        try:
            while self.running:
                self.run_cycle()
                # Re-read interval in case it changed
                interval = self.settings.get('check_interval', 60)
                time.sleep(interval)
        except KeyboardInterrupt:
            self._log("Nervous System shutting down.")
            self._save_state()


# ─── Singleton ───
_ns = None

def get_nervous_system():
    global _ns
    if _ns is None:
        _ns = NervousSystem()
    return _ns


# ─── CLI ───

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description='Kali Nervous System — Sensory Layer')
    parser.add_argument('--once', action='store_true', help='Run one check cycle and exit')
    parser.add_argument('--status', action='store_true', help='Show current status')
    parser.add_argument('--triggers', action='store_true', help='Show recent triggers')
    args = parser.parse_args()

    ns = NervousSystem()

    if args.status:
        status = ns.get_status()
        print(json.dumps(status, indent=2, default=str))
    elif args.triggers:
        triggers = ns.get_recent_triggers()
        for t in triggers:
            print(f"[{t.get('timestamp')}] {t.get('trigger_type'):15s} | "
                  f"{t.get('triage_decision'):3s} | {t.get('trigger_reason')}")
    elif args.once:
        fired = ns.run_once()
        print(f"Triggers fired: {fired}")
    else:
        ns.run_daemon()
