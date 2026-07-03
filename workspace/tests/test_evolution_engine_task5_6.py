#!/usr/bin/env python3
"""
Unit tests for EvolutionEngine Task 5 (Conversation Learner) and Task 6 (Decay System).
"""

import os
import sys
import json
import pytest
from pathlib import Path
from datetime import datetime, timedelta
from unittest.mock import patch, MagicMock

# Add workspace to path
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from kali_evolution_engine import EvolutionEngine


@pytest.fixture
def engine(tmp_path):
    """Create an EvolutionEngine with a temp database."""
    db_path = tmp_path / "test_memory.db"
    ee = EvolutionEngine(db_path=db_path)
    yield ee
    ee.close()


@pytest.fixture
def engine_with_conversations(engine):
    """Engine with a unified_conversations table populated for testing."""
    conn = engine.conn
    conn.execute('''
        CREATE TABLE IF NOT EXISTS unified_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id TEXT,
            role TEXT,
            content TEXT,
            timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
            channel TEXT DEFAULT 'chat2',
            learning_processed INTEGER DEFAULT 0
        )
    ''')
    # Session with 4 user messages — should be picked up
    for i in range(4):
        conn.execute('''
            INSERT INTO unified_conversations (session_id, role, content, timestamp)
            VALUES (?, ?, ?, ?)
        ''', ('session-abc', 'user', f'User message {i}',
              (datetime.now() - timedelta(hours=4-i)).isoformat()))
        conn.execute('''
            INSERT INTO unified_conversations (session_id, role, content, timestamp)
            VALUES (?, ?, ?, ?)
        ''', ('session-abc', 'assistant', f'Assistant reply {i}',
              (datetime.now() - timedelta(hours=4-i, minutes=-5)).isoformat()))

    # Session with only 1 user message — should be skipped
    conn.execute('''
        INSERT INTO unified_conversations (session_id, role, content, timestamp)
        VALUES (?, ?, ?, ?)
    ''', ('session-short', 'user', 'Hello',
          datetime.now().isoformat()))
    conn.execute('''
        INSERT INTO unified_conversations (session_id, role, content, timestamp)
        VALUES (?, ?, ?, ?)
    ''', ('session-short', 'assistant', 'Hi there!',
          datetime.now().isoformat()))

    # Already processed session with 3 user messages
    for i in range(3):
        conn.execute('''
            INSERT INTO unified_conversations (session_id, role, content, timestamp, learning_processed)
            VALUES (?, ?, ?, ?, 1)
        ''', ('session-done', 'user', f'Done msg {i}',
              datetime.now().isoformat()))

    conn.commit()
    return engine


@pytest.fixture
def engine_with_promoted(engine):
    """Engine with promoted items for decay testing."""
    conn = engine.conn
    now = datetime.now()

    # Item confirmed recently — should NOT decay
    conn.execute('''
        INSERT INTO kali_promoted_items
            (source_table, source_id, category, content, confidence,
             last_confirmed, promoted_at, master_pinned, active)
        VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1)
    ''', ('kali_task_lessons', 1, 'Critical Lessons', 'Recent item',
          0.9, now.isoformat(), now.isoformat()))

    # Item not confirmed for 21 days — should decay
    old_date = (now - timedelta(days=21)).isoformat()
    conn.execute('''
        INSERT INTO kali_promoted_items
            (source_table, source_id, category, content, confidence,
             last_confirmed, promoted_at, master_pinned, active)
        VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1)
    ''', ('kali_error_fixes', 2, 'Error Prevention', 'Stale item',
          0.85, old_date, old_date))

    # Master-pinned item, old — should NOT decay
    conn.execute('''
        INSERT INTO kali_promoted_items
            (source_table, source_id, category, content, confidence,
             last_confirmed, promoted_at, master_pinned, active)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1)
    ''', ('kali_learned_behaviors', 3, 'Behavioral Insights', 'Pinned item',
          0.88, old_date, old_date))

    # Item with very low confidence after decay — should be demoted
    very_old = (now - timedelta(days=60)).isoformat()
    conn.execute('''
        INSERT INTO kali_promoted_items
            (source_table, source_id, category, content, confidence,
             last_confirmed, promoted_at, master_pinned, active)
        VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1)
    ''', ('kali_auto_skills', 4, 'Proven Workflows', 'Very stale item',
          0.65, very_old, very_old))

    conn.commit()
    return engine


# ─── Task 5.1: _get_unprocessed_conversations ───

class TestGetUnprocessedConversations:

    def test_returns_sessions_with_enough_user_messages(self, engine_with_conversations):
        convos = engine_with_conversations._get_unprocessed_conversations()
        assert len(convos) == 1
        assert convos[0][0]['session_id'] == 'session-abc'

    def test_skips_sessions_below_min_messages(self, engine_with_conversations):
        convos = engine_with_conversations._get_unprocessed_conversations()
        session_ids = [c[0]['session_id'] for c in convos]
        assert 'session-short' not in session_ids

    def test_skips_already_processed_sessions(self, engine_with_conversations):
        convos = engine_with_conversations._get_unprocessed_conversations()
        session_ids = [c[0]['session_id'] for c in convos]
        assert 'session-done' not in session_ids

    def test_returns_empty_when_no_table(self, engine):
        # No unified_conversations table — should return empty, not crash
        convos = engine._get_unprocessed_conversations()
        assert convos == []

    def test_conversation_block_contains_all_messages(self, engine_with_conversations):
        convos = engine_with_conversations._get_unprocessed_conversations()
        assert len(convos) == 1
        block = convos[0]
        # 4 user + 4 assistant = 8 messages
        assert len(block) == 8

    def test_message_dict_has_required_keys(self, engine_with_conversations):
        convos = engine_with_conversations._get_unprocessed_conversations()
        msg = convos[0][0]
        assert 'id' in msg
        assert 'role' in msg
        assert 'content' in msg
        assert 'timestamp' in msg
        assert 'session_id' in msg


# ─── Task 5.2: _extract_insights ───

class TestExtractInsights:

    def test_returns_empty_for_empty_conversation(self, engine):
        result = engine._extract_insights([])
        assert result == []

    @patch('urllib.request.urlopen')
    def test_parses_valid_llm_response(self, mock_urlopen, engine):
        mock_response = MagicMock()
        mock_response.read.return_value = json.dumps({
            'response': json.dumps([
                {"category": "preference", "insight": "Master likes brief messages",
                 "confidence": 0.7, "evidence_ids": [1, 2]}
            ])
        }).encode()
        mock_response.__enter__ = lambda s: s
        mock_response.__exit__ = MagicMock(return_value=False)
        mock_urlopen.return_value = mock_response

        conversation = [
            {'id': 1, 'role': 'user', 'content': 'Keep it short', 'timestamp': '2026-01-01', 'session_id': 'test'},
            {'id': 2, 'role': 'assistant', 'content': 'OK', 'timestamp': '2026-01-01', 'session_id': 'test'},
            {'id': 3, 'role': 'user', 'content': 'Good', 'timestamp': '2026-01-01', 'session_id': 'test'},
        ]
        result = engine._extract_insights(conversation)
        assert len(result) == 1
        assert result[0]['category'] == 'preference'
        assert result[0]['confidence'] == 0.7

    @patch('urllib.request.urlopen')
    def test_returns_empty_on_llm_failure(self, mock_urlopen, engine):
        mock_urlopen.side_effect = Exception("Connection refused")
        conversation = [
            {'id': 1, 'role': 'user', 'content': 'Hello', 'timestamp': '2026-01-01', 'session_id': 'test'},
        ]
        result = engine._extract_insights(conversation)
        assert result == []

    @patch('urllib.request.urlopen')
    def test_caps_at_5_insights(self, mock_urlopen, engine):
        insights = [
            {"category": "fact", "insight": f"Fact {i}", "confidence": 0.5, "evidence_ids": []}
            for i in range(8)
        ]
        mock_response = MagicMock()
        mock_response.read.return_value = json.dumps({
            'response': json.dumps(insights)
        }).encode()
        mock_response.__enter__ = lambda s: s
        mock_response.__exit__ = MagicMock(return_value=False)
        mock_urlopen.return_value = mock_response

        conversation = [
            {'id': 1, 'role': 'user', 'content': 'Test', 'timestamp': '2026-01-01', 'session_id': 'test'},
        ]
        result = engine._extract_insights(conversation)
        assert len(result) <= 5


# ─── Task 5.3: _upsert_insight ───

class TestUpsertInsight:

    def test_inserts_new_insight(self, engine):
        insight = {
            'category': 'preference',
            'insight': 'Master prefers dark mode',
            'confidence': 0.7,
            'evidence_ids': [10, 20],
            'source_conversation_id': 'sess-1',
            'source_channel': 'chat2',
        }
        engine._upsert_insight(insight)

        row = engine.conn.execute(
            'SELECT * FROM kali_conversation_insights WHERE insight = ?',
            ('Master prefers dark mode',)
        ).fetchone()
        assert row is not None
        assert row['confidence'] == 0.7
        assert row['times_confirmed'] == 1

    def test_bumps_confidence_on_duplicate(self, engine):
        insight1 = {
            'category': 'preference',
            'insight': 'Master prefers dark mode',
            'confidence': 0.7,
            'evidence_ids': [10],
            'source_conversation_id': 'sess-1',
            'source_channel': 'chat2',
        }
        engine._upsert_insight(insight1)

        # Same insight again (normalized match)
        insight2 = {
            'category': 'preference',
            'insight': 'Master prefers dark mode',
            'confidence': 0.4,
            'evidence_ids': [30],
            'source_conversation_id': 'sess-2',
            'source_channel': 'chat2',
        }
        engine._upsert_insight(insight2)

        rows = engine.conn.execute(
            'SELECT * FROM kali_conversation_insights WHERE category = ?',
            ('preference',)
        ).fetchall()
        assert len(rows) == 1
        assert rows[0]['confidence'] == pytest.approx(0.85)
        assert rows[0]['times_confirmed'] == 2

    def test_confidence_capped_at_1(self, engine):
        insight = {
            'category': 'fact',
            'insight': 'Master lives in NYC',
            'confidence': 0.95,
            'evidence_ids': [1],
            'source_conversation_id': 'sess-1',
            'source_channel': 'chat2',
        }
        engine._upsert_insight(insight)
        # Confirm again — 0.95 + 0.15 should cap at 1.0
        engine._upsert_insight(insight)

        row = engine.conn.execute(
            'SELECT confidence FROM kali_conversation_insights WHERE insight = ?',
            ('Master lives in NYC',)
        ).fetchone()
        assert row['confidence'] == pytest.approx(1.0)

    def test_empty_insight_ignored(self, engine):
        engine._upsert_insight({'category': 'fact', 'insight': '', 'confidence': 0.5, 'evidence_ids': []})
        count = engine.conn.execute('SELECT COUNT(*) FROM kali_conversation_insights').fetchone()[0]
        assert count == 0

    def test_merges_evidence_ids(self, engine):
        engine._upsert_insight({
            'category': 'pattern', 'insight': 'Master works late',
            'confidence': 0.5, 'evidence_ids': [1, 2],
            'source_conversation_id': 's1', 'source_channel': 'chat2',
        })
        engine._upsert_insight({
            'category': 'pattern', 'insight': 'Master works late',
            'confidence': 0.5, 'evidence_ids': [3, 4],
            'source_conversation_id': 's2', 'source_channel': 'chat2',
        })
        row = engine.conn.execute(
            'SELECT evidence FROM kali_conversation_insights WHERE insight = ?',
            ('Master works late',)
        ).fetchone()
        evidence = json.loads(row['evidence'])
        assert set(evidence) == {1, 2, 3, 4}


# ─── Task 5.4: run_conversation_learning ───

class TestRunConversationLearning:

    @patch.object(EvolutionEngine, '_is_conversation_learning_enabled', return_value=False)
    def test_returns_zero_when_disabled(self, mock_enabled, engine):
        result = engine.run_conversation_learning()
        assert result == 0

    @patch.object(EvolutionEngine, '_is_conversation_learning_enabled', return_value=True)
    @patch.object(EvolutionEngine, '_extract_insights', return_value=[
        {'category': 'preference', 'insight': 'Likes short replies',
         'confidence': 0.7, 'evidence_ids': [1]}
    ])
    def test_processes_conversations_and_marks_done(self, mock_extract, mock_enabled,
                                                     engine_with_conversations):
        ee = engine_with_conversations
        count = ee.run_conversation_learning()
        assert count == 1

        # Verify conversation marked as processed
        row = ee.conn.execute('''
            SELECT learning_processed FROM unified_conversations
            WHERE session_id = 'session-abc' LIMIT 1
        ''').fetchone()
        assert row['learning_processed'] == 1

    @patch.object(EvolutionEngine, '_is_conversation_learning_enabled', return_value=True)
    @patch.object(EvolutionEngine, '_extract_insights', return_value=[])
    def test_marks_processed_even_with_no_insights(self, mock_extract, mock_enabled,
                                                    engine_with_conversations):
        ee = engine_with_conversations
        count = ee.run_conversation_learning()
        assert count == 0

        # Still marked as processed
        row = ee.conn.execute('''
            SELECT learning_processed FROM unified_conversations
            WHERE session_id = 'session-abc' LIMIT 1
        ''').fetchone()
        assert row['learning_processed'] == 1


# ─── Task 6.1: run_decay ───

class TestRunDecay:

    def test_decays_stale_items(self, engine_with_promoted):
        ee = engine_with_promoted
        decayed = ee.run_decay()
        assert decayed >= 1

        # Check the stale item (source_id=2) had confidence reduced
        row = ee.conn.execute(
            'SELECT confidence FROM kali_promoted_items WHERE source_id = 2'
        ).fetchone()
        assert row['confidence'] < 0.85

    def test_does_not_decay_recent_items(self, engine_with_promoted):
        ee = engine_with_promoted
        ee.run_decay()

        row = ee.conn.execute(
            'SELECT confidence FROM kali_promoted_items WHERE source_id = 1'
        ).fetchone()
        assert row['confidence'] == pytest.approx(0.9)

    def test_does_not_decay_pinned_items(self, engine_with_promoted):
        ee = engine_with_promoted
        ee.run_decay()

        row = ee.conn.execute(
            'SELECT confidence FROM kali_promoted_items WHERE source_id = 3'
        ).fetchone()
        assert row['confidence'] == pytest.approx(0.88)

    def test_demotes_below_threshold(self, engine_with_promoted):
        ee = engine_with_promoted
        ee.run_decay()

        # The very stale item (60 days old, confidence 0.65) should be demoted
        row = ee.conn.execute(
            'SELECT active, confidence FROM kali_promoted_items WHERE source_id = 4'
        ).fetchone()
        assert row['active'] == 0

    def test_logs_decay_events(self, engine_with_promoted):
        ee = engine_with_promoted
        ee.run_decay()

        logs = ee.conn.execute(
            "SELECT * FROM kali_evolution_log WHERE event_type = 'decay'"
        ).fetchall()
        assert len(logs) >= 1

    def test_returns_zero_when_nothing_to_decay(self, engine):
        decayed = engine.run_decay()
        assert decayed == 0


# ─── Task 6.2: reconfirm_item ───

class TestReconfirmItem:

    def test_reconfirm_restores_confidence(self, engine_with_promoted):
        ee = engine_with_promoted
        # First decay
        ee.run_decay()

        # Get decayed confidence
        row = ee.conn.execute(
            'SELECT confidence FROM kali_promoted_items WHERE source_id = 2'
        ).fetchone()
        decayed_conf = row['confidence']

        # Reconfirm
        result = ee.reconfirm_item('kali_error_fixes', 2)
        assert result is True

        row = ee.conn.execute(
            'SELECT confidence, active FROM kali_promoted_items WHERE source_id = 2'
        ).fetchone()
        assert row['confidence'] == pytest.approx(min(1.0, decayed_conf + 0.15))
        assert row['active'] == 1

    def test_reconfirm_restores_demoted_item(self, engine_with_promoted):
        ee = engine_with_promoted
        ee.run_decay()

        # source_id=4 should be demoted
        row = ee.conn.execute(
            'SELECT active FROM kali_promoted_items WHERE source_id = 4'
        ).fetchone()
        assert row['active'] == 0

        # Reconfirm should restore it
        result = ee.reconfirm_item('kali_auto_skills', 4)
        assert result is True

        row = ee.conn.execute(
            'SELECT active FROM kali_promoted_items WHERE source_id = 4'
        ).fetchone()
        assert row['active'] == 1

    def test_reconfirm_nonexistent_returns_false(self, engine):
        result = engine.reconfirm_item('kali_task_lessons', 9999)
        assert result is False

    def test_reconfirm_caps_at_1(self, engine):
        # Insert item with confidence 0.95
        engine.conn.execute('''
            INSERT INTO kali_promoted_items
                (source_table, source_id, category, content, confidence, active)
            VALUES (?, ?, ?, ?, ?, 1)
        ''', ('kali_task_lessons', 100, 'Critical Lessons', 'High conf item', 0.95))
        engine.conn.commit()

        engine.reconfirm_item('kali_task_lessons', 100)
        row = engine.conn.execute(
            'SELECT confidence FROM kali_promoted_items WHERE source_id = 100'
        ).fetchone()
        assert row['confidence'] == pytest.approx(1.0)

    def test_reconfirm_logs_event(self, engine_with_promoted):
        ee = engine_with_promoted
        ee.reconfirm_item('kali_error_fixes', 2)

        logs = ee.conn.execute(
            "SELECT * FROM kali_evolution_log WHERE event_type = 'reconfirmation'"
        ).fetchall()
        assert len(logs) == 1
