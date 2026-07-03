#!/usr/bin/env python3
"""
KALI PERSONALITY ENGINE
Central module for personality-aware behavior.

Provides:
- Settings loading from dashboard settings.json
- Quiet hours enforcement
- Message budget tracking & enforcement
- Context state machine (Master's likely state)
- Initiative scoring (should Kali act now?)
- Prompt generation for autonomous agent turns

All autonomous systems import this instead of rolling their own logic.

Author: Andromiks (https://github.com/Andromiks)
Project: Kali — https://github.com/Andromiks/kali
"""

import json
import sqlite3
import time
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
SETTINGS_FILE = WORKSPACE / 'dashboard' / 'settings.json'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
LEARNING_DB = WORKSPACE / 'kali_learning.db'
PERSONALITY_CONFIG = WORKSPACE / 'PERSONALITY_CONFIG.md'

# ─── Defaults (mirror settings.php) ───

PERSONALITY_DEFAULTS = {
    'warmth': 7, 'humor': 5, 'directness': 8, 'curiosity': 7,
    'formality': 4, 'confidence': 7, 'emotional_depth': 6, 'protectiveness': 9
}

BEHAVIOR_DEFAULTS = {
    'autonomy_level': 6,
    'proactiveness': 6,
    'message_budget': 5,
    'detail_level': 6,
    'quiet_hours': {'enabled': True, 'start': '23:00', 'end': '07:00'},
    'preferred_channel': 'telegram',
    'pinned_model': {'model': '', 'source': '', 'fallback_enabled': True},
    'obedience_mode': True
}


class PersonalityEngine:
    """Central personality and behavior engine for Kali."""

    def __init__(self):
        self._settings_cache = None
        self._cache_time = 0
        self._ensure_tables()

    # ─── Settings ───

    def _load_settings(self):
        """Load settings with 30s cache."""
        now = time.time()
        if self._settings_cache and (now - self._cache_time) < 30:
            return self._settings_cache
        try:
            if SETTINGS_FILE.exists():
                self._settings_cache = json.loads(SETTINGS_FILE.read_text())
            else:
                self._settings_cache = {}
        except (json.JSONDecodeError, OSError):
            self._settings_cache = {}
        self._cache_time = now
        return self._settings_cache

    @property
    def personality(self):
        s = self._load_settings()
        return {**PERSONALITY_DEFAULTS, **(s.get('personality') or {})}

    @property
    def behavior(self):
        s = self._load_settings()
        saved = s.get('behavior') or {}
        merged = {**BEHAVIOR_DEFAULTS, **saved}
        # Deep-merge nested dicts
        for key in ('quiet_hours', 'pinned_model'):
            merged[key] = {**BEHAVIOR_DEFAULTS[key], **(saved.get(key) or {})}
        return merged

    # ─── Database ───

    def _ensure_tables(self):
        """Create message budget and context tracking tables."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.executescript('''
                    CREATE TABLE IF NOT EXISTS kali_message_budget (
                        id INTEGER PRIMARY KEY,
                        timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                        channel TEXT,
                        message_type TEXT,
                        message_preview TEXT,
                        bypassed_budget INTEGER DEFAULT 0
                    );

                    CREATE TABLE IF NOT EXISTS kali_master_context (
                        id INTEGER PRIMARY KEY,
                        timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                        event_type TEXT,
                        detail TEXT
                    );

                    CREATE TABLE IF NOT EXISTS kali_self_journal (
                        id INTEGER PRIMARY KEY,
                        timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                        entry_type TEXT,
                        content TEXT,
                        model_used TEXT
                    );

                    CREATE INDEX IF NOT EXISTS idx_budget_ts
                        ON kali_message_budget(timestamp);
                    CREATE INDEX IF NOT EXISTS idx_context_ts
                        ON kali_master_context(timestamp);
                    CREATE INDEX IF NOT EXISTS idx_journal_ts
                        ON kali_self_journal(timestamp);
                ''')
        except Exception:
            pass  # DB might be locked; tables will be created next time

    # ─── Feature Flags ───

    def check_feature_flag(self, flag_name: str, default: bool = True) -> bool:
        """Check if a feature is enabled. Returns default if flag not found.
        Usage: if not engine.check_feature_flag('nervous_system'): return
        """
        settings = self._load_settings()
        return bool(settings.get('feature_toggles', {}).get(flag_name, default))

    # ─── Quiet Hours ───

    def is_quiet_hours(self):
        """Check if current time falls within quiet hours."""
        qh = self.behavior['quiet_hours']
        if not qh.get('enabled', True):
            return False

        now = datetime.now()
        try:
            start_h, start_m = map(int, qh['start'].split(':'))
            end_h, end_m = map(int, qh['end'].split(':'))
        except (ValueError, KeyError):
            return False

        start_minutes = start_h * 60 + start_m
        end_minutes = end_h * 60 + end_m
        now_minutes = now.hour * 60 + now.minute

        if start_minutes <= end_minutes:
            # Same-day range (e.g., 09:00 - 17:00)
            return start_minutes <= now_minutes < end_minutes
        else:
            # Overnight range (e.g., 23:00 - 07:00)
            return now_minutes >= start_minutes or now_minutes < end_minutes

    # ─── Message Budget ───

    def _messages_sent_today(self):
        """Count proactive messages sent today (excluding alerts)."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                row = conn.execute('''
                    SELECT COUNT(*) FROM kali_message_budget
                    WHERE date(timestamp) = date('now', 'localtime')
                      AND bypassed_budget = 0
                ''').fetchone()
                return row[0] if row else 0
        except Exception:
            return 0

    def budget_remaining(self):
        """How many proactive messages Kali can still send today."""
        limit = self.behavior.get('message_budget', 5)
        sent = self._messages_sent_today()
        return max(0, limit - sent)

    def can_send_proactive(self):
        """Can Kali send a proactive (non-alert) message right now?"""
        if self.is_quiet_hours():
            return False
        return self.budget_remaining() > 0

    def record_message(self, channel, message_type, preview='', is_alert=False):
        """Record a sent message for budget tracking.

        Args:
            channel: 'telegram', 'dashboard', etc.
            message_type: 'morning_briefing', 'check_in', 'research', 'alert', etc.
            preview: First ~100 chars of the message.
            is_alert: If True, doesn't count against budget.
        """
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_message_budget
                        (channel, message_type, message_preview, bypassed_budget)
                    VALUES (?, ?, ?, ?)
                ''', (channel, message_type, preview[:200], 1 if is_alert else 0))
                conn.commit()
        except Exception:
            pass

    # ─── Context State Machine ───

    def record_master_event(self, event_type, detail=''):
        """Record a Master interaction event for context tracking.

        event_type: 'message_received', 'message_sent', 'login', 'command', etc.
        """
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_master_context (event_type, detail)
                    VALUES (?, ?)
                ''', (event_type, detail[:500]))
                conn.commit()
        except Exception:
            pass

    def get_master_state(self):
        """Estimate Master's current state based on context signals.

        Returns dict with:
            likely_state: 'sleeping' | 'active' | 'away' | 'unknown'
            last_seen_minutes: minutes since last interaction
            today_message_count: how many messages Master sent today
            time_context: 'morning' | 'afternoon' | 'evening' | 'night'
        """
        now = datetime.now()
        hour = now.hour

        # Time context
        if 5 <= hour < 12:
            time_ctx = 'morning'
        elif 12 <= hour < 17:
            time_ctx = 'afternoon'
        elif 17 <= hour < 22:
            time_ctx = 'evening'
        else:
            time_ctx = 'night'

        # Last interaction
        last_seen_minutes = None
        today_count = 0
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                # Check master_context table
                row = conn.execute('''
                    SELECT MAX(timestamp) FROM kali_master_context
                    WHERE event_type IN ('message_received', 'login', 'command')
                ''').fetchone()
                if row and row[0]:
                    last_ts = datetime.fromisoformat(row[0])
                    last_seen_minutes = (now - last_ts).total_seconds() / 60

                # Also check messages table for Telegram/chat messages from Master
                row2 = conn.execute('''
                    SELECT MAX(timestamp) FROM messages
                    WHERE role = 'user'
                ''').fetchone()
                if row2 and row2[0]:
                    try:
                        last_msg_ts = datetime.fromisoformat(row2[0])
                        msg_minutes = (now - last_msg_ts).total_seconds() / 60
                        if last_seen_minutes is None or msg_minutes < last_seen_minutes:
                            last_seen_minutes = msg_minutes
                    except (ValueError, TypeError):
                        pass

                # Today's message count
                row3 = conn.execute('''
                    SELECT COUNT(*) FROM messages
                    WHERE role = 'user'
                      AND date(timestamp) = date('now', 'localtime')
                ''').fetchone()
                today_count = row3[0] if row3 else 0
        except Exception:
            pass

        # Estimate state
        if last_seen_minutes is None:
            likely_state = 'unknown'
        elif last_seen_minutes < 10:
            likely_state = 'active'
        elif last_seen_minutes < 120:
            likely_state = 'away'
        elif self.is_quiet_hours() or time_ctx == 'night':
            likely_state = 'sleeping'
        else:
            likely_state = 'away'

        return {
            'likely_state': likely_state,
            'last_seen_minutes': round(last_seen_minutes, 1) if last_seen_minutes else None,
            'today_message_count': today_count,
            'time_context': time_ctx
        }

    # ─── Initiative Scoring ───

    def should_initiate(self, action_type='general'):
        """Decide if Kali should take initiative right now.

        Considers: quiet hours, budget, proactiveness setting, master state.

        Returns:
            (bool, str) — (should_act, reason)
        """
        # Hard blocks
        if self.is_quiet_hours():
            if action_type != 'alert':
                return False, 'quiet_hours'

        if action_type != 'alert' and self.budget_remaining() <= 0:
            return False, 'budget_exhausted'

        proactiveness = self.behavior.get('proactiveness', 6)

        # Low proactiveness = only respond when spoken to
        if proactiveness <= 3 and action_type not in ('alert', 'response'):
            return False, 'low_proactiveness'

        master = self.get_master_state()

        # Don't bother Master if he's sleeping (unless alert)
        if master['likely_state'] == 'sleeping' and action_type != 'alert':
            return False, 'master_sleeping'

        # Medium proactiveness = morning briefing + check-ins
        if proactiveness <= 6:
            allowed = ('alert', 'response', 'morning_briefing', 'check_in')
            if action_type not in allowed:
                return False, 'medium_proactiveness'

        # Check learned behavioral patterns (soft block — only for non-critical)
        if action_type not in ('alert', 'response', 'morning_briefing'):
            learned_ok, learned_reason = self._should_initiate_learned(action_type)
            if not learned_ok:
                return False, learned_reason

        # High proactiveness = everything goes
        return True, 'approved'

    def _should_initiate_learned(self, action_type):
        """Additional checks using learned behavioral patterns."""
        # Check learned activity schedule
        activity = self.get_activity_probability()
        if activity < 0.15 and action_type not in ('alert', 'response'):
            return False, 'master_unlikely_active'

        # Check engagement history for this message type
        engagement = self.get_engagement_for_type(action_type)
        if engagement is not None and engagement < 0.15:
            return False, 'low_engagement_history'

        return True, 'approved'

    # ─── Confirmation Tiers ───

    def get_confirmation_tier(self, action_description):
        """Determine what confirmation level an action needs.

        Based on autonomy_level setting.

        Returns:
            1 = just do it (no confirmation needed)
            2 = do it, tell Master after
            3 = ask Master first
        """
        autonomy = self.behavior.get('autonomy_level', 6)
        desc = action_description.lower()

        # Tier 1 actions (always auto at any autonomy level)
        tier1_keywords = [
            'backup', 'git commit', 'log cleanup', 'monitoring',
            'heartbeat', 'health check', 'auto-commit', 'scan'
        ]
        if any(kw in desc for kw in tier1_keywords):
            return 1

        # Tier 3 actions (always ask, regardless of autonomy)
        tier3_keywords = [
            'install', 'delete', 'remove', 'modify code', 'system config',
            'restart service', 'external', 'email', 'irreversible',
            'password', 'credential', 'permission'
        ]
        if any(kw in desc for kw in tier3_keywords):
            return 3

        # Everything else depends on autonomy level
        if autonomy <= 3:
            return 3  # Ask for everything
        elif autonomy <= 6:
            return 2  # Do it, report after
        else:
            return 1  # Just do it

    # ─── Self-Reflection Journal ───

    def write_journal_entry(self, entry_type, content, model_used=''):
        """Write a self-reflection journal entry.

        entry_type: 'daily_reflection', 'learning', 'improvement', 'observation'
        """
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                conn.execute('''
                    INSERT INTO kali_self_journal (entry_type, content, model_used)
                    VALUES (?, ?, ?)
                ''', (entry_type, content, model_used))
                conn.commit()
        except Exception:
            pass

    def get_recent_journal(self, days=7, limit=20):
        """Get recent journal entries."""
        try:
            with sqlite3.connect(str(MEMORY_DB)) as conn:
                rows = conn.execute('''
                    SELECT timestamp, entry_type, content, model_used
                    FROM kali_self_journal
                    WHERE timestamp > datetime('now', ?, 'localtime')
                    ORDER BY timestamp DESC
                    LIMIT ?
                ''', (f'-{days} days', limit)).fetchall()
                return [
                    {'timestamp': r[0], 'type': r[1], 'content': r[2], 'model': r[3]}
                    for r in rows
                ]
        except Exception:
            return []

    # ─── Behavioral Learning Integration ───

    def get_learned_insights(self):
        """Get learned behavioral insights for injection into cron prompts."""
        try:
            from kali_behavioral_learning import get_learner
            return get_learner().get_learned_insights()
        except Exception:
            return ""

    def get_activity_probability(self):
        """Get probability Master is active right now (from learned schedule)."""
        try:
            from kali_behavioral_learning import get_learner
            return get_learner().get_activity_probability()
        except Exception:
            return 0.3

    def get_engagement_for_type(self, message_type):
        """Get average engagement for a message type (from learned patterns)."""
        try:
            from kali_behavioral_learning import get_learner
            return get_learner().get_engagement_for_type(message_type)
        except Exception:
            return None

    # ─── Status Summary ───

    def get_status(self):
        """Full status summary for debugging / dashboard."""
        return {
            'personality': self.personality,
            'behavior': self.behavior,
            'quiet_hours_active': self.is_quiet_hours(),
            'budget_remaining': self.budget_remaining(),
            'budget_limit': self.behavior.get('message_budget', 5),
            'master_state': self.get_master_state(),
            'can_send_proactive': self.can_send_proactive(),
            'learned_insights': self.get_learned_insights(),
            'activity_probability': self.get_activity_probability()
        }


# ─── Singleton for easy import ───
_engine = None

def get_engine():
    """Get or create the singleton PersonalityEngine."""
    global _engine
    if _engine is None:
        _engine = PersonalityEngine()
    return _engine
