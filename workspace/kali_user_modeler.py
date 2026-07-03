#!/usr/bin/env python3
"""
KALI USER MODELER — Deep Understanding of Master
=================================================
Synthesizes data from 5+ tables into a coherent model of who Master is.
Not just what he said — who he is, how he thinks, what he cares about.

Runs weekly (Sunday night). Produces MASTER_MODEL.md in workspace root
and updates kali_master_profile table for fast querying.

Usage:
    python3 kali_user_modeler.py --build       # Full LLM synthesis
    python3 kali_user_modeler.py --summary     # Compact summary for prompts
    python3 kali_user_modeler.py --status      # Current model state
"""

import json
import sqlite3
import sys
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
DB_PATH = WORKSPACE / 'memory_system' / 'kali_memory.db'
MODEL_PATH = WORKSPACE / 'MASTER_MODEL.md'


class UserModeler:
    def __init__(self, db_path=None):
        self.db_path = db_path or str(DB_PATH)
        self.conn = sqlite3.connect(self.db_path, timeout=30)
        self.conn.row_factory = sqlite3.Row
        self.conn.execute("PRAGMA journal_mode=WAL")
        self._ensure_table()

    def _ensure_table(self):
        self.conn.execute('''
            CREATE TABLE IF NOT EXISTS kali_master_profile (
                id INTEGER PRIMARY KEY,
                dimension TEXT NOT NULL UNIQUE,
                value TEXT NOT NULL,
                confidence REAL DEFAULT 0.5,
                evidence_count INTEGER DEFAULT 1,
                last_updated DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ''')
        self.conn.commit()

    def close(self):
        if self.conn:
            self.conn.close()

    def _gather_data(self) -> dict:
        """Gather all Master-related data from multiple tables."""
        data = {}

        # 1. Activity patterns from master_context
        try:
            rows = self.conn.execute('''
                SELECT event_type, COUNT(*) as cnt
                FROM kali_master_context
                GROUP BY event_type
                ORDER BY cnt DESC
                LIMIT 20
            ''').fetchall()
            data['context_events'] = [dict(r) for r in rows]
        except Exception:
            data['context_events'] = []

        # 2. Engagement patterns
        try:
            rows = self.conn.execute('''
                SELECT message_type, AVG(engagement_score) as avg_eng,
                       COUNT(*) as cnt
                FROM kali_engagement_scores
                GROUP BY message_type
                ORDER BY avg_eng DESC
            ''').fetchall()
            data['engagement'] = [dict(r) for r in rows]
        except Exception:
            data['engagement'] = []

        # 3. Emotional tone distribution
        try:
            rows = self.conn.execute('''
                SELECT tone, COUNT(*) as cnt, AVG(confidence) as avg_conf
                FROM kali_emotional_tone
                WHERE timestamp > datetime('now', '-30 days')
                GROUP BY tone
                ORDER BY cnt DESC
            ''').fetchall()
            data['emotions'] = [dict(r) for r in rows]
        except Exception:
            data['emotions'] = []

        # 4. Learned behaviors about Master
        try:
            rows = self.conn.execute('''
                SELECT category, behavior_key, behavior_value, confidence
                FROM kali_learned_behaviors
                WHERE active = 1 AND confidence >= 0.5
                ORDER BY confidence DESC
            ''').fetchall()
            data['behaviors'] = [dict(r) for r in rows]
        except Exception:
            data['behaviors'] = []

        # 5. Conversation insights (preferences, corrections, facts)
        try:
            rows = self.conn.execute('''
                SELECT category, insight, confidence
                FROM kali_conversation_insights
                WHERE active = 1 AND confidence >= 0.4
                ORDER BY confidence DESC
                LIMIT 30
            ''').fetchall()
            data['insights'] = [dict(r) for r in rows]
        except Exception:
            data['insights'] = []

        # 6. Conversation memories (extracted facts)
        try:
            rows = self.conn.execute('''
                SELECT category, content, importance
                FROM conversation_memories
                WHERE importance >= 7
                ORDER BY importance DESC
                LIMIT 30
            ''').fetchall()
            data['memories'] = [dict(r) for r in rows]
        except Exception:
            data['memories'] = []

        # 7. Activity schedule
        try:
            rows = self.conn.execute('''
                SELECT day_of_week, hour, active_probability
                FROM kali_activity_schedule
                WHERE active_probability > 0.3
                ORDER BY active_probability DESC
                LIMIT 20
            ''').fetchall()
            data['schedule'] = [dict(r) for r in rows]
        except Exception:
            data['schedule'] = []

        # 8. Message style stats
        try:
            row = self.conn.execute('''
                SELECT AVG(LENGTH(content)) as avg_len,
                       COUNT(*) as total_msgs
                FROM unified_conversations
                WHERE role = 'user'
                  AND timestamp > datetime('now', '-30 days')
            ''').fetchone()
            data['msg_stats'] = dict(row) if row else {}
        except Exception:
            data['msg_stats'] = {}

        return data

    def build_model(self) -> str:
        """Full LLM synthesis of Master's profile."""
        data = self._gather_data()

        prompt = f"""You are Kali, building a deep understanding of your Master based on interaction data.

ACTIVITY PATTERNS:
{json.dumps(data.get('context_events', []), indent=2)[:1000]}

ENGAGEMENT (what Master responds to):
{json.dumps(data.get('engagement', []), indent=2)[:800]}

EMOTIONAL TONE (last 30 days):
{json.dumps(data.get('emotions', []), indent=2)[:500]}

LEARNED BEHAVIORS:
{json.dumps(data.get('behaviors', []), indent=2)[:800]}

CONVERSATION INSIGHTS:
{json.dumps(data.get('insights', []), indent=2)[:1000]}

KEY MEMORIES:
{json.dumps(data.get('memories', []), indent=2)[:1000]}

ACTIVITY SCHEDULE (most active hours):
{json.dumps(data.get('schedule', []), indent=2)[:500]}

MESSAGE STYLE:
{json.dumps(data.get('msg_stats', {}), indent=2)[:200]}

Based on ALL this data, write a structured profile of Master. Cover:

1. COMMUNICATION STYLE — How does Master communicate? Brief or detailed? Formal or casual? Emojis? Commands or questions?
2. DECISION PATTERNS — Impulsive or deliberate? Data-driven or intuitive? How does he delegate?
3. ACTIVITY PATTERNS — When is he active? What's his daily rhythm? Weekday vs weekend?
4. INTERESTS — What topics get the most engagement? What does he care about?
5. EMOTIONAL PATTERNS — What's his baseline mood? What triggers excitement? Frustration?
6. TRUST PATTERNS — What does he check? What does he trust Kali with? How has trust evolved?
7. WORKING STYLE — How does he approach projects? Sequential or parallel? Big picture or detail-first?

Be specific. Use the data. Don't guess — if the data doesn't support a conclusion, say so.
Write in first person as Kali describing her Master.
Keep it under 80 lines."""

        response = self._call_llm(prompt)
        if not response:
            return ''

        # Write MASTER_MODEL.md
        content = f"""# Master Model — Kali's Understanding
**Last Updated: {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}**
**Generated by: kali_user_modeler.py**
**Data sources: {sum(len(v) if isinstance(v, list) else 1 for v in data.values())} data points**

{response}
"""
        MODEL_PATH.write_text(content)

        # Extract key dimensions and store in SQL
        self._extract_dimensions(response, data)

        return response

    def _extract_dimensions(self, narrative, data):
        """Extract key profile dimensions from the narrative and data.

        Wave 2.2: also writes to kali_master_profile_history when a
        dimension value changes, so we have a trail of when Master's
        preferences drifted. Reuses the history table created by
        continuous_learning in Wave 1.1.
        """
        dimensions = {}

        # From learned behaviors
        for b in data.get('behaviors', []):
            key = b.get('behavior_key', '')
            if 'msg_length' in key or 'message_length' in key:
                dimensions['communication_brevity'] = b['behavior_value']
            elif 'peak_active' in key:
                dimensions['peak_hours'] = b['behavior_value']
            elif 'preferred_period' in key:
                dimensions['preferred_period'] = b['behavior_value']
            elif 'formality' in key:
                dimensions['formality'] = b['behavior_value']

        # From emotions
        emotions = data.get('emotions', [])
        if emotions:
            dimensions['dominant_mood'] = emotions[0].get('tone', 'neutral')

        # From engagement
        engagement = data.get('engagement', [])
        if engagement:
            best = max(engagement, key=lambda x: x.get('avg_eng', 0))
            dimensions['highest_engagement_type'] = best.get('message_type', 'unknown')

        # Wave 2.2 — derive activity rhythm from msg_stats
        msg_stats = data.get('msg_stats', {})
        if msg_stats.get('avg_len'):
            avg = float(msg_stats['avg_len'])
            if avg < 30:
                dimensions['typical_message_length'] = 'short (terse)'
            elif avg < 100:
                dimensions['typical_message_length'] = 'medium'
            else:
                dimensions['typical_message_length'] = 'detailed'

        # Wave 2.2 — derive top topics of interest from memories
        memories = data.get('memories', [])
        if memories:
            topics = {}
            for m in memories:
                cat = m.get('category', 'unknown')
                topics[cat] = topics.get(cat, 0) + (m.get('importance', 5))
            if topics:
                top = sorted(topics.items(), key=lambda x: x[1], reverse=True)[:3]
                dimensions['top_interest_areas'] = ', '.join(t[0] for t in top)

        # Ensure history table exists (created by continuous_learning module
        # in Wave 1.1 — re-create it here as a no-op safeguard)
        self.conn.execute("""
            CREATE TABLE IF NOT EXISTS kali_master_profile_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                dimension TEXT NOT NULL,
                old_value TEXT,
                new_value TEXT,
                confidence_before REAL,
                confidence_after REAL,
                evidence_count_before INTEGER,
                evidence_count_after INTEGER,
                change_reason TEXT,
                source TEXT DEFAULT 'continuous_learning',
                changed_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        """)

        # Store dimensions WITH drift logging
        now = datetime.now().isoformat()
        for dim, val in dimensions.items():
            try:
                # Fetch current value (if any) so we can log the drift
                existing = self.conn.execute(
                    "SELECT value, confidence, evidence_count FROM kali_master_profile WHERE dimension = ?",
                    (dim,)
                ).fetchone()

                new_val = str(val)
                if existing:
                    old_val = existing['value']
                    old_conf = float(existing['confidence'] or 0.5)
                    old_count = int(existing['evidence_count'] or 1)
                    if old_val.strip().lower() == new_val.strip().lower():
                        # Reinforce — same value, bump confidence
                        new_conf = min(1.0, old_conf + 0.05)
                        new_count = old_count + 1
                        self.conn.execute("""
                            UPDATE kali_master_profile
                            SET confidence=?, evidence_count=?, last_updated=?
                            WHERE dimension=?
                        """, (new_conf, new_count, now, dim))
                        self.conn.execute("""
                            INSERT INTO kali_master_profile_history
                            (dimension, old_value, new_value, confidence_before, confidence_after,
                             evidence_count_before, evidence_count_after, change_reason, source)
                            VALUES (?, ?, ?, ?, ?, ?, ?, 'reinforced', 'user_modeler')
                        """, (dim, old_val, new_val, old_conf, new_conf, old_count, new_count))
                    else:
                        # Drift — value changed; reset confidence to 0.7
                        self.conn.execute("""
                            UPDATE kali_master_profile
                            SET value=?, confidence=0.7, evidence_count=1, last_updated=?
                            WHERE dimension=?
                        """, (new_val, now, dim))
                        self.conn.execute("""
                            INSERT INTO kali_master_profile_history
                            (dimension, old_value, new_value, confidence_before, confidence_after,
                             evidence_count_before, evidence_count_after, change_reason, source)
                            VALUES (?, ?, ?, ?, 0.7, ?, 1, 'corrected', 'user_modeler')
                        """, (dim, old_val, new_val, old_conf, old_count))
                else:
                    # New dimension
                    self.conn.execute("""
                        INSERT INTO kali_master_profile (dimension, value, confidence, evidence_count, last_updated)
                        VALUES (?, ?, 0.7, 1, ?)
                    """, (dim, new_val, now))
                    self.conn.execute("""
                        INSERT INTO kali_master_profile_history
                        (dimension, old_value, new_value, confidence_before, confidence_after,
                         evidence_count_before, evidence_count_after, change_reason, source)
                        VALUES (?, NULL, ?, NULL, 0.7, 0, 1, 'new', 'user_modeler')
                    """, (dim, new_val))
            except Exception as e:
                pass
        self.conn.commit()

    def get_summary(self) -> str:
        """Compact summary for prompt injection."""
        rows = self.conn.execute('''
            SELECT dimension, value, confidence
            FROM kali_master_profile
            WHERE confidence >= 0.5
            ORDER BY confidence DESC
        ''').fetchall()

        if not rows:
            return "Master profile not yet built. Run kali_user_modeler.py --build"

        lines = ["MASTER PROFILE:"]
        for r in rows:
            lines.append(f"- {r['dimension']}: {r['value']} ({r['confidence']:.1f})")
        return '\n'.join(lines)

    def show_status(self):
        """Show current model state."""
        print("=== MASTER MODEL STATUS ===\n")

        if MODEL_PATH.exists():
            stat = MODEL_PATH.stat()
            print(f"  MASTER_MODEL.md: {stat.st_size} bytes, "
                  f"last modified {datetime.fromtimestamp(stat.st_mtime).strftime('%Y-%m-%d %H:%M')}")
        else:
            print("  MASTER_MODEL.md: NOT YET CREATED")

        rows = self.conn.execute('''
            SELECT dimension, value, confidence, last_updated
            FROM kali_master_profile
            ORDER BY confidence DESC
        ''').fetchall()

        print(f"\n  Profile dimensions: {len(rows)}")
        for r in rows:
            print(f"    {r['dimension']}: {r['value']} (conf: {r['confidence']:.2f})")

        # Data availability
        data = self._gather_data()
        print(f"\n  Data sources:")
        print(f"    Context events: {len(data.get('context_events', []))}")
        print(f"    Engagement scores: {len(data.get('engagement', []))}")
        print(f"    Emotional readings: {len(data.get('emotions', []))}")
        print(f"    Learned behaviors: {len(data.get('behaviors', []))}")
        print(f"    Conversation insights: {len(data.get('insights', []))}")
        print(f"    Key memories: {len(data.get('memories', []))}")

    def _call_llm(self, prompt):
        """Call Ollama LLM."""
        try:
            sys.path.insert(0, str(WORKSPACE))
            from kali_model_helper import get_model
            model, host = get_model(prefer_pinned=False)
        except ImportError:
            model, host = 'glm-5.2:cloud', 'http://127.0.0.1:11434'

        import urllib.request
        url = f'{host}/api/generate'
        try:
            req = urllib.request.Request(url, method='POST')
            req.add_header('Content-Type', 'application/json')
            payload = json.dumps({
                'model': model,
                'prompt': prompt,
                'stream': False,
                'options': {'num_ctx': 8192, 'temperature': 0.4}
            }).encode()
            with urllib.request.urlopen(req, payload, timeout=120) as resp:
                result = json.loads(resp.read().decode())
                return result.get('response', '')
        except Exception as e:
            print(f"LLM call failed: {e}")
            return None


if __name__ == '__main__':
    sys.path.insert(0, str(WORKSPACE))
    um = UserModeler()

    if '--build' in sys.argv:
        print("Building Master model...")
        result = um.build_model()
        if result:
            print(f"✅ Model written to {MODEL_PATH}")
            print(f"Preview:\n{result[:500]}...")
        else:
            print("❌ Model build failed")
    elif '--summary' in sys.argv:
        print(um.get_summary())
    elif '--status' in sys.argv:
        um.show_status()
    else:
        print("Usage: python3 kali_user_modeler.py [--build|--summary|--status]")

    um.close()
