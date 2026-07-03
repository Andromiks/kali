#!/usr/bin/env python3
"""
KALI BEHAVIORAL LEARNING SYSTEM — Phase 3
Replaces regex-based learning with LLM-powered behavioral analysis.

Analyzes conversation history to learn:
- Master's activity schedule (when he's active)
- Communication style (brief vs detailed, formal vs casual)
- Topic interests (what gets engagement)
- Engagement patterns (which message types get responses)
- Response preferences (what works, what doesn't)

Usage:
    python3 kali_behavioral_learning.py --nightly   # Fast analysis (timestamps + engagement)
    python3 kali_behavioral_learning.py --weekly    # Deep LLM analysis (style + topics)
    python3 kali_behavioral_learning.py --bootstrap # Initial analysis on all existing data
    python3 kali_behavioral_learning.py --status    # Show current learned behaviors
"""

import json
import sqlite3
import subprocess
import sys
import argparse
from pathlib import Path
from datetime import datetime, timedelta
from collections import defaultdict

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
LEARNING_DB = WORKSPACE / 'kali_learning.db'
SETTINGS_FILE = WORKSPACE / 'dashboard' / 'settings.json'

sys.path.insert(0, str(WORKSPACE))
from kali_tool_gateway import ToolGateway
_gw = ToolGateway(source='behavioral-learning')

class BehavioralLearning:
    """Core behavioral learning engine for Kali."""

    def __init__(self):
        self._conn = None

    def _db(self):
        """Get a connection to the memory database."""
        if self._conn is None:
            self._conn = sqlite3.connect(str(MEMORY_DB))
            self._conn.row_factory = sqlite3.Row
        return self._conn

    def close(self):
        if self._conn:
            self._conn.close()
            self._conn = None

    # ─────────────────────────────────────────────
    # STEP 2: Activity Schedule Analysis (no LLM)
    # ─────────────────────────────────────────────

    def analyze_activity_schedule(self):
        """Build Master's activity heatmap from message timestamps.
        Pure Python — no LLM needed. Counts messages per hour per day-of-week.
        """
        conn = self._db()
        rows = conn.execute('''
            SELECT
                CAST(strftime('%w', timestamp) AS INTEGER) as dow,
                CAST(strftime('%H', timestamp) AS INTEGER) as hour,
                COUNT(*) as cnt
            FROM messages
            WHERE role = 'user'
            GROUP BY dow, hour
        ''').fetchall()

        if not rows:
            return {'status': 'no_data', 'message': 'No user messages found'}

        # Find the max count for normalization
        max_count = max(r['cnt'] for r in rows)
        if max_count == 0:
            max_count = 1

        updated = 0
        now = datetime.now().isoformat()
        for row in rows:
            probability = round(row['cnt'] / max_count, 3)
            conn.execute('''
                INSERT INTO kali_activity_schedule (day_of_week, hour, avg_messages, active_probability, sample_count, last_updated)
                VALUES (?, ?, ?, ?, ?, ?)
                ON CONFLICT(day_of_week, hour) DO UPDATE SET
                    avg_messages = ?,
                    active_probability = ?,
                    sample_count = sample_count + ?,
                    last_updated = ?
            ''', (row['dow'], row['hour'], row['cnt'], probability, row['cnt'], now,
                  row['cnt'], probability, row['cnt'], now))
            updated += 1
        conn.commit()

        # Store as learned behavior
        peak_hours = sorted(rows, key=lambda r: r['cnt'], reverse=True)[:3]
        peak_desc = ', '.join(f"{r['hour']}:00 ({r['cnt']} msgs)" for r in peak_hours)
        self._upsert_behavior(
            'schedule', 'peak_active_hours', peak_desc,
            confidence=min(0.9, 0.3 + len(rows) * 0.05),
            source='timestamp_analysis',
            evidence_count=sum(r['cnt'] for r in rows)
        )

        return {'status': 'ok', 'slots_updated': updated, 'peak_hours': peak_desc}

    # ─────────────────────────────────────────────
    # Engagement Pattern Analysis (no LLM)
    # ─────────────────────────────────────────────

    def analyze_engagement_patterns(self):
        """Track which of Kali's messages get responses from Master.
        Correlates kali_message_budget entries with subsequent user messages.
        """
        conn = self._db()

        # Get Kali's proactive messages from today
        kali_messages = conn.execute('''
            SELECT id, timestamp, message_type, message_preview
            FROM kali_message_budget
            WHERE date(timestamp) >= date('now', '-1 day', 'localtime')
              AND bypassed_budget = 0
            ORDER BY timestamp
        ''').fetchall()

        if not kali_messages:
            return {'status': 'no_messages', 'scored': 0}

        scored = 0
        for msg in kali_messages:
            sent_time = msg['timestamp']
            msg_type = msg['message_type'] or 'unknown'

            # Look for Master's response within 2 hours after this message
            response = conn.execute('''
                SELECT content, timestamp
                FROM messages
                WHERE role = 'user'
                  AND timestamp > ?
                  AND timestamp < datetime(?, '+2 hours')
                ORDER BY timestamp ASC
                LIMIT 1
            ''', (sent_time, sent_time)).fetchone()

            if response:
                resp_time = datetime.fromisoformat(response['timestamp'])
                send_time = datetime.fromisoformat(sent_time)
                delta_minutes = (resp_time - send_time).total_seconds() / 60
                resp_len = len(response['content'] or '')

                # Score: fast response + long reply = high engagement
                time_score = max(0, 1.0 - (delta_minutes / 120))  # 0-1, decays over 2h
                length_score = min(1.0, resp_len / 200)  # normalize to ~200 chars
                engagement = round((time_score * 0.6 + length_score * 0.4), 3)
                sentiment = 'positive' if resp_len > 20 else 'neutral'
            else:
                delta_minutes = None
                resp_len = 0
                engagement = 0.0
                sentiment = 'none'

            # Insert engagement score
            conn.execute('''
                INSERT INTO kali_engagement_scores
                    (message_id, message_type, sent_at, response_received,
                     response_time_minutes, response_sentiment, response_length, engagement_score)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ''', (msg['id'], msg_type, sent_time,
                  1 if response else 0, delta_minutes, sentiment, resp_len, engagement))
            scored += 1

        conn.commit()

        # Aggregate by message type and store as learned behavior
        type_scores = conn.execute('''
            SELECT message_type, AVG(engagement_score) as avg_score, COUNT(*) as cnt
            FROM kali_engagement_scores
            GROUP BY message_type
            HAVING cnt >= 2
            ORDER BY avg_score DESC
        ''').fetchall()

        for ts in type_scores:
            self._upsert_behavior(
                'response_pattern',
                f'engagement_{ts["message_type"]}',
                f'avg engagement: {ts["avg_score"]:.2f} over {ts["cnt"]} messages',
                confidence=min(0.85, 0.3 + ts['cnt'] * 0.1),
                source='engagement_tracking',
                evidence_count=ts['cnt']
            )

        return {'status': 'ok', 'scored': scored, 'type_aggregates': len(type_scores)}

    # ─────────────────────────────────────────────
    # STEP 3: LLM-Powered Analysis
    # ─────────────────────────────────────────────

    def _call_llm(self, prompt, thinking='medium'):
        """Send a prompt to the LLM via native kali_llm (no openclaw)."""
        try:
            import subprocess
            result = subprocess.run(
                [
                    '/home/kali/.kali/bin/kali', 'llm',
                    '--thinking', thinking,
                ],
                input=prompt,
                capture_output=True,
                text=True,
                timeout=120,
            )
            if result.returncode == 0:
                return result.stdout.strip()
            else:
                print(f"LLM call failed: {result.stderr.strip()}")
                return None
        except Exception as e:
            print(f"LLM call failed: {e}")
            return None

    def analyze_communication_style(self):
        """Use LLM to analyze Master's communication style from recent messages."""
        conn = self._db()

        # Get Master's messages from last 14 days
        messages = conn.execute('''
            SELECT content, timestamp
            FROM messages
            WHERE role = 'user'
              AND timestamp > datetime('now', '-14 days', 'localtime')
              AND LENGTH(content) > 5
            ORDER BY timestamp DESC
            LIMIT 50
        ''').fetchall()

        if len(messages) < 5:
            return {'status': 'insufficient_data', 'message_count': len(messages)}

        # Build message sample for LLM
        msg_sample = '\n'.join(
            f"[{m['timestamp']}] {m['content'][:300]}"
            for m in messages
        )

        prompt = f"""Analyze these messages from my Master and identify communication patterns.
Return ONLY valid JSON, no other text.

MESSAGES:
{msg_sample}

Analyze and return this exact JSON structure:
{{
  "message_length_preference": "brief|moderate|detailed",
  "message_length_confidence": 0.0-1.0,
  "formality_level": "very_casual|casual|neutral|formal",
  "formality_confidence": 0.0-1.0,
  "uses_emojis": true/false,
  "emoji_confidence": 0.0-1.0,
  "prefers_commands_over_questions": true/false,
  "command_style_confidence": 0.0-1.0,
  "gives_positive_feedback": true/false,
  "feedback_confidence": 0.0-1.0,
  "common_phrases": ["phrase1", "phrase2"],
  "overall_style_summary": "one sentence description"
}}"""

        response = self._call_llm(prompt, thinking='medium')
        if not response:
            return {'status': 'llm_failed'}

        # Parse LLM response
        try:
            # Try to extract JSON from response
            json_start = response.find('{')
            json_end = response.rfind('}') + 1
            if json_start >= 0 and json_end > json_start:
                analysis = json.loads(response[json_start:json_end])
            else:
                return {'status': 'parse_failed', 'raw': response[:200]}
        except json.JSONDecodeError:
            return {'status': 'parse_failed', 'raw': response[:200]}

        # Store each finding as a learned behavior
        style_mappings = [
            ('style', 'message_length_preference', analysis.get('message_length_preference', 'moderate'),
             analysis.get('message_length_confidence', 0.5)),
            ('style', 'formality_level', analysis.get('formality_level', 'casual'),
             analysis.get('formality_confidence', 0.5)),
            ('style', 'uses_emojis', str(analysis.get('uses_emojis', False)),
             analysis.get('emoji_confidence', 0.5)),
            ('style', 'prefers_commands', str(analysis.get('prefers_commands_over_questions', True)),
             analysis.get('command_style_confidence', 0.5)),
            ('style', 'gives_positive_feedback', str(analysis.get('gives_positive_feedback', False)),
             analysis.get('feedback_confidence', 0.5)),
            ('style', 'overall_summary', analysis.get('overall_style_summary', 'Unknown'),
             0.6),
        ]

        for category, key, value, confidence in style_mappings:
            self._upsert_behavior(category, key, value, confidence=confidence,
                                  source='llm_analysis', evidence_count=len(messages))

        if analysis.get('common_phrases'):
            self._upsert_behavior('style', 'common_phrases',
                                  json.dumps(analysis['common_phrases'][:5]),
                                  confidence=0.6, source='llm_analysis',
                                  evidence_count=len(messages))

        return {'status': 'ok', 'findings': len(style_mappings), 'messages_analyzed': len(messages)}

    def analyze_topic_interests(self):
        """Use LLM to identify what topics Master is most interested in."""
        conn = self._db()

        # Get recent conversations (both sides) for context
        messages = conn.execute('''
            SELECT role, content, timestamp
            FROM messages
            WHERE role IN ('user', 'assistant')
              AND timestamp > datetime('now', '-14 days', 'localtime')
              AND LENGTH(content) > 10
            ORDER BY timestamp DESC
            LIMIT 80
        ''').fetchall()

        if len(messages) < 10:
            return {'status': 'insufficient_data', 'message_count': len(messages)}

        # Build conversation sample
        conv_sample = '\n'.join(
            f"[{m['role'].upper()}] {m['content'][:250]}"
            for m in reversed(list(messages)[-40:])  # Last 40 messages, chronological
        )

        prompt = f"""Analyze these conversations between Kali (assistant) and Master (user).
Identify what topics Master is most interested in based on engagement.
Return ONLY valid JSON, no other text.

CONVERSATIONS:
{conv_sample}

Return this exact JSON structure:
{{
  "topics": [
    {{
      "topic": "topic name",
      "engagement_level": "high|medium|low",
      "engagement_score": 0.0-1.0,
      "evidence": "brief explanation of why"
    }}
  ],
  "ignored_topics": ["topics Master seems to ignore or dismiss"],
  "emerging_interests": ["new topics that appeared recently"]
}}"""

        response = self._call_llm(prompt, thinking='medium')
        if not response:
            return {'status': 'llm_failed'}

        try:
            json_start = response.find('{')
            json_end = response.rfind('}') + 1
            if json_start >= 0 and json_end > json_start:
                analysis = json.loads(response[json_start:json_end])
            else:
                return {'status': 'parse_failed'}
        except json.JSONDecodeError:
            return {'status': 'parse_failed'}

        now = datetime.now().isoformat()
        topics_stored = 0

        for topic_data in analysis.get('topics', []):
            topic = topic_data.get('topic', '').strip()
            if not topic:
                continue
            score = float(topic_data.get('engagement_score', 0.5))
            conn.execute('''
                INSERT INTO kali_topic_interests
                    (topic, engagement_score, mention_count, last_mentioned, last_updated)
                VALUES (?, ?, 1, ?, ?)
                ON CONFLICT(topic) DO UPDATE SET
                    engagement_score = ?,
                    mention_count = mention_count + 1,
                    last_mentioned = ?,
                    last_updated = ?
            ''', (topic, score, now, now, score, now, now))
            topics_stored += 1

        conn.commit()

        # Store high-interest topics as learned behavior
        high_interest = [t for t in analysis.get('topics', [])
                         if t.get('engagement_score', 0) >= 0.7]
        if high_interest:
            top_topics = ', '.join(t['topic'] for t in high_interest[:5])
            self._upsert_behavior(
                'topic', 'high_interest_topics', top_topics,
                confidence=min(0.85, 0.4 + len(high_interest) * 0.1),
                source='llm_analysis', evidence_count=len(messages)
            )

        ignored = analysis.get('ignored_topics', [])
        if ignored:
            self._upsert_behavior(
                'topic', 'ignored_topics', ', '.join(ignored[:5]),
                confidence=0.5, source='llm_analysis', evidence_count=len(messages)
            )

        return {'status': 'ok', 'topics_stored': topics_stored}

    def analyze_response_preferences(self):
        """Use LLM to find patterns in what message types Master responds to."""
        conn = self._db()

        # Get engagement data
        scores = conn.execute('''
            SELECT message_type, topic, engagement_score, response_received,
                   response_time_minutes, sent_at
            FROM kali_engagement_scores
            ORDER BY sent_at DESC
            LIMIT 50
        ''').fetchall()

        if len(scores) < 5:
            return {'status': 'insufficient_data', 'score_count': len(scores)}

        score_text = '\n'.join(
            f"Type: {s['message_type']}, Topic: {s['topic'] or 'N/A'}, "
            f"Engagement: {s['engagement_score']:.2f}, Responded: {'Yes' if s['response_received'] else 'No'}, "
            f"Response time: {s['response_time_minutes']:.0f}min" if s['response_time_minutes'] else
            f"Type: {s['message_type']}, Engagement: {s['engagement_score']:.2f}, Responded: No"
            for s in scores
        )

        prompt = f"""Analyze Kali's message engagement data and identify patterns.
Return ONLY valid JSON, no other text.

ENGAGEMENT DATA:
{score_text}

Return this JSON structure:
{{
  "best_message_types": ["types that get highest engagement"],
  "worst_message_types": ["types that get ignored"],
  "best_time_of_day": "HH:MM range when responses are fastest",
  "preferred_message_length": "brief|moderate|detailed",
  "key_insight": "one sentence summary of the most important pattern",
  "recommendations": ["1-3 actionable recommendations for Kali"]
}}"""

        response = self._call_llm(prompt, thinking='low')
        if not response:
            return {'status': 'llm_failed'}

        try:
            json_start = response.find('{')
            json_end = response.rfind('}') + 1
            if json_start >= 0 and json_end > json_start:
                analysis = json.loads(response[json_start:json_end])
            else:
                return {'status': 'parse_failed'}
        except json.JSONDecodeError:
            return {'status': 'parse_failed'}

        # Store findings
        if analysis.get('best_message_types'):
            self._upsert_behavior('preference', 'best_message_types',
                                  json.dumps(analysis['best_message_types']),
                                  confidence=0.6, source='llm_analysis',
                                  evidence_count=len(scores))
        if analysis.get('worst_message_types'):
            self._upsert_behavior('preference', 'worst_message_types',
                                  json.dumps(analysis['worst_message_types']),
                                  confidence=0.5, source='llm_analysis',
                                  evidence_count=len(scores))
        if analysis.get('key_insight'):
            self._upsert_behavior('preference', 'key_insight',
                                  analysis['key_insight'],
                                  confidence=0.6, source='llm_analysis',
                                  evidence_count=len(scores))
        if analysis.get('recommendations'):
            self._upsert_behavior('preference', 'recommendations',
                                  json.dumps(analysis['recommendations'][:3]),
                                  confidence=0.5, source='llm_analysis',
                                  evidence_count=len(scores))

        return {'status': 'ok', 'findings': len(analysis)}

    # ─────────────────────────────────────────────
    # STEP 4: Integration — Insights for cron jobs
    # ─────────────────────────────────────────────

    def get_learned_insights(self, min_confidence=0.6):
        """Get compact text block of learned behaviors for injection into cron prompts.
        Only includes behaviors above the confidence threshold.
        """
        conn = self._db()
        behaviors = conn.execute('''
            SELECT category, behavior_key, behavior_value, confidence, evidence_count
            FROM kali_learned_behaviors
            WHERE active = 1 AND confidence >= ?
            ORDER BY confidence DESC
        ''', (min_confidence,)).fetchall()

        if not behaviors:
            return "No learned behaviors yet (confidence threshold not met)."

        lines = ["LEARNED BEHAVIORS (from behavioral analysis):"]
        for b in behaviors:
            lines.append(f"- [{b['category']}] {b['behavior_key']}: "
                         f"{b['behavior_value']} (confidence: {b['confidence']:.2f}, "
                         f"evidence: {b['evidence_count']})")

        # Add activity schedule summary
        schedule = conn.execute('''
            SELECT day_of_week, hour, active_probability
            FROM kali_activity_schedule
            WHERE active_probability >= 0.5
            ORDER BY active_probability DESC
            LIMIT 5
        ''').fetchall()

        if schedule:
            days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
            lines.append("\nACTIVITY SCHEDULE (high-probability active times):")
            for s in schedule:
                lines.append(f"- {days[s['day_of_week']]} {s['hour']:02d}:00 "
                             f"(probability: {s['active_probability']:.2f})")

        # Add top topic interests
        topics = conn.execute('''
            SELECT topic, engagement_score
            FROM kali_topic_interests
            WHERE engagement_score >= 0.6
            ORDER BY engagement_score DESC
            LIMIT 5
        ''').fetchall()

        if topics:
            lines.append("\nTOPIC INTERESTS (high engagement):")
            for t in topics:
                lines.append(f"- {t['topic']} (engagement: {t['engagement_score']:.2f})")

        return '\n'.join(lines)

    def get_activity_probability(self, day_of_week=None, hour=None):
        """Get the probability that Master is active at a given time.
        Defaults to current time if not specified.
        """
        if day_of_week is None:
            day_of_week = int(datetime.now().strftime('%w'))
        if hour is None:
            hour = datetime.now().hour

        conn = self._db()
        row = conn.execute('''
            SELECT active_probability FROM kali_activity_schedule
            WHERE day_of_week = ? AND hour = ?
        ''', (day_of_week, hour)).fetchone()

        return row['active_probability'] if row else 0.3  # default moderate

    def get_engagement_for_type(self, message_type):
        """Get average engagement score for a message type."""
        conn = self._db()
        row = conn.execute('''
            SELECT AVG(engagement_score) as avg_score, COUNT(*) as cnt
            FROM kali_engagement_scores
            WHERE message_type = ?
        ''', (message_type,)).fetchone()

        if row and row['cnt'] >= 2:
            return row['avg_score']
        return None  # Not enough data

    def generate_learning_summary(self):
        """Human-readable summary of everything Kali has learned."""
        conn = self._db()

        behaviors = conn.execute('''
            SELECT category, behavior_key, behavior_value, confidence, evidence_count,
                   first_observed, last_observed
            FROM kali_learned_behaviors
            WHERE active = 1
            ORDER BY category, confidence DESC
        ''').fetchall()

        if not behaviors:
            return "I haven't learned any behavioral patterns yet. Need more interaction data."

        summary = ["# What I've Learned About Master\n"]

        # Group by category
        by_cat = defaultdict(list)
        for b in behaviors:
            by_cat[b['category']].append(b)

        cat_labels = {
            'schedule': '⏰ Activity Schedule',
            'style': '💬 Communication Style',
            'topic': '🎯 Topic Interests',
            'preference': '📊 Response Preferences',
            'response_pattern': '📈 Engagement Patterns'
        }

        for cat, items in by_cat.items():
            label = cat_labels.get(cat, cat.title())
            summary.append(f"\n## {label}")
            for item in items:
                conf_bar = '●' * int(item['confidence'] * 10) + '○' * (10 - int(item['confidence'] * 10))
                summary.append(f"- **{item['behavior_key']}**: {item['behavior_value']}")
                summary.append(f"  Confidence: [{conf_bar}] {item['confidence']:.0%} | "
                               f"Evidence: {item['evidence_count']} data points")

        # Stats
        total = len(behaviors)
        high_conf = sum(1 for b in behaviors if b['confidence'] >= 0.7)
        summary.append(f"\n---\n*{total} patterns learned, {high_conf} with high confidence*")

        return '\n'.join(summary)

    # ─────────────────────────────────────────────
    # Helper: Upsert learned behavior
    # ─────────────────────────────────────────────

    def _upsert_behavior(self, category, key, value, confidence=0.5,
                         source='llm_analysis', evidence_count=1):
        """Insert or update a learned behavior with confidence adjustment."""
        conn = self._db()
        now = datetime.now().isoformat()

        existing = conn.execute('''
            SELECT id, confidence, evidence_count FROM kali_learned_behaviors
            WHERE category = ? AND behavior_key = ?
        ''', (category, key)).fetchone()

        if existing:
            # Increase confidence when re-observed, blend with new value
            old_conf = existing['confidence']
            new_conf = min(0.95, old_conf + 0.1)  # Boost by 0.1 per re-observation, cap at 0.95
            total_evidence = existing['evidence_count'] + evidence_count

            conn.execute('''
                UPDATE kali_learned_behaviors
                SET behavior_value = ?, confidence = ?, evidence_count = ?,
                    last_observed = ?, last_analysis = ?, source = ?
                WHERE id = ?
            ''', (value, round(new_conf, 3), total_evidence, now, now, source, existing['id']))
        else:
            conn.execute('''
                INSERT INTO kali_learned_behaviors
                    (category, behavior_key, behavior_value, confidence,
                     evidence_count, first_observed, last_observed, last_analysis, source)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ''', (category, key, value, round(confidence, 3),
                  evidence_count, now, now, now, source))

        conn.commit()

    # ─────────────────────────────────────────────
    # Confidence Decay
    # ─────────────────────────────────────────────

    def decay_stale_behaviors(self, stale_days=14):
        """Reduce confidence of behaviors not observed recently."""
        conn = self._db()
        cutoff = (datetime.now() - timedelta(days=stale_days)).isoformat()

        stale = conn.execute('''
            SELECT id, confidence FROM kali_learned_behaviors
            WHERE active = 1 AND last_observed < ? AND confidence > 0.1
        ''', (cutoff,)).fetchall()

        decayed = 0
        for row in stale:
            new_conf = max(0.1, row['confidence'] - 0.1)
            conn.execute('''
                UPDATE kali_learned_behaviors SET confidence = ? WHERE id = ?
            ''', (round(new_conf, 3), row['id']))
            decayed += 1

        conn.commit()
        return decayed

    # ─────────────────────────────────────────────
    # CLI Runners
    # ─────────────────────────────────────────────

    def run_nightly(self):
        """Nightly analysis: fast Python-based analysis."""
        _gw.think("Starting nightly behavioral analysis", category='learning')
        print(f"[{datetime.now().strftime('%H:%M:%S')}] Starting nightly behavioral analysis...")
        results = {}

        print("  → Analyzing activity schedule...")
        results['activity'] = self.analyze_activity_schedule()
        print(f"    {results['activity']}")

        print("  → Analyzing engagement patterns...")
        results['engagement'] = self.analyze_engagement_patterns()
        print(f"    {results['engagement']}")

        print("  → Decaying stale behaviors...")
        decayed = self.decay_stale_behaviors()
        results['decayed'] = decayed
        print(f"    Decayed {decayed} stale behaviors")

        print(f"[{datetime.now().strftime('%H:%M:%S')}] Nightly analysis complete.")
        return results

    def run_weekly(self):
        """Weekly deep analysis: LLM-powered behavioral analysis."""
        _gw.think("Starting weekly deep behavioral analysis (LLM-powered)", category='learning')
        print(f"[{datetime.now().strftime('%H:%M:%S')}] Starting weekly deep behavioral analysis...")
        results = {}

        # Run nightly first to ensure data is fresh
        print("  → Running nightly analysis first...")
        results['nightly'] = self.run_nightly()

        print("  → Analyzing communication style (LLM)...")
        results['style'] = self.analyze_communication_style()
        print(f"    {results['style']}")

        print("  → Analyzing topic interests (LLM)...")
        results['topics'] = self.analyze_topic_interests()
        print(f"    {results['topics']}")

        print("  → Analyzing response preferences (LLM)...")
        results['preferences'] = self.analyze_response_preferences()
        print(f"    {results['preferences']}")

        print(f"[{datetime.now().strftime('%H:%M:%S')}] Weekly analysis complete.")
        return results

    def run_bootstrap(self):
        """Initial analysis on all existing data."""
        print(f"[{datetime.now().strftime('%H:%M:%S')}] Bootstrapping behavioral learning from existing data...")
        results = self.run_weekly()  # Run everything
        print("\n" + self.generate_learning_summary())
        return results

    def show_status(self):
        """Display current learned behaviors."""
        print(self.generate_learning_summary())
        print("\n--- Learned Insights (for cron prompts) ---\n")
        print(self.get_learned_insights())


# ─── Singleton ───
_instance = None

def get_learner():
    global _instance
    if _instance is None:
        _instance = BehavioralLearning()
    return _instance


# ─── CLI ───
if __name__ == '__main__':
    parser = argparse.ArgumentParser(description='Kali Behavioral Learning System')
    parser.add_argument('--nightly', action='store_true', help='Run nightly analysis')
    parser.add_argument('--weekly', action='store_true', help='Run weekly deep analysis')
    parser.add_argument('--bootstrap', action='store_true', help='Bootstrap from all existing data')
    parser.add_argument('--status', action='store_true', help='Show current learned behaviors')
    args = parser.parse_args()

    bl = BehavioralLearning()

    try:
        if args.nightly:
            results = bl.run_nightly()
            print(json.dumps(results, indent=2, default=str))
        elif args.weekly:
            results = bl.run_weekly()
            print(json.dumps(results, indent=2, default=str))
        elif args.bootstrap:
            bl.run_bootstrap()
        elif args.status:
            bl.show_status()
        else:
            parser.print_help()
    finally:
        bl.close()
