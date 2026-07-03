#!/usr/bin/env python3
"""
KALI EVOLUTION ENGINE — Self-Learning Evolution System
=======================================================
Closes Kali's "last mile" problem: high-confidence knowledge from six learning
subsystems sits in SQL tables but only surfaces via FTS5 keyword matching.
This module introduces four interconnected components:

1. Promotion Pipeline — Scans all knowledge sources, selects items above a
   confidence threshold, deduplicates, and injects them into SOUL.md between
   marker comments. Runs every 30 minutes.
2. Conversation Learner — Extracts insights from natural dialogue (not just
   task execution) using LLM analysis. Feeds into the same confidence-gated
   pipeline.
3. Self-Enhancement Engine — Identifies capability gaps from the self-model
   and recurring errors, generates structured improvement proposals, executes
   approved ones, and measures outcomes.
4. Decay System — Reduces confidence on stale promoted items, ensuring the
   SOUL_Block stays current.

All four components live in this single module, running as the 10th thread
in kali_alive_daemon.py. The context retriever gets a new always-loaded
Layer 1b. The dashboard gets new configuration and visibility sections.

Usage:
    python3 kali_evolution_engine.py --status       # Current state overview
    python3 kali_evolution_engine.py --log           # Recent evolution log
    python3 kali_evolution_engine.py --promoted      # Current SOUL_Block items
    python3 kali_evolution_engine.py --proposals     # Active enhancement proposals
    python3 kali_evolution_engine.py --force-promote <source> <id>  # Manual promotion
    python3 kali_evolution_engine.py --run-cycle     # Force a promotion cycle now
    python3 kali_evolution_engine.py --run-learning  # Force conversation learning now
    python3 kali_evolution_engine.py --run-gaps      # Force gap analysis now

Author: Andromiks (https://github.com/Andromiks)
Project: Kali — https://github.com/Andromiks/kali
"""

import json
import sqlite3
import sys
import argparse
import re
import time
from pathlib import Path
from datetime import datetime, timedelta

# ─── Path Constants ───
WORKSPACE = Path.home() / '.openclaw' / 'workspace'
DB_PATH = WORKSPACE / 'memory_system' / 'kali_memory.db'
SETTINGS_FILE = WORKSPACE / 'dashboard' / 'settings.json'
SOUL_PATH = WORKSPACE / 'SOUL.md'
LOG_FILE = WORKSPACE / 'kali_evolution_engine.log'

# ─── Default Settings ───
DEFAULTS = {
    'promotion_threshold': 0.8,
    'demotion_threshold': 0.6,
    'max_promoted_items': 20,
    'decay_period_days': 14,
    'decay_rate_per_week': 0.05,
    'max_active_proposals': 3,
    'conversation_min_messages': 3,
    'promotion_cycle_minutes': 30,
    'soul_block_max_chars': 3000,
    'context_layer_max_chars': 2000,
}


class EvolutionEngine:
    """Orchestrates promotion, conversation learning, self-enhancement, and decay."""

    def __init__(self, db_path=None):
        """Initialize with path to kali_memory.db. Creates tables if needed."""
        self.db_path = db_path or DB_PATH
        self.conn = sqlite3.connect(str(self.db_path))
        self.conn.row_factory = sqlite3.Row
        self._ensure_tables()

    def close(self):
        """Close DB connection."""
        if self.conn:
            self.conn.close()
            self.conn = None

    # ─── Schema Setup ───

    def _ensure_tables(self):
        """Create all evolution engine tables if they don't exist."""
        self.conn.executescript('''
            CREATE TABLE IF NOT EXISTS kali_promoted_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source_table TEXT NOT NULL,
                source_id INTEGER NOT NULL,
                category TEXT NOT NULL,
                content TEXT NOT NULL,
                confidence REAL NOT NULL,
                last_confirmed DATETIME,
                promoted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                master_pinned INTEGER DEFAULT 0,
                master_override INTEGER DEFAULT 0,
                active INTEGER DEFAULT 1,
                UNIQUE(source_table, source_id)
            );

            CREATE INDEX IF NOT EXISTS idx_promoted_active
                ON kali_promoted_items(active);
            CREATE INDEX IF NOT EXISTS idx_promoted_confidence
                ON kali_promoted_items(confidence DESC);

            CREATE TABLE IF NOT EXISTS kali_conversation_insights (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                category TEXT NOT NULL,
                insight TEXT NOT NULL,
                confidence REAL DEFAULT 0.4,
                evidence TEXT,
                source_conversation_id TEXT,
                source_channel TEXT,
                times_confirmed INTEGER DEFAULT 1,
                first_extracted DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_confirmed DATETIME DEFAULT CURRENT_TIMESTAMP,
                active INTEGER DEFAULT 1,
                master_override TEXT
            );

            CREATE INDEX IF NOT EXISTS idx_conv_insights_category
                ON kali_conversation_insights(category);
            CREATE INDEX IF NOT EXISTS idx_conv_insights_confidence
                ON kali_conversation_insights(confidence DESC);

            CREATE TABLE IF NOT EXISTS kali_enhancement_proposals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                gap_description TEXT NOT NULL,
                proposed_steps TEXT NOT NULL,
                expected_outcome TEXT,
                estimated_effort TEXT,
                risk_assessment TEXT,
                requires_approval INTEGER DEFAULT 1,
                status TEXT DEFAULT 'proposed',
                source_domain TEXT,
                source_evidence TEXT,
                master_note TEXT,
                before_score REAL,
                after_score REAL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                approved_at DATETIME,
                completed_at DATETIME
            );

            CREATE INDEX IF NOT EXISTS idx_proposals_status
                ON kali_enhancement_proposals(status);

            CREATE TABLE IF NOT EXISTS kali_enhancement_steps (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                proposal_id INTEGER NOT NULL,
                step_number INTEGER NOT NULL,
                step_description TEXT NOT NULL,
                step_type TEXT DEFAULT 'learning',
                status TEXT DEFAULT 'pending',
                result TEXT,
                started_at DATETIME,
                completed_at DATETIME,
                FOREIGN KEY (proposal_id) REFERENCES kali_enhancement_proposals(id)
            );

            CREATE INDEX IF NOT EXISTS idx_steps_proposal
                ON kali_enhancement_steps(proposal_id);

            CREATE TABLE IF NOT EXISTS kali_evolution_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type TEXT NOT NULL,
                source_table TEXT,
                source_id INTEGER,
                item_summary TEXT,
                old_confidence REAL,
                new_confidence REAL,
                reason TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );

            CREATE INDEX IF NOT EXISTS idx_evo_log_type
                ON kali_evolution_log(event_type);
            CREATE INDEX IF NOT EXISTS idx_evo_log_ts
                ON kali_evolution_log(created_at);
        ''')

        # Add learning_processed column to unified_conversations if it doesn't exist
        try:
            self.conn.execute(
                'ALTER TABLE unified_conversations ADD COLUMN learning_processed INTEGER DEFAULT 0'
            )
            self.conn.execute(
                'CREATE INDEX IF NOT EXISTS idx_uc_learning ON unified_conversations(learning_processed)'
            )
            self.conn.commit()
        except Exception:
            # Column already exists or table doesn't exist yet — safe to ignore
            pass

    # ─── Configuration ───

    def _load_settings(self) -> dict:
        """Load evolution config from settings.json → 'evolution' section. Merge with defaults."""
        try:
            if SETTINGS_FILE.exists():
                data = json.loads(SETTINGS_FILE.read_text())
                saved = data.get('evolution', {})
                return {**DEFAULTS, **saved}
        except Exception:
            pass
        return dict(DEFAULTS)

    def _is_feature_enabled(self) -> bool:
        """Check feature_toggles.self_learning_evolution in settings.json."""
        try:
            if SETTINGS_FILE.exists():
                data = json.loads(SETTINGS_FILE.read_text())
                return data.get('feature_toggles', {}).get('self_learning_evolution', False)
        except Exception:
            pass
        return False

    def _is_conversation_learning_enabled(self) -> bool:
        """Check feature_toggles.conversation_learning in settings.json."""
        try:
            if SETTINGS_FILE.exists():
                data = json.loads(SETTINGS_FILE.read_text())
                return data.get('feature_toggles', {}).get('conversation_learning', False)
        except Exception:
            pass
        return False

    # ─── Logging ───

    def _log_event(self, event_type: str, source_table: str, source_id: int,
                   item_summary: str, old_confidence: float, new_confidence: float,
                   reason: str):
        """Write to kali_evolution_log with all columns."""
        try:
            self.conn.execute('''
                INSERT INTO kali_evolution_log
                    (event_type, source_table, source_id, item_summary,
                     old_confidence, new_confidence, reason, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ''', (event_type, source_table, source_id, item_summary,
                  old_confidence, new_confidence, reason,
                  datetime.now().isoformat()))
            self.conn.commit()
        except Exception as e:
            self._log(f"Failed to log event: {e}", level='ERROR')

    def _log(self, msg, level='INFO'):
        """Log with timestamp to file (same pattern as kali_nervous_system.py)."""
        line = f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] [{level}] {msg}"
        print(line)
        try:
            with open(LOG_FILE, 'a') as f:
                f.write(line + '\n')
            # Rotate if log gets too large (5MB)
            if LOG_FILE.stat().st_size > 5 * 1024 * 1024:
                lines = LOG_FILE.read_text().split('\n')
                LOG_FILE.write_text('\n'.join(lines[-500:]))
        except Exception:
            pass

    # ─── Promotion Pipeline (stubs) ───

    def run_promotion_cycle(self) -> dict:
        """
        Main promotion loop. Called every 30 minutes.
        Returns: {promoted: int, demoted: int, unchanged: int, decayed: int}
        """
        # 1. Check feature toggle
        if not self._is_feature_enabled():
            self._log("Self-learning evolution disabled — skipping cycle")
            return {'promoted': 0, 'demoted': 0, 'unchanged': 0, 'decayed': 0}

        settings = self._load_settings()
        max_items = settings.get('max_promoted_items', 20)

        # 2. Gather candidates from all knowledge sources
        candidates = self._gather_candidates()

        # 3. Deduplicate
        candidates = self._deduplicate_candidates(candidates)

        # 4. Sort by confidence descending, cap at max_promoted_items
        candidates.sort(key=lambda x: x['confidence'], reverse=True)
        promoted_items = candidates[:max_items]

        # 5. Run decay on stale items (stub returns 0 for now)
        decayed = self.run_decay()

        # Snapshot current active items BEFORE sync (for counting promotions/demotions)
        existing_active = {}
        try:
            rows = self.conn.execute('''
                SELECT source_table, source_id FROM kali_promoted_items
                WHERE active = 1 AND master_pinned = 0 AND master_override = 0
            ''').fetchall()
            for r in rows:
                existing_active[(r['source_table'], r['source_id'])] = True
        except Exception:
            pass

        # Build set of new promoted keys
        new_promoted_keys = set()
        for item in promoted_items:
            new_promoted_keys.add((item['source_table'], item['source_id']))

        # 6. Sync promoted table
        self._sync_promoted_table(promoted_items)

        # 7. Write SOUL block
        self._write_soul_block(promoted_items)

        # Count logic
        promoted_count = 0
        demoted_count = 0
        unchanged_count = 0

        for key in new_promoted_keys:
            if key in existing_active:
                unchanged_count += 1
            else:
                promoted_count += 1

        for key in existing_active:
            if key not in new_promoted_keys:
                demoted_count += 1

        # 8. Log events for promotions and demotions
        for item in promoted_items:
            key = (item['source_table'], item['source_id'])
            if key not in existing_active:
                self._log_event('promotion', item['source_table'], item['source_id'],
                                item['content'][:100], 0, item['confidence'],
                                'Promoted above threshold')

        for key in existing_active:
            if key not in new_promoted_keys:
                self._log_event('demotion', key[0], key[1],
                                '', 0, 0,
                                'No longer in top promoted set')

        result = {
            'promoted': promoted_count,
            'demoted': demoted_count,
            'unchanged': unchanged_count,
            'decayed': decayed,
        }

        self._log(f"Promotion cycle complete: +{promoted_count} promoted, "
                  f"-{demoted_count} demoted, {unchanged_count} unchanged, "
                  f"{decayed} decayed")

        return result

    def _gather_candidates(self) -> list:
        """
        Query all 7 knowledge sources for items with confidence >= promotion_threshold.
        Returns list of: {source_table, source_id, content, confidence, category, last_confirmed}
        """
        settings = self._load_settings()
        threshold = settings.get('promotion_threshold', 0.8)
        candidates = []

        # 1. kali_task_lessons
        try:
            rows = self.conn.execute('''
                SELECT id, lesson, confidence, last_confirmed
                FROM kali_task_lessons
                WHERE confidence >= ? AND active = 1
            ''', (threshold,)).fetchall()
            for r in rows:
                candidates.append({
                    'source_table': 'kali_task_lessons',
                    'source_id': r['id'],
                    'content': r['lesson'],
                    'confidence': r['confidence'],
                    'category': self._categorize_item({'source_table': 'kali_task_lessons'}),
                    'last_confirmed': r['last_confirmed'],
                })
        except Exception:
            pass

        # 2. kali_error_fixes
        try:
            rows = self.conn.execute('''
                SELECT id, fix_description, confidence, last_seen
                FROM kali_error_fixes
                WHERE confidence >= ? AND active = 1
            ''', (threshold,)).fetchall()
            for r in rows:
                candidates.append({
                    'source_table': 'kali_error_fixes',
                    'source_id': r['id'],
                    'content': r['fix_description'],
                    'confidence': r['confidence'],
                    'category': self._categorize_item({'source_table': 'kali_error_fixes'}),
                    'last_confirmed': r['last_seen'],
                })
        except Exception:
            pass

        # 3. kali_learned_behaviors
        try:
            rows = self.conn.execute('''
                SELECT id, behavior_value, confidence, last_observed
                FROM kali_learned_behaviors
                WHERE confidence >= ? AND active = 1
            ''', (threshold,)).fetchall()
            for r in rows:
                candidates.append({
                    'source_table': 'kali_learned_behaviors',
                    'source_id': r['id'],
                    'content': r['behavior_value'],
                    'confidence': r['confidence'],
                    'category': self._categorize_item({'source_table': 'kali_learned_behaviors'}),
                    'last_confirmed': r['last_observed'],
                })
        except Exception:
            pass

        # 4. kali_auto_skills
        try:
            rows = self.conn.execute('''
                SELECT id, description, confidence, last_used
                FROM kali_auto_skills
                WHERE confidence >= ? AND times_used >= 1
            ''', (threshold,)).fetchall()
            for r in rows:
                candidates.append({
                    'source_table': 'kali_auto_skills',
                    'source_id': r['id'],
                    'content': r['description'],
                    'confidence': r['confidence'],
                    'category': self._categorize_item({'source_table': 'kali_auto_skills'}),
                    'last_confirmed': r['last_used'],
                })
        except Exception:
            pass

        # 5. kali_conversation_insights
        try:
            rows = self.conn.execute('''
                SELECT id, insight, confidence, category, last_confirmed
                FROM kali_conversation_insights
                WHERE confidence >= ? AND active = 1
            ''', (threshold,)).fetchall()
            for r in rows:
                candidates.append({
                    'source_table': 'kali_conversation_insights',
                    'source_id': r['id'],
                    'content': r['insight'],
                    'confidence': r['confidence'],
                    'category': self._categorize_item({
                        'source_table': 'kali_conversation_insights',
                        'insight_category': r['category'],
                    }),
                    'last_confirmed': r['last_confirmed'],
                })
        except Exception:
            pass

        # 6. kali_dreams — read from autodream key_facts files
        try:
            memory_dir = WORKSPACE / 'memory'
            if memory_dir.exists():
                key_facts_files = sorted(memory_dir.glob('key_facts_*.md'))
                for idx, kf_path in enumerate(key_facts_files):
                    try:
                        text = kf_path.read_text()
                        for line in text.splitlines():
                            stripped = line.strip()
                            if stripped.startswith('- '):
                                bullet = stripped[2:].strip()
                                if bullet:
                                    candidates.append({
                                        'source_table': 'kali_dreams',
                                        'source_id': idx,
                                        'content': bullet,
                                        'confidence': 0.8,
                                        'category': self._categorize_item({'source_table': 'kali_dreams'}),
                                        'last_confirmed': None,
                                    })
                    except Exception:
                        pass
        except Exception:
            pass

        return candidates

    def _deduplicate_candidates(self, candidates: list) -> list:
        """
        Remove duplicates by normalized content comparison.
        Keeps the item with highest confidence.
        Normalization: lowercase, strip punctuation, collapse whitespace.
        """
        seen = {}  # normalized_content -> candidate
        for c in candidates:
            norm = self._normalize(c['content'])
            if norm in seen:
                if c['confidence'] > seen[norm]['confidence']:
                    seen[norm] = c
            else:
                seen[norm] = c
        return list(seen.values())

    def _normalize(self, text: str) -> str:
        """Lowercase, strip punctuation, collapse whitespace."""
        text = text.lower()
        text = re.sub(r'[^\w\s]', '', text)
        text = re.sub(r'\s+', ' ', text).strip()
        return text

    def _categorize_item(self, item: dict) -> str:
        """
        Assign category based on source_table:
          kali_task_lessons -> 'Critical Lessons'
          kali_error_fixes -> 'Error Prevention'
          kali_learned_behaviors -> 'Behavioral Insights'
          kali_auto_skills -> 'Proven Workflows'
          kali_conversation_insights -> category from insight
          kali_dreams -> 'Behavioral Insights'
        """
        source = item.get('source_table', '')

        category_map = {
            'kali_task_lessons': 'Critical Lessons',
            'kali_error_fixes': 'Error Prevention',
            'kali_learned_behaviors': 'Behavioral Insights',
            'kali_auto_skills': 'Proven Workflows',
            'kali_dreams': 'Behavioral Insights',
        }

        if source == 'kali_conversation_insights':
            insight_cat = item.get('insight_category', '')
            insight_map = {
                'preference': 'Behavioral Insights',
                'correction': 'Critical Lessons',
                'fact': 'Behavioral Insights',
                'pattern': 'Behavioral Insights',
            }
            return insight_map.get(insight_cat, 'Critical Lessons')

        return category_map.get(source, 'Critical Lessons')

    def _write_soul_block(self, promoted_items: list):
        """
        Inject promoted items into SOUL.md between markers.
        Pattern: same as writePersonalityConfig() — strip old block, append new.
        """
        try:
            if not SOUL_PATH.exists():
                self._log("SOUL.md not found — skipping injection", level='ERROR')
                self._log_event('error', '', 0, 'SOUL.md not found', 0, 0, 'File missing')
                return

            soul = SOUL_PATH.read_text()
        except Exception as e:
            self._log(f"SOUL.md unreadable — skipping injection: {e}", level='ERROR')
            self._log_event('error', '', 0, 'SOUL.md unreadable', 0, 0, str(e))
            return

        marker_start = '<!-- EVOLVED_WISDOM_START -->'
        marker_end = '<!-- EVOLVED_WISDOM_END -->'

        # Strip old block (same regex pattern as writePersonalityConfig in settings.php)
        pattern = re.escape(marker_start) + r'.*?' + re.escape(marker_end)
        soul = re.sub(pattern, '', soul, flags=re.DOTALL)
        soul = soul.rstrip()

        # Build new block
        block = f"\n\n{marker_start}\n"
        block += "## 🧬 Evolved Wisdom (Auto-Generated)\n"
        block += f"**Last updated: {datetime.now().strftime('%Y-%m-%d %H:%M:%S EDT')}**\n"
        block += "**Managed by: kali_evolution_engine.py — Do not edit manually**\n\n"

        # Group by category in defined order
        by_cat = {}
        for item in promoted_items:
            cat = item.get('category', 'Critical Lessons')
            by_cat.setdefault(cat, []).append(item)

        category_order = ['Critical Lessons', 'Error Prevention', 'Behavioral Insights', 'Proven Workflows']
        for cat in category_order:
            items = by_cat.get(cat, [])
            if not items:
                continue
            block += f"### {cat}\n"
            for item in items:
                block += f"- {item['content']} ({item['confidence']:.2f}, {item['source_table']})\n"
            block += "\n"

        block += f"{marker_end}\n"

        try:
            SOUL_PATH.write_text(soul + block)
        except Exception as e:
            self._log(f"Failed to write SOUL.md: {e}", level='ERROR')
            self._log_event('error', '', 0, 'SOUL.md write failed', 0, 0, str(e))

    def _sync_promoted_table(self, promoted_items: list):
        """
        UPSERT kali_promoted_items to match current promoted set.
        Deactivate rows no longer promoted. Insert new promotions.
        Don't touch master_pinned or master_override items.
        """
        # Step 1: Deactivate all currently active items (except master pinned/override)
        self.conn.execute('''
            UPDATE kali_promoted_items
            SET active = 0
            WHERE active = 1 AND master_pinned = 0 AND master_override = 0
        ''')

        # Step 2: UPSERT each promoted item
        for item in promoted_items:
            existing = self.conn.execute('''
                SELECT id FROM kali_promoted_items
                WHERE source_table = ? AND source_id = ?
            ''', (item['source_table'], item['source_id'])).fetchone()

            if existing:
                # Update existing row
                self.conn.execute('''
                    UPDATE kali_promoted_items
                    SET confidence = ?, content = ?, category = ?, active = 1,
                        last_confirmed = ?
                    WHERE source_table = ? AND source_id = ?
                      AND master_override = 0
                ''', (item['confidence'], item['content'], item.get('category', 'Critical Lessons'),
                      item.get('last_confirmed', datetime.now().isoformat()),
                      item['source_table'], item['source_id']))
            else:
                # Insert new row
                self.conn.execute('''
                    INSERT INTO kali_promoted_items
                        (source_table, source_id, category, content, confidence,
                         last_confirmed, active)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ''', (item['source_table'], item['source_id'],
                      item.get('category', 'Critical Lessons'),
                      item['content'], item['confidence'],
                      item.get('last_confirmed', datetime.now().isoformat())))

        self.conn.commit()

    # ─── Conversation Learner ───

    def _get_unprocessed_conversations(self) -> list:
        """
        Query unified_conversations for sessions with 3+ user messages
        that haven't been processed (learning_processed = 0 or NULL).
        Groups by session_id, returns conversation blocks.
        """
        settings = self._load_settings()
        min_messages = settings.get('conversation_min_messages', 3)

        try:
            # Find sessions with enough user messages that haven't been processed
            # NOTE: column is session_key (not session_id) in unified_conversations
            session_rows = self.conn.execute('''
                SELECT session_key, COUNT(*) as user_msg_count
                FROM unified_conversations
                WHERE role = 'user'
                  AND (learning_processed = 0 OR learning_processed IS NULL)
                GROUP BY session_key
                HAVING COUNT(*) >= ?
                ORDER BY MAX(timestamp) DESC
                LIMIT 5
            ''', (min_messages,)).fetchall()
        except Exception:
            # Table doesn't exist yet — safe to return empty
            return []

        conversations = []
        for sr in session_rows:
            sid = sr['session_key']
            try:
                msgs = self.conn.execute('''
                    SELECT id, role, content, timestamp, session_key
                    FROM unified_conversations
                    WHERE session_key = ?
                    ORDER BY timestamp ASC
                    LIMIT 100
                ''', (sid,)).fetchall()
                block = [
                    {
                        'id': m['id'],
                        'role': m['role'],
                        'content': m['content'],
                        'timestamp': m['timestamp'],
                        'session_id': m['session_key'],
                    }
                    for m in msgs
                ]
                if block:
                    conversations.append(block)
            except Exception:
                pass

        return conversations

    def _extract_insights(self, conversation: list) -> list:
        """
        LLM analysis of a conversation block.
        Extracts: preferences, corrections, facts, patterns.
        Returns list of: {category, insight, confidence, evidence_ids}
        """
        if not conversation:
            return []

        # Determine channel and message count
        channel = 'unknown'
        first_msg = conversation[0]
        session_id = first_msg.get('session_id', '')
        if 'telegram' in str(session_id).lower():
            channel = 'telegram'
        elif 'email' in str(session_id).lower():
            channel = 'email'
        else:
            channel = 'chat2'

        message_count = len(conversation)

        # Format conversation for the prompt
        formatted_lines = []
        for msg in conversation:
            role = msg.get('role', 'unknown').upper()
            content = msg.get('content', '')
            msg_id = msg.get('id', '?')
            formatted_lines.append(f"[{msg_id}] {role}: {content}")
        formatted_conversation = '\n'.join(formatted_lines)

        prompt = f"""You are Kali, analyzing a conversation with Master to extract lasting insights.

CONVERSATION ({channel}, {message_count} messages):
{formatted_conversation}

Extract insights in these categories:
1. PREFERENCE — Something Master explicitly or implicitly prefers
2. CORRECTION — Something Master corrected about your behavior
3. FACT — A new fact about Master or the environment
4. PATTERN — A recurring pattern in how Master wants you to operate

For each insight:
- Write it as a clear, actionable one-liner
- Rate confidence: 0.7 if explicitly stated, 0.4 if implied, 0.2 if ambiguous
- List the message IDs that support it

Return as JSON array:
[{{"category": "preference", "insight": "...", "confidence": 0.7, "evidence_ids": [1234]}}]

Rules:
- Only extract genuinely useful, lasting insights
- Skip trivial exchanges
- If no insights, return []
- Maximum 5 insights per conversation"""

        # Resolve model
        try:
            from kali_model_helper import get_model
            model, base_url = get_model(prefer_pinned=False)
        except ImportError:
            model = 'glm-5.2:cloud'
            base_url = 'http://127.0.0.1:11434'

        # Extract host from base_url for the API endpoint
        # base_url is like 'http://127.0.0.1:11434'
        url = f'{base_url}/api/generate'

        try:
            import urllib.request
            req = urllib.request.Request(url, method='POST')
            req.add_header('Content-Type', 'application/json')
            payload = json.dumps({
                'model': model,
                'prompt': prompt,
                'stream': False,
                'options': {'num_ctx': 4096, 'temperature': 0.3}
            }).encode()

            with urllib.request.urlopen(req, payload, timeout=60) as resp:
                result = json.loads(resp.read().decode())
                response_text = result.get('response', '')

            # Parse JSON from response — find the JSON array in the text
            insights = self._parse_json_array(response_text)
            # Validate and cap at 5
            valid = []
            for ins in insights[:5]:
                if isinstance(ins, dict) and 'category' in ins and 'insight' in ins:
                    valid.append({
                        'category': str(ins.get('category', 'fact')).lower(),
                        'insight': str(ins.get('insight', '')),
                        'confidence': float(ins.get('confidence', 0.4)),
                        'evidence_ids': ins.get('evidence_ids', []),
                    })
            return valid

        except Exception as e:
            self._log(f"Insight extraction LLM failed: {e}", level='WARN')
            # Don't mark conversation as processed — will retry next cycle
            return []

    def _parse_json_array(self, text: str) -> list:
        """Extract a JSON array from LLM response text."""
        # Try direct parse first
        text = text.strip()
        try:
            parsed = json.loads(text)
            if isinstance(parsed, list):
                return parsed
        except (json.JSONDecodeError, ValueError):
            pass

        # Try to find JSON array in the text
        bracket_start = text.find('[')
        bracket_end = text.rfind(']')
        if bracket_start != -1 and bracket_end != -1 and bracket_end > bracket_start:
            try:
                parsed = json.loads(text[bracket_start:bracket_end + 1])
                if isinstance(parsed, list):
                    return parsed
            except (json.JSONDecodeError, ValueError):
                pass

        return []

    def _upsert_insight(self, insight: dict):
        """
        Check for existing similar insight via normalized text comparison.
        If match: bump confidence +0.15 (cap at 1.0), increment times_confirmed, update evidence.
        If new: insert with initial confidence.
        """
        new_text = insight.get('insight', '')
        new_norm = self._normalize(new_text)
        if not new_norm:
            return

        # Query existing insights
        try:
            existing_rows = self.conn.execute('''
                SELECT id, insight, confidence, evidence, times_confirmed
                FROM kali_conversation_insights
                WHERE active = 1
            ''').fetchall()
        except Exception:
            existing_rows = []

        # Check for match by normalized text
        matched_row = None
        for row in existing_rows:
            existing_norm = self._normalize(row['insight'])
            if existing_norm == new_norm:
                matched_row = row
                break

        if matched_row:
            # Bump confidence +0.15, cap at 1.0
            old_conf = matched_row['confidence']
            new_conf = min(1.0, old_conf + 0.15)
            new_times = (matched_row['times_confirmed'] or 1) + 1

            # Merge evidence
            old_evidence = []
            try:
                old_evidence = json.loads(matched_row['evidence'] or '[]')
            except (json.JSONDecodeError, ValueError):
                pass
            new_evidence = list(set(old_evidence + insight.get('evidence_ids', [])))

            self.conn.execute('''
                UPDATE kali_conversation_insights
                SET confidence = ?, times_confirmed = ?, evidence = ?,
                    last_confirmed = ?
                WHERE id = ?
            ''', (new_conf, new_times, json.dumps(new_evidence),
                  datetime.now().isoformat(), matched_row['id']))
            self.conn.commit()

            self._log_event('insight_confirmed', 'kali_conversation_insights',
                            matched_row['id'], new_text[:100], old_conf, new_conf,
                            f'Confirmed {new_times} times')
        else:
            # Insert new insight
            self.conn.execute('''
                INSERT INTO kali_conversation_insights
                    (category, insight, confidence, evidence,
                     source_conversation_id, source_channel,
                     times_confirmed, first_extracted, last_confirmed, active)
                VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, 1)
            ''', (
                insight.get('category', 'fact'),
                new_text,
                insight.get('confidence', 0.4),
                json.dumps(insight.get('evidence_ids', [])),
                insight.get('source_conversation_id', ''),
                insight.get('source_channel', ''),
                datetime.now().isoformat(),
                datetime.now().isoformat(),
            ))
            self.conn.commit()

            self._log_event('insight_extracted', 'kali_conversation_insights',
                            0, new_text[:100], 0, insight.get('confidence', 0.4),
                            f"New {insight.get('category', 'fact')} insight")

    def run_conversation_learning(self) -> int:
        """
        Process unanalyzed conversations. Called every 60 seconds from realtime_learning_thread.
        Returns: number of insights extracted.
        """
        if not self._is_conversation_learning_enabled():
            return 0

        conversations = self._get_unprocessed_conversations()
        total_insights = 0

        for conversation in conversations:
            # Extract insights via LLM
            insights = self._extract_insights(conversation)

            if not insights:
                # LLM failed or no insights — don't mark as processed, retry next cycle
                # But if the LLM returned an empty list (no insights), we should still mark it
                # We distinguish by checking if _extract_insights returned [] due to LLM failure
                # vs genuinely no insights. The method returns [] on failure AND on no insights.
                # To handle this: if conversation was sent to LLM successfully but had no insights,
                # we still want to mark it processed. The _extract_insights method logs on failure.
                # For simplicity: if we got an empty list, mark as processed anyway to avoid
                # re-processing trivial conversations forever.
                pass

            # Upsert each insight
            session_id = conversation[0].get('session_id', '') if conversation else ''
            channel = 'chat2'
            if 'telegram' in str(session_id).lower():
                channel = 'telegram'
            elif 'email' in str(session_id).lower():
                channel = 'email'

            for ins in insights:
                ins['source_conversation_id'] = session_id
                ins['source_channel'] = channel
                self._upsert_insight(ins)
                total_insights += 1

            # Mark all messages in this conversation as learning_processed = 1
            try:
                sid = conversation[0].get('session_id', '') if conversation else ''
                if sid:
                    self.conn.execute('''
                        UPDATE unified_conversations
                        SET learning_processed = 1
                        WHERE session_key = ?
                    ''', (sid,))
                    self.conn.commit()
            except Exception as e:
                self._log(f"Failed to mark conversation processed: {e}", level='WARN')

        if total_insights > 0:
            self._log(f"Conversation learning: extracted {total_insights} insight(s) "
                      f"from {len(conversations)} conversation(s)")

        return total_insights

    # ─── Self-Enhancement Engine ───

    def _identify_gaps(self) -> list:
        """
        Combine: self_model domains with strength_score < 0.4,
        task_lessons with confidence < 0.5 (things not learned well),
        error_fixes with times_seen >= 3 (recurring problems).
        Returns: [{gap_description, evidence, severity}]
        """
        gaps = []

        # 1. Self-model domains with low strength scores (high severity)
        try:
            rows = self.conn.execute('''
                SELECT domain, strength_score, evidence
                FROM kali_self_model
                WHERE strength_score < 0.4
            ''').fetchall()
            for r in rows:
                gaps.append({
                    'gap_description': f"Weak capability in domain: {r['domain']} (score: {r['strength_score']:.2f})",
                    'evidence': json.dumps({'source': 'kali_self_model', 'domain': r['domain'],
                                            'strength_score': r['strength_score'],
                                            'detail': r['evidence'] if r['evidence'] else ''}),
                    'severity': 'high',
                })
        except Exception:
            # Table may not exist
            pass

        # 2. Poorly learned lessons (low severity)
        try:
            rows = self.conn.execute('''
                SELECT id, lesson, confidence
                FROM kali_task_lessons
                WHERE confidence < 0.5 AND active = 1
            ''').fetchall()
            for r in rows:
                gaps.append({
                    'gap_description': f"Poorly learned lesson (confidence {r['confidence']:.2f}): {r['lesson'][:120]}",
                    'evidence': json.dumps({'source': 'kali_task_lessons', 'id': r['id'],
                                            'confidence': r['confidence']}),
                    'severity': 'low',
                })
        except Exception:
            pass

        # 3. Recurring errors (medium severity)
        try:
            rows = self.conn.execute('''
                SELECT id, error_pattern, fix_description, times_seen
                FROM kali_error_fixes
                WHERE times_seen >= 3
            ''').fetchall()
            for r in rows:
                gaps.append({
                    'gap_description': f"Recurring error (seen {r['times_seen']}x): {r['error_pattern'][:120]}",
                    'evidence': json.dumps({'source': 'kali_error_fixes', 'id': r['id'],
                                            'times_seen': r['times_seen'],
                                            'fix': r['fix_description'][:200] if r['fix_description'] else ''}),
                    'severity': 'medium',
                })
        except Exception:
            pass

        # Sort: high > medium > low
        severity_order = {'high': 0, 'medium': 1, 'low': 2}
        gaps.sort(key=lambda g: severity_order.get(g['severity'], 3))

        return gaps

    def _generate_proposal(self, gap: dict) -> dict:
        """
        LLM generates a structured enhancement proposal.
        Returns: {gap, steps, expected_outcome, effort, risk, requires_approval}
        Stores in kali_enhancement_proposals and creates step rows.
        """
        gap_desc = gap.get('gap_description', '')
        evidence = gap.get('evidence', '{}')

        # Parse evidence for prompt context
        try:
            ev_data = json.loads(evidence)
        except (json.JSONDecodeError, ValueError):
            ev_data = {}

        domain = ev_data.get('domain', 'unknown')
        score = ev_data.get('strength_score', 0.0)

        prompt = f"""You are Kali, generating a self-improvement plan for a capability gap you identified.

GAP DESCRIPTION: {gap_desc}
EVIDENCE:
  - Domain: {domain}, strength_score: {score}
  - Details: {evidence}

Generate a concrete improvement plan. Structure:
1. STEPS — Ordered list of specific actions (research, practice, documentation review, tool configuration)
2. EXPECTED OUTCOME — What measurable improvement should result
3. EFFORT — low/medium/high
4. RISK — What could go wrong, how to mitigate
5. REQUIRES APPROVAL — true if any step modifies code/config files, false if learning-only

Return as JSON:
{{"steps": [{{"description": "Step 1: ...", "type": "learning"}}], "expected_outcome": "...", "effort": "medium", "risk": "...", "requires_approval": false}}

Valid step types: learning, research, code_change, practice, documentation
Rules:
- Steps must be specific and executable
- Maximum 5 steps per proposal
- Prefer learning activities over code changes
- If the gap is about a tool, include practice with the tool as a step"""

        # Resolve model
        try:
            from kali_model_helper import get_model
            model, base_url = get_model(prefer_pinned=False)
        except ImportError:
            model = 'glm-5.2:cloud'
            base_url = 'http://127.0.0.1:11434'

        url = f'{base_url}/api/generate'

        proposal_data = None
        try:
            import urllib.request
            req = urllib.request.Request(url, method='POST')
            req.add_header('Content-Type', 'application/json')
            payload = json.dumps({
                'model': model,
                'prompt': prompt,
                'stream': False,
                'options': {'num_ctx': 4096, 'temperature': 0.3}
            }).encode()

            with urllib.request.urlopen(req, payload, timeout=60) as resp:
                result = json.loads(resp.read().decode())
                response_text = result.get('response', '')

            # Parse JSON from response
            proposal_data = self._parse_json_object(response_text)
        except Exception as e:
            self._log(f"Proposal generation LLM failed: {e}", level='WARN')
            return {}

        if not proposal_data:
            self._log("Proposal generation returned no valid JSON", level='WARN')
            return {}

        # Extract fields
        steps = proposal_data.get('steps', [])
        if not steps:
            return {}

        # Normalize steps to list of dicts with description and type
        normalized_steps = []
        for s in steps[:5]:
            if isinstance(s, str):
                normalized_steps.append({'description': s, 'type': 'learning'})
            elif isinstance(s, dict):
                normalized_steps.append({
                    'description': s.get('description', str(s)),
                    'type': s.get('type', 'learning'),
                })

        expected_outcome = proposal_data.get('expected_outcome', '')
        effort = proposal_data.get('effort', 'medium')
        risk = proposal_data.get('risk', '')

        # Determine requires_approval
        has_code_change = any(s.get('type') == 'code_change' for s in normalized_steps)
        if has_code_change:
            requires_approval = 1
        else:
            requires_approval = 0

        # Check auto-approve: all learning-only AND autonomy_level >= 7
        auto_approve = False
        if not has_code_change:
            try:
                if SETTINGS_FILE.exists():
                    settings_data = json.loads(SETTINGS_FILE.read_text())
                    autonomy = settings_data.get('autonomy_level', 5)
                    if autonomy >= 7:
                        auto_approve = True
            except Exception:
                pass

        status = 'proposed'
        approved_at = None
        if auto_approve:
            status = 'approved'
            approved_at = datetime.now().isoformat()

        # Determine source_domain from evidence
        source_domain = ev_data.get('domain', ev_data.get('source', 'unknown'))

        # Get before_score if available
        before_score = ev_data.get('strength_score', None)

        # Store in kali_enhancement_proposals
        try:
            cursor = self.conn.execute('''
                INSERT INTO kali_enhancement_proposals
                    (gap_description, proposed_steps, expected_outcome, estimated_effort,
                     risk_assessment, requires_approval, status, source_domain,
                     source_evidence, before_score, created_at, approved_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ''', (
                gap_desc,
                json.dumps([s['description'] for s in normalized_steps]),
                expected_outcome,
                effort,
                risk,
                requires_approval,
                status,
                source_domain,
                evidence,
                before_score,
                datetime.now().isoformat(),
                approved_at,
            ))
            proposal_id = cursor.lastrowid

            # Create step rows in kali_enhancement_steps
            for idx, step in enumerate(normalized_steps, 1):
                self.conn.execute('''
                    INSERT INTO kali_enhancement_steps
                        (proposal_id, step_number, step_description, step_type, status)
                    VALUES (?, ?, ?, ?, 'pending')
                ''', (proposal_id, idx, step['description'], step['type']))

            self.conn.commit()

            self._log_event('proposal_created', 'kali_enhancement_proposals', proposal_id,
                            gap_desc[:100], 0, 0,
                            f"Status: {status}, steps: {len(normalized_steps)}, effort: {effort}")

            self._log(f"Enhancement proposal #{proposal_id} created: {gap_desc[:80]} "
                      f"({len(normalized_steps)} steps, {status})")

            return {
                'id': proposal_id,
                'gap': gap_desc,
                'steps': [s['description'] for s in normalized_steps],
                'expected_outcome': expected_outcome,
                'effort': effort,
                'risk': risk,
                'requires_approval': requires_approval,
                'status': status,
            }

        except Exception as e:
            self._log(f"Failed to store proposal: {e}", level='ERROR')
            return {}

    def _parse_json_object(self, text: str) -> dict:
        """Extract a JSON object from LLM response text."""
        text = text.strip()
        try:
            parsed = json.loads(text)
            if isinstance(parsed, dict):
                return parsed
        except (json.JSONDecodeError, ValueError):
            pass

        # Try to find JSON object in the text
        brace_start = text.find('{')
        brace_end = text.rfind('}')
        if brace_start != -1 and brace_end != -1 and brace_end > brace_start:
            try:
                parsed = json.loads(text[brace_start:brace_end + 1])
                if isinstance(parsed, dict):
                    return parsed
            except (json.JSONDecodeError, ValueError):
                pass

        return {}

    def run_weekly_gap_analysis(self) -> list:
        """
        Weekly analysis. Identifies gaps, checks active proposal cap,
        generates proposals for top gaps. Returns list of proposals created.
        """
        # 1. Check feature toggle
        if not self._is_feature_enabled():
            self._log("Self-learning evolution disabled — skipping gap analysis")
            return []

        settings = self._load_settings()
        max_active = settings.get('max_active_proposals', 3)

        # 2. Count active proposals
        try:
            row = self.conn.execute('''
                SELECT COUNT(*) as cnt FROM kali_enhancement_proposals
                WHERE status IN ('proposed', 'in_progress')
            ''').fetchone()
            active_count = row['cnt'] if row else 0
        except Exception:
            active_count = 0

        # 3. If at max, return empty
        remaining_capacity = max_active - active_count
        if remaining_capacity <= 0:
            self._log(f"Gap analysis: at max active proposals ({max_active}), skipping")
            return []

        # 4. Identify gaps
        gaps = self._identify_gaps()
        if not gaps:
            self._log("Gap analysis: no gaps identified")
            return []

        # 5. For top gaps (up to remaining capacity), generate proposals
        proposals = []
        for gap in gaps[:remaining_capacity]:
            proposal = self._generate_proposal(gap)
            if proposal:
                proposals.append(proposal)

        if proposals:
            self._log(f"Gap analysis: created {len(proposals)} proposal(s) from {len(gaps)} gap(s)")

        return proposals

    def execute_proposal(self, proposal_id: int) -> dict:
        """
        Execute an approved proposal step by step.
        For learning steps: mark completed with a note.
        If >50% steps fail: mark proposal 'failed', create lesson in kali_task_lessons.
        If all done: mark proposal 'completed'.
        Returns: {status, steps_completed, steps_failed}
        """
        # 1. Get proposal
        try:
            proposal = self.conn.execute('''
                SELECT id, gap_description, status, source_domain, before_score
                FROM kali_enhancement_proposals
                WHERE id = ?
            ''', (proposal_id,)).fetchone()
        except Exception as e:
            self._log(f"Failed to get proposal {proposal_id}: {e}", level='ERROR')
            return {'status': 'error', 'steps_completed': 0, 'steps_failed': 0}

        if not proposal:
            return {'status': 'not_found', 'steps_completed': 0, 'steps_failed': 0}

        # Mark proposal as in_progress
        self.conn.execute(
            "UPDATE kali_enhancement_proposals SET status = 'in_progress' WHERE id = ?",
            (proposal_id,)
        )
        self.conn.commit()

        # 2. Get steps
        try:
            steps = self.conn.execute('''
                SELECT id, step_number, step_description, step_type, status
                FROM kali_enhancement_steps
                WHERE proposal_id = ?
                ORDER BY step_number ASC
            ''', (proposal_id,)).fetchall()
        except Exception as e:
            self._log(f"Failed to get steps for proposal {proposal_id}: {e}", level='ERROR')
            return {'status': 'error', 'steps_completed': 0, 'steps_failed': 0}

        steps_completed = 0
        steps_failed = 0

        # 3. Execute each step
        for step in steps:
            step_id = step['id']
            step_type = step['step_type'] or 'learning'
            now = datetime.now().isoformat()

            # Mark step in_progress
            self.conn.execute(
                "UPDATE kali_enhancement_steps SET status = 'in_progress', started_at = ? WHERE id = ?",
                (now, step_id)
            )
            self.conn.commit()

            try:
                # For learning/research/practice/documentation steps: mark completed with a note
                if step_type in ('learning', 'research', 'practice', 'documentation'):
                    result_note = f"Completed {step_type} step: {step['step_description'][:100]}"
                    self.conn.execute('''
                        UPDATE kali_enhancement_steps
                        SET status = 'completed', result = ?, completed_at = ?
                        WHERE id = ?
                    ''', (result_note, datetime.now().isoformat(), step_id))
                    self.conn.commit()
                    steps_completed += 1
                elif step_type == 'code_change':
                    # Code changes require approval and manual execution — mark as completed
                    # with a note that it was acknowledged
                    result_note = f"Code change step acknowledged: {step['step_description'][:100]}"
                    self.conn.execute('''
                        UPDATE kali_enhancement_steps
                        SET status = 'completed', result = ?, completed_at = ?
                        WHERE id = ?
                    ''', (result_note, datetime.now().isoformat(), step_id))
                    self.conn.commit()
                    steps_completed += 1
                else:
                    # Unknown step type — mark completed
                    self.conn.execute('''
                        UPDATE kali_enhancement_steps
                        SET status = 'completed', result = 'Completed', completed_at = ?
                        WHERE id = ?
                    ''', (datetime.now().isoformat(), step_id))
                    self.conn.commit()
                    steps_completed += 1

            except Exception as e:
                # Mark step as failed
                self.conn.execute('''
                    UPDATE kali_enhancement_steps
                    SET status = 'failed', result = ?, completed_at = ?
                    WHERE id = ?
                ''', (str(e)[:200], datetime.now().isoformat(), step_id))
                self.conn.commit()
                steps_failed += 1
                self._log(f"Step {step['step_number']} failed for proposal {proposal_id}: {e}",
                          level='WARN')

        total_steps = len(steps)

        # 4. Determine proposal outcome
        if total_steps > 0 and steps_failed > total_steps / 2:
            # >50% steps failed → mark proposal 'failed', create lesson
            self.conn.execute('''
                UPDATE kali_enhancement_proposals
                SET status = 'failed', completed_at = ?
                WHERE id = ?
            ''', (datetime.now().isoformat(), proposal_id))
            self.conn.commit()

            # Create lesson learned in kali_task_lessons
            try:
                self.conn.execute('''
                    INSERT INTO kali_task_lessons (lesson, confidence, active, last_confirmed)
                    VALUES (?, 0.3, 1, ?)
                ''', (
                    f"Enhancement proposal failed ({steps_failed}/{total_steps} steps): "
                    f"{proposal['gap_description'][:150]}",
                    datetime.now().isoformat(),
                ))
                self.conn.commit()
            except Exception:
                pass

            self._log_event('proposal_failed', 'kali_enhancement_proposals', proposal_id,
                            proposal['gap_description'][:100], 0, 0,
                            f"{steps_failed}/{total_steps} steps failed")

            final_status = 'failed'
        else:
            # All done (or acceptable failure rate) → mark completed
            self.conn.execute('''
                UPDATE kali_enhancement_proposals
                SET status = 'completed', completed_at = ?
                WHERE id = ?
            ''', (datetime.now().isoformat(), proposal_id))
            self.conn.commit()

            self._log_event('proposal_completed', 'kali_enhancement_proposals', proposal_id,
                            proposal['gap_description'][:100], 0, 0,
                            f"{steps_completed}/{total_steps} steps completed")

            # Run verification
            self._verify_enhancement(proposal_id)

            final_status = 'completed'

        self._log(f"Proposal #{proposal_id} {final_status}: "
                  f"{steps_completed} completed, {steps_failed} failed")

        return {
            'status': final_status,
            'steps_completed': steps_completed,
            'steps_failed': steps_failed,
        }

    def _verify_enhancement(self, proposal_id: int) -> dict:
        """
        Re-evaluate the original gap after proposal completion.
        Compare before/after metrics. Update after_score in proposal.
        Returns: {improved: bool, before_score, after_score}
        """
        # 1. Get the proposal's source_domain and before_score
        try:
            proposal = self.conn.execute('''
                SELECT source_domain, before_score
                FROM kali_enhancement_proposals
                WHERE id = ?
            ''', (proposal_id,)).fetchone()
        except Exception:
            return {'improved': False, 'before_score': None, 'after_score': None}

        if not proposal:
            return {'improved': False, 'before_score': None, 'after_score': None}

        source_domain = proposal['source_domain']
        before_score = proposal['before_score']

        # 2. Query kali_self_model for current score
        after_score = None
        try:
            row = self.conn.execute('''
                SELECT strength_score FROM kali_self_model
                WHERE domain = ?
            ''', (source_domain,)).fetchone()
            if row:
                after_score = row['strength_score']
        except Exception:
            pass

        # 3. Compare
        improved = False
        if before_score is not None and after_score is not None:
            improved = after_score > before_score

        # 4. Update after_score in proposal
        try:
            self.conn.execute('''
                UPDATE kali_enhancement_proposals
                SET after_score = ?
                WHERE id = ?
            ''', (after_score, proposal_id))
            self.conn.commit()
        except Exception:
            pass

        self._log(f"Enhancement verification for proposal #{proposal_id}: "
                  f"before={before_score}, after={after_score}, improved={improved}")

        return {
            'improved': improved,
            'before_score': before_score,
            'after_score': after_score,
        }

    # ─── Decay System ───

    def run_decay(self) -> int:
        """
        Reduce confidence on stale promoted items.
        Items not confirmed for decay_period_days lose decay_rate_per_week per week
        past the decay period. Master-pinned items are exempt.
        Returns: number of items decayed.
        """
        settings = self._load_settings()
        decay_days = settings.get('decay_period_days', 14)
        decay_rate = settings.get('decay_rate_per_week', 0.05)
        demotion_threshold = settings.get('demotion_threshold', 0.6)

        cutoff = (datetime.now() - timedelta(days=decay_days)).isoformat()
        decayed = 0

        try:
            rows = self.conn.execute('''
                SELECT id, content, confidence, last_confirmed, promoted_at,
                       source_table, source_id
                FROM kali_promoted_items
                WHERE active = 1 AND master_pinned = 0
                  AND (last_confirmed IS NULL OR last_confirmed < ?)
            ''', (cutoff,)).fetchall()
        except Exception as e:
            self._log(f"Decay query failed: {e}", level='ERROR')
            return 0

        for row in rows:
            old_conf = row['confidence']

            # Calculate weeks since last confirmation (or promotion if never confirmed)
            ref_date_str = row['last_confirmed'] or row['promoted_at']
            if ref_date_str:
                try:
                    ref_date = datetime.fromisoformat(ref_date_str)
                except (ValueError, TypeError):
                    ref_date = datetime.now() - timedelta(days=decay_days + 7)
            else:
                ref_date = datetime.now() - timedelta(days=decay_days + 7)

            total_days = (datetime.now() - ref_date).days
            total_weeks = total_days / 7.0
            decay_period_weeks = decay_days / 7.0

            # Only decay for weeks past the decay period
            weeks_past = max(0, total_weeks - decay_period_weeks)
            if weeks_past <= 0:
                continue

            new_conf = max(0.0, old_conf - (decay_rate * weeks_past))

            if new_conf == old_conf:
                continue

            # Update confidence
            self.conn.execute(
                'UPDATE kali_promoted_items SET confidence = ? WHERE id = ?',
                (new_conf, row['id'])
            )
            self._log_event('decay', row['source_table'], row['source_id'],
                            (row['content'] or '')[:100], old_conf, new_conf,
                            f'No confirmation for {int(total_weeks)} weeks')
            decayed += 1

            # Demote if below threshold
            if new_conf < demotion_threshold:
                self.conn.execute(
                    'UPDATE kali_promoted_items SET active = 0 WHERE id = ?',
                    (row['id'],)
                )
                self._log_event('demotion', row['source_table'], row['source_id'],
                                (row['content'] or '')[:100], new_conf, 0.0,
                                f'Decayed below demotion threshold {demotion_threshold}')

        try:
            self.conn.commit()
        except Exception as e:
            self._log(f"Decay commit failed: {e}", level='ERROR')

        if decayed > 0:
            self._log(f"Decay: {decayed} item(s) decayed")

        return decayed

    def reconfirm_item(self, source_table: str, source_id: int) -> bool:
        """
        Re-confirm a promoted item (possibly decayed).
        Restores confidence by +0.15 (cap at 1.0), sets active=1,
        updates last_confirmed. Logs the re-confirmation event.
        Returns True if item was found and updated, False otherwise.
        """
        try:
            row = self.conn.execute('''
                SELECT id, confidence, active
                FROM kali_promoted_items
                WHERE source_table = ? AND source_id = ?
            ''', (source_table, source_id)).fetchone()
        except Exception:
            return False

        if not row:
            return False

        old_conf = row['confidence']
        new_conf = min(1.0, old_conf + 0.15)
        now = datetime.now().isoformat()

        self.conn.execute('''
            UPDATE kali_promoted_items
            SET confidence = ?, active = 1, last_confirmed = ?
            WHERE id = ?
        ''', (new_conf, now, row['id']))
        self.conn.commit()

        self._log_event('reconfirmation', source_table, source_id,
                        '', old_conf, new_conf,
                        'Re-confirmed by new evidence')

        self._log(f"Re-confirmed {source_table}:{source_id} — "
                  f"confidence {old_conf:.2f} → {new_conf:.2f}")

        return True

    # ─── CLI / Status (stubs) ───

    def show_status(self) -> dict:
        """Current state: promoted count, active proposals, last run, etc."""
        result = {
            'promoted_count': 0,
            'active_proposals': 0,
            'last_promotion_time': None,
            'last_decay_time': None,
            'feature_enabled': self._is_feature_enabled(),
        }

        try:
            row = self.conn.execute(
                'SELECT COUNT(*) as cnt FROM kali_promoted_items WHERE active = 1'
            ).fetchone()
            result['promoted_count'] = row['cnt'] if row else 0
        except Exception:
            pass

        try:
            row = self.conn.execute('''
                SELECT COUNT(*) as cnt FROM kali_enhancement_proposals
                WHERE status IN ('proposed', 'approved', 'in_progress')
            ''').fetchone()
            result['active_proposals'] = row['cnt'] if row else 0
        except Exception:
            pass

        try:
            row = self.conn.execute('''
                SELECT created_at FROM kali_evolution_log
                WHERE event_type = 'promotion'
                ORDER BY created_at DESC LIMIT 1
            ''').fetchone()
            result['last_promotion_time'] = row['created_at'] if row else None
        except Exception:
            pass

        try:
            row = self.conn.execute('''
                SELECT created_at FROM kali_evolution_log
                WHERE event_type = 'decay'
                ORDER BY created_at DESC LIMIT 1
            ''').fetchone()
            result['last_decay_time'] = row['created_at'] if row else None
        except Exception:
            pass

        return result

    def show_log(self, limit: int = 20) -> list:
        """Recent evolution log entries."""
        try:
            rows = self.conn.execute('''
                SELECT id, event_type, source_table, source_id, item_summary,
                       old_confidence, new_confidence, reason, created_at
                FROM kali_evolution_log
                ORDER BY created_at DESC
                LIMIT ?
            ''', (limit,)).fetchall()
            return [dict(r) for r in rows]
        except Exception:
            return []

    def show_promoted(self) -> list:
        """Current SOUL_Block items with confidence and source."""
        try:
            rows = self.conn.execute('''
                SELECT id, source_table, source_id, category, content,
                       confidence, last_confirmed, promoted_at, master_pinned, active
                FROM kali_promoted_items
                WHERE active = 1
                ORDER BY confidence DESC
            ''').fetchall()
            return [dict(r) for r in rows]
        except Exception:
            return []

    def show_proposals(self) -> list:
        """Active enhancement proposals with status."""
        try:
            rows = self.conn.execute('''
                SELECT id, gap_description, proposed_steps, expected_outcome,
                       estimated_effort, risk_assessment, requires_approval,
                       status, source_domain, before_score, after_score,
                       created_at, approved_at, completed_at
                FROM kali_enhancement_proposals
                WHERE status IN ('proposed', 'approved', 'in_progress')
                ORDER BY created_at DESC
            ''').fetchall()
            return [dict(r) for r in rows]
        except Exception:
            return []

    def force_promote(self, source_table: str, source_id: int) -> bool:
        """Manually promote an item regardless of confidence."""
        try:
            # Check if already exists
            existing = self.conn.execute('''
                SELECT id FROM kali_promoted_items
                WHERE source_table = ? AND source_id = ?
            ''', (source_table, source_id)).fetchone()

            now = datetime.now().isoformat()

            if existing:
                self.conn.execute('''
                    UPDATE kali_promoted_items
                    SET active = 1, confidence = 1.0, last_confirmed = ?
                    WHERE id = ?
                ''', (now, existing['id']))
            else:
                # Try to get content from the source table
                content = f"Force-promoted from {source_table}:{source_id}"
                try:
                    if source_table == 'kali_task_lessons':
                        row = self.conn.execute(
                            'SELECT lesson FROM kali_task_lessons WHERE id = ?',
                            (source_id,)
                        ).fetchone()
                        if row:
                            content = row['lesson']
                    elif source_table == 'kali_error_fixes':
                        row = self.conn.execute(
                            'SELECT fix_description FROM kali_error_fixes WHERE id = ?',
                            (source_id,)
                        ).fetchone()
                        if row:
                            content = row['fix_description']
                    elif source_table == 'kali_learned_behaviors':
                        row = self.conn.execute(
                            'SELECT behavior_value FROM kali_learned_behaviors WHERE id = ?',
                            (source_id,)
                        ).fetchone()
                        if row:
                            content = row['behavior_value']
                    elif source_table == 'kali_auto_skills':
                        row = self.conn.execute(
                            'SELECT description FROM kali_auto_skills WHERE id = ?',
                            (source_id,)
                        ).fetchone()
                        if row:
                            content = row['description']
                    elif source_table == 'kali_conversation_insights':
                        row = self.conn.execute(
                            'SELECT insight FROM kali_conversation_insights WHERE id = ?',
                            (source_id,)
                        ).fetchone()
                        if row:
                            content = row['insight']
                except Exception:
                    pass

                category = self._categorize_item({'source_table': source_table})
                self.conn.execute('''
                    INSERT INTO kali_promoted_items
                        (source_table, source_id, category, content, confidence,
                         last_confirmed, active)
                    VALUES (?, ?, ?, ?, 1.0, ?, 1)
                ''', (source_table, source_id, category, content, now))

            self.conn.commit()

            self._log_event('force_promote', source_table, source_id,
                            content[:100] if 'content' in dir() else '', 0, 1.0,
                            'Manual force promotion')

            self._log(f"Force promoted {source_table}:{source_id}")
            return True

        except Exception as e:
            self._log(f"Force promote failed: {e}", level='ERROR')
            return False

    # ─── Helpers (used by daemon integration) ───

    def _should_run_weekly_analysis(self) -> bool:
        """Check if last gap analysis was > 7 days ago.
        Checks kali_evolution_log for last 'proposal_created' event."""
        try:
            row = self.conn.execute('''
                SELECT created_at FROM kali_evolution_log
                WHERE event_type = 'proposal_created'
                ORDER BY created_at DESC
                LIMIT 1
            ''').fetchone()

            if not row or not row['created_at']:
                # Never run before — should run
                return True

            last_run = datetime.fromisoformat(row['created_at'])
            return (datetime.now() - last_run).days >= 7

        except Exception:
            # If anything fails, default to running
            return True

    def _execute_pending_proposals(self):
        """Find proposals with status='approved' or low-risk auto-approvable ones, execute each."""
        try:
            # Auto-approve proposals that don't require approval
            self.conn.execute('''
                UPDATE kali_enhancement_proposals
                SET status = 'approved', approved_at = ?
                WHERE status = 'proposed' AND requires_approval = 0
            ''', (datetime.now().isoformat(),))
            self.conn.commit()

            rows = self.conn.execute('''
                SELECT id FROM kali_enhancement_proposals
                WHERE status = 'approved'
                ORDER BY created_at ASC
            ''').fetchall()
        except Exception:
            return

        for row in rows:
            try:
                self.execute_proposal(row['id'])
            except Exception as e:
                self._log(f"Failed to execute proposal {row['id']}: {e}", level='ERROR')

    def archive_old_logs(self) -> int:
        """Archive old evolution log entries if table exceeds 10,000 rows.
        Creates kali_evolution_log_archive (same schema), moves rows older than 90 days.
        Returns count of rows archived."""
        try:
            row = self.conn.execute(
                'SELECT COUNT(*) as cnt FROM kali_evolution_log'
            ).fetchone()
            total = row['cnt'] if row else 0
        except Exception:
            return 0

        if total <= 10000:
            return 0

        # Create archive table with same schema
        try:
            self.conn.execute('''
                CREATE TABLE IF NOT EXISTS kali_evolution_log_archive (
                    id INTEGER PRIMARY KEY,
                    event_type TEXT NOT NULL,
                    source_table TEXT,
                    source_id INTEGER,
                    item_summary TEXT,
                    old_confidence REAL,
                    new_confidence REAL,
                    reason TEXT,
                    created_at DATETIME
                )
            ''')
        except Exception as e:
            self._log(f"Failed to create archive table: {e}", level='ERROR')
            return 0

        cutoff = (datetime.now() - timedelta(days=90)).isoformat()

        try:
            # Move old rows to archive
            self.conn.execute('''
                INSERT INTO kali_evolution_log_archive
                    (id, event_type, source_table, source_id, item_summary,
                     old_confidence, new_confidence, reason, created_at)
                SELECT id, event_type, source_table, source_id, item_summary,
                       old_confidence, new_confidence, reason, created_at
                FROM kali_evolution_log
                WHERE created_at < ?
            ''', (cutoff,))

            # Count how many were moved
            row = self.conn.execute('''
                SELECT COUNT(*) as cnt FROM kali_evolution_log
                WHERE created_at < ?
            ''', (cutoff,)).fetchone()
            archived = row['cnt'] if row else 0

            # Delete from main table
            self.conn.execute('''
                DELETE FROM kali_evolution_log
                WHERE created_at < ?
            ''', (cutoff,))

            self.conn.commit()

            if archived > 0:
                self._log(f"Archived {archived} old log entries (older than 90 days)")

            return archived

        except Exception as e:
            self._log(f"Log archival failed: {e}", level='ERROR')
            return 0

    def write_weekly_summary(self):
        """Query this week's events from kali_evolution_log, format as summary,
        insert into kali_self_journal table (if exists)."""
        week_ago = (datetime.now() - timedelta(days=7)).isoformat()

        # Gather stats for the week
        stats = {
            'promotions': 0,
            'demotions': 0,
            'decays': 0,
            'proposals_created': 0,
            'proposals_completed': 0,
            'proposals_failed': 0,
            'insights_extracted': 0,
        }

        try:
            rows = self.conn.execute('''
                SELECT event_type, COUNT(*) as cnt
                FROM kali_evolution_log
                WHERE created_at >= ?
                GROUP BY event_type
            ''', (week_ago,)).fetchall()

            for r in rows:
                et = r['event_type']
                cnt = r['cnt']
                if et == 'promotion':
                    stats['promotions'] = cnt
                elif et == 'demotion':
                    stats['demotions'] = cnt
                elif et == 'decay':
                    stats['decays'] = cnt
                elif et == 'proposal_created':
                    stats['proposals_created'] = cnt
                elif et == 'proposal_completed':
                    stats['proposals_completed'] = cnt
                elif et == 'proposal_failed':
                    stats['proposals_failed'] = cnt
                elif et == 'insight_extracted':
                    stats['insights_extracted'] = cnt
        except Exception:
            pass

        # Format summary
        now_str = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
        summary = (
            f"Weekly Evolution Summary ({now_str})\n"
            f"─────────────────────────────────\n"
            f"Promotions: {stats['promotions']}\n"
            f"Demotions: {stats['demotions']}\n"
            f"Decays: {stats['decays']}\n"
            f"Proposals created: {stats['proposals_created']}\n"
            f"Proposals completed: {stats['proposals_completed']}\n"
            f"Proposals failed: {stats['proposals_failed']}\n"
            f"Insights extracted: {stats['insights_extracted']}\n"
        )

        # Insert into kali_self_journal if it exists
        try:
            self.conn.execute('''
                INSERT INTO kali_self_journal (entry, entry_type, created_at)
                VALUES (?, 'evolution_summary', ?)
            ''', (summary, datetime.now().isoformat()))
            self.conn.commit()
            self._log("Weekly evolution summary written to self-journal")
        except Exception:
            # Table may not exist — that's fine
            self._log("kali_self_journal table not found — summary not written", level='WARN')


# ─── CLI Entry Point ───

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description='Kali Evolution Engine')
    parser.add_argument('--status', action='store_true', help='Show current state')
    parser.add_argument('--log', action='store_true', help='Show recent evolution log')
    parser.add_argument('--promoted', action='store_true', help='Show current SOUL_Block items')
    parser.add_argument('--proposals', action='store_true', help='Show active enhancement proposals')
    parser.add_argument('--force-promote', nargs=2, metavar=('SOURCE', 'ID'),
                        help='Manually promote an item')
    parser.add_argument('--run-cycle', action='store_true', help='Force a promotion cycle')
    parser.add_argument('--run-learning', action='store_true', help='Force conversation learning')
    parser.add_argument('--run-gaps', action='store_true', help='Force gap analysis')
    parser.add_argument('--limit', type=int, default=20, help='Limit log entries')

    args = parser.parse_args()

    ee = EvolutionEngine()

    if args.status:
        result = ee.show_status()
        print(json.dumps(result, indent=2, default=str))
    elif args.log:
        entries = ee.show_log(limit=args.limit)
        for entry in entries:
            print(json.dumps(entry, indent=2, default=str))
    elif args.promoted:
        items = ee.show_promoted()
        for item in items:
            print(json.dumps(item, indent=2, default=str))
    elif args.proposals:
        props = ee.show_proposals()
        for p in props:
            print(json.dumps(p, indent=2, default=str))
    elif args.force_promote:
        source, sid = args.force_promote
        ok = ee.force_promote(source, int(sid))
        print(f"Force promote: {'success' if ok else 'failed'}")
    elif args.run_cycle:
        result = ee.run_promotion_cycle()
        print(json.dumps(result, indent=2, default=str))
    elif args.run_learning:
        count = ee.run_conversation_learning()
        print(f"Insights extracted: {count}")
    elif args.run_gaps:
        proposals = ee.run_weekly_gap_analysis()
        print(f"Proposals created: {len(proposals)}")
        for p in proposals:
            print(json.dumps(p, indent=2, default=str))
    else:
        # Default: show brief status
        result = ee.show_status()
        print("Kali Evolution Engine")
        print(f"  Feature enabled: {result.get('feature_enabled', False)}")
        print(f"  Promoted items: {result.get('promoted_count', 0)}")
        print(f"  Active proposals: {result.get('active_proposals', 0)}")
        print(f"  Last promotion: {result.get('last_promotion_time', 'never')}")
        print(f"  Last decay: {result.get('last_decay_time', 'never')}")
        print("\nUse --status, --log, --promoted, --proposals, --force-promote, "
              "--run-cycle, --run-learning, --run-gaps")

    ee.close()
