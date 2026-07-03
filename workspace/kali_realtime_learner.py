#!/usr/bin/env python3
"""
KALI REAL-TIME BEHAVIORAL LEARNER
Watches the messages table for new entries and triggers learning immediately.

Runs as a lightweight daemon alongside the alive daemon.
Every 30 seconds, checks for new messages since last check.
When new user messages arrive, updates:
  - Activity schedule (timestamp patterns)
  - Master context (active/away tracking)
  - Engagement scoring (did Master respond to Kali's last message?)

This is the "live learning" piece that makes Kali learn during conversations,
not just at 2 AM nightly or Sundays weekly.

Usage:
    python3 kali_realtime_learner.py          # Run as daemon
    python3 kali_realtime_learner.py --once   # Run one check and exit
"""

import sys
import json
import sqlite3
import time
import argparse
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
STATE_FILE = WORKSPACE / '.realtime_learner_state.json'
LOG_FILE = WORKSPACE / 'kali_realtime_learner.log'

sys.path.insert(0, str(WORKSPACE))
from kali_tool_gateway import ToolGateway
_gw = ToolGateway(source='realtime-learner')

class RealtimeLearner:
    """Watches messages table and triggers learning on new entries."""

    def __init__(self):
        self.last_message_id = self._load_state()
        self.running = True

    def _log(self, msg):
        line = f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] {msg}"
        print(line)
        try:
            with open(LOG_FILE, 'a') as f:
                f.write(line + '\n')
            # Keep log under 5MB
            if LOG_FILE.stat().st_size > 5 * 1024 * 1024:
                lines = LOG_FILE.read_text().split('\n')
                LOG_FILE.write_text('\n'.join(lines[-1000:]))
        except Exception:
            pass

    def _load_state(self):
        """Load last processed message ID."""
        try:
            if STATE_FILE.exists():
                data = json.loads(STATE_FILE.read_text())
                return data.get('last_message_id', 0)
        except Exception:
            pass
        return 0

    def _save_state(self):
        """Save last processed message ID."""
        try:
            STATE_FILE.write_text(json.dumps({
                'last_message_id': self.last_message_id,
                'last_check': datetime.now().isoformat()
            }))
        except Exception:
            pass

    def check_new_messages(self):
        """Check for new messages since last check and learn from them."""
        try:
            conn = sqlite3.connect(str(MEMORY_DB))
            conn.row_factory = sqlite3.Row

            # Get new messages since last check
            new_messages = conn.execute('''
                SELECT id, role, content, timestamp, session_id
                FROM messages
                WHERE id > ?
                ORDER BY id ASC
            ''', (self.last_message_id,)).fetchall()

            if not new_messages:
                conn.close()
                return 0

            user_messages = [m for m in new_messages if m['role'] == 'user']
            assistant_messages = [m for m in new_messages if m['role'] == 'assistant']

            learned_count = 0

            for msg in user_messages:
                learned_count += self._learn_from_user_message(conn, msg)

            # Check engagement: did Master respond to Kali's recent proactive messages?
            if user_messages:
                learned_count += self._check_engagement(conn, user_messages)

            # Update last processed ID
            self.last_message_id = new_messages[-1]['id']
            self._save_state()

            conn.close()

            if learned_count > 0:
                self._log(f"Processed {len(new_messages)} new messages, "
                          f"learned {learned_count} things "
                          f"({len(user_messages)} user, {len(assistant_messages)} assistant)")

            return learned_count

        except Exception as e:
            self._log(f"Error checking messages: {e}")
            return 0

    def _learn_from_user_message(self, conn, msg):
        """Learn from a single user message in real-time."""
        learned = 0
        now = datetime.now()
        content = msg['content'] or ''
        timestamp = msg['timestamp']

        # 1. Update activity schedule (lightweight — just increment the slot)
        try:
            ts = datetime.fromisoformat(timestamp)
            dow = int(ts.strftime('%w'))
            hour = ts.hour

            conn.execute('''
                INSERT INTO kali_activity_schedule (day_of_week, hour, avg_messages, active_probability, sample_count, last_updated)
                VALUES (?, ?, 1, 0.5, 1, ?)
                ON CONFLICT(day_of_week, hour) DO UPDATE SET
                    avg_messages = avg_messages + 1,
                    sample_count = sample_count + 1,
                    last_updated = ?
            ''', (dow, hour, now.isoformat(), now.isoformat()))
            conn.commit()
            learned += 1
        except Exception:
            pass

        # 2. Record master context event
        try:
            conn.execute('''
                INSERT INTO kali_master_context (event_type, detail)
                VALUES ('message_received', ?)
            ''', (content[:200],))
            conn.commit()
        except Exception:
            pass

        # 3. Quick message length tracking (no LLM needed)
        msg_len = len(content)
        try:
            if msg_len > 5:  # Skip trivial messages
                length_cat = 'brief' if msg_len < 50 else 'moderate' if msg_len < 200 else 'detailed'
                # Update running average in learned behaviors
                existing = conn.execute('''
                    SELECT id, behavior_value, evidence_count FROM kali_learned_behaviors
                    WHERE category = 'style' AND behavior_key = 'realtime_msg_length'
                ''').fetchone()

                if existing:
                    old_count = existing['evidence_count']
                    # Running average of category
                    conn.execute('''
                        UPDATE kali_learned_behaviors
                        SET behavior_value = ?, evidence_count = ?, last_observed = ?,
                            confidence = MIN(0.9, confidence + 0.02)
                        WHERE id = ?
                    ''', (length_cat, old_count + 1, now.isoformat(), existing['id']))
                else:
                    conn.execute('''
                        INSERT INTO kali_learned_behaviors
                            (category, behavior_key, behavior_value, confidence,
                             evidence_count, first_observed, last_observed, last_analysis, source)
                        VALUES ('style', 'realtime_msg_length', ?, 0.3, 1, ?, ?, ?, 'realtime')
                    ''', (length_cat, now.isoformat(), now.isoformat(), now.isoformat()))
                conn.commit()
                learned += 1
        except Exception:
            pass

        # 4. Track time-of-day preference
        try:
            hour = datetime.fromisoformat(timestamp).hour
            if 5 <= hour < 12:
                period = 'morning'
            elif 12 <= hour < 17:
                period = 'afternoon'
            elif 17 <= hour < 22:
                period = 'evening'
            else:
                period = 'night'

            existing = conn.execute('''
                SELECT id, behavior_value, evidence_count FROM kali_learned_behaviors
                WHERE category = 'schedule' AND behavior_key = 'preferred_period'
            ''').fetchone()

            if existing:
                # Track which period has most messages
                conn.execute('''
                    UPDATE kali_learned_behaviors
                    SET behavior_value = ?, evidence_count = evidence_count + 1,
                        last_observed = ?, confidence = MIN(0.9, confidence + 0.01)
                    WHERE id = ?
                ''', (period, now.isoformat(), existing['id']))
            else:
                conn.execute('''
                    INSERT INTO kali_learned_behaviors
                        (category, behavior_key, behavior_value, confidence,
                         evidence_count, first_observed, last_observed, last_analysis, source)
                    VALUES ('schedule', 'preferred_period', ?, 0.3, 1, ?, ?, ?, 'realtime')
                ''', (period, now.isoformat(), now.isoformat(), now.isoformat()))
            conn.commit()
            learned += 1
        except Exception:
            pass

        return learned

    def _check_engagement(self, conn, user_messages):
        """Check if any of Master's new messages are responses to Kali's proactive messages."""
        learned = 0

        for msg in user_messages:
            msg_time = msg['timestamp']

            # Find Kali's most recent proactive message before this user message
            kali_msg = conn.execute('''
                SELECT id, timestamp, message_type, message_preview
                FROM kali_message_budget
                WHERE timestamp < ? AND bypassed_budget = 0
                ORDER BY timestamp DESC
                LIMIT 1
            ''', (msg_time,)).fetchone()

            if not kali_msg:
                continue

            # Check if this user message is within 2 hours of Kali's message
            try:
                kali_time = datetime.fromisoformat(kali_msg['timestamp'])
                user_time = datetime.fromisoformat(msg_time)
                delta = (user_time - kali_time).total_seconds() / 60

                if delta > 120:  # More than 2 hours — probably not a response
                    continue

                # Score the engagement
                content = msg['content'] or ''
                time_score = max(0, 1.0 - (delta / 120))
                length_score = min(1.0, len(content) / 200)
                engagement = round(time_score * 0.6 + length_score * 0.4, 3)

                sentiment = 'positive' if len(content) > 20 else 'neutral'

                # Record engagement score
                conn.execute('''
                    INSERT INTO kali_engagement_scores
                        (message_id, message_type, sent_at, response_received,
                         response_time_minutes, response_sentiment, response_length,
                         engagement_score)
                    VALUES (?, ?, ?, 1, ?, ?, ?, ?)
                ''', (kali_msg['id'], kali_msg['message_type'], kali_msg['timestamp'],
                      round(delta, 1), sentiment, len(content), engagement))
                conn.commit()
                learned += 1

                self._log(f"Engagement scored: {kali_msg['message_type']} → "
                          f"{engagement:.2f} (response in {delta:.0f}min)")
            except Exception:
                pass

        return learned

    def recalculate_activity_probabilities(self):
        """Recalculate activity probabilities after new data."""
        try:
            conn = sqlite3.connect(str(MEMORY_DB))
            conn.row_factory = sqlite3.Row

            # Find max sample count for normalization
            row = conn.execute('''
                SELECT MAX(sample_count) as max_count FROM kali_activity_schedule
            ''').fetchone()

            max_count = row['max_count'] if row and row['max_count'] else 1

            # Update probabilities
            conn.execute('''
                UPDATE kali_activity_schedule
                SET active_probability = ROUND(CAST(sample_count AS REAL) / ?, 3)
            ''', (max_count,))
            conn.commit()
            conn.close()
        except Exception as e:
            self._log(f"Error recalculating probabilities: {e}")

    def run_once(self):
        """Run a single check cycle."""
        learned = self.check_new_messages()
        if learned > 0:
            self.recalculate_activity_probabilities()
        return learned

    def run_daemon(self, interval=30):
        """Run continuously, checking every interval seconds."""
        _gw.log("Real-time learner daemon starting")
        self._log("🧠 Real-time learner starting...")
        self._log(f"   Watching: {MEMORY_DB}")
        self._log(f"   Interval: {interval}s")
        self._log(f"   Last message ID: {self.last_message_id}")

        cycle = 0
        try:
            while self.running:
                learned = self.run_once()
                cycle += 1

                # Recalculate probabilities every 10 cycles (~5 min)
                if cycle % 10 == 0:
                    self.recalculate_activity_probabilities()

                time.sleep(interval)
        except KeyboardInterrupt:
            self._log("Shutting down real-time learner.")
            self._save_state()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description='Kali Real-Time Behavioral Learner')
    parser.add_argument('--once', action='store_true', help='Run one check and exit')
    parser.add_argument('--interval', type=int, default=30, help='Check interval in seconds (default: 30)')
    args = parser.parse_args()

    learner = RealtimeLearner()

    if args.once:
        learned = learner.run_once()
        print(f"Learned {learned} things from new messages.")
    else:
        learner.run_daemon(interval=args.interval)
