#!/usr/bin/env python3
"""
Unit tests for EvolutionEngine Task 3:
  3.1 _write_soul_block
  3.2 _sync_promoted_table
  3.3 run_promotion_cycle
"""

import os
import sys
import sqlite3
import pytest
from pathlib import Path
from unittest.mock import patch
from datetime import datetime

# Add workspace to path
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from kali_evolution_engine import EvolutionEngine, SOUL_PATH


@pytest.fixture
def engine(tmp_path):
    """Create an EvolutionEngine with a temp database."""
    db_path = tmp_path / "test_memory.db"
    ee = EvolutionEngine(db_path=db_path)
    yield ee
    ee.close()


@pytest.fixture
def soul_file(tmp_path):
    """Create a temporary SOUL.md file."""
    soul = tmp_path / "SOUL.md"
    soul.write_text("# SOUL.md\n\nSome existing content.\n")
    return soul


@pytest.fixture
def promoted_items():
    """Sample promoted items for testing."""
    return [
        {'source_table': 'kali_task_lessons', 'source_id': 1,
         'content': 'Always verify file existence', 'confidence': 0.95,
         'category': 'Critical Lessons', 'last_confirmed': '2026-04-18'},
        {'source_table': 'kali_error_fixes', 'source_id': 1,
         'content': 'Run apt update before install', 'confidence': 0.91,
         'category': 'Error Prevention', 'last_confirmed': '2026-04-17'},
        {'source_table': 'kali_learned_behaviors', 'source_id': 1,
         'content': 'Master active 17-23 EST', 'confidence': 0.90,
         'category': 'Behavioral Insights', 'last_confirmed': '2026-04-18'},
        {'source_table': 'kali_auto_skills', 'source_id': 1,
         'content': 'OSINT chain: maigret then holehe', 'confidence': 0.87,
         'category': 'Proven Workflows', 'last_confirmed': '2026-04-15'},
    ]


# ─── 3.1 _write_soul_block tests ───

class TestWriteSoulBlock:

    def test_writes_markers(self, engine, soul_file, promoted_items):
        """Block is written between EVOLVED_WISDOM markers."""
        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block(promoted_items)
        content = soul_file.read_text()
        assert '<!-- EVOLVED_WISDOM_START -->' in content
        assert '<!-- EVOLVED_WISDOM_END -->' in content

    def test_preserves_existing_content(self, engine, soul_file, promoted_items):
        """Existing SOUL.md content outside markers is preserved."""
        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block(promoted_items)
        content = soul_file.read_text()
        assert '# SOUL.md' in content
        assert 'Some existing content.' in content

    def test_strips_old_block(self, engine, soul_file, promoted_items):
        """Old EVOLVED_WISDOM block is replaced, not duplicated."""
        old_content = soul_file.read_text()
        old_content += "\n\n<!-- EVOLVED_WISDOM_START -->\nOLD STUFF\n<!-- EVOLVED_WISDOM_END -->\n"
        soul_file.write_text(old_content)

        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block(promoted_items)
        content = soul_file.read_text()
        assert content.count('<!-- EVOLVED_WISDOM_START -->') == 1
        assert 'OLD STUFF' not in content

    def test_categories_in_order(self, engine, soul_file, promoted_items):
        """Categories appear in the defined order."""
        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block(promoted_items)
        content = soul_file.read_text()
        cl_pos = content.index('### Critical Lessons')
        ep_pos = content.index('### Error Prevention')
        bi_pos = content.index('### Behavioral Insights')
        pw_pos = content.index('### Proven Workflows')
        assert cl_pos < ep_pos < bi_pos < pw_pos

    def test_item_format_includes_confidence_and_source(self, engine, soul_file, promoted_items):
        """Each item line includes confidence and source_table."""
        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block(promoted_items)
        content = soul_file.read_text()
        assert '(0.95, kali_task_lessons)' in content
        assert '(0.91, kali_error_fixes)' in content

    def test_header_with_timestamp(self, engine, soul_file, promoted_items):
        """Block includes the auto-generated header with timestamp."""
        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block(promoted_items)
        content = soul_file.read_text()
        assert '## 🧬 Evolved Wisdom (Auto-Generated)' in content
        assert '**Last updated:' in content
        assert 'kali_evolution_engine.py' in content

    def test_missing_soul_file_logs_error(self, engine, tmp_path):
        """Missing SOUL.md logs error and doesn't crash."""
        missing = tmp_path / "nonexistent" / "SOUL.md"
        with patch('kali_evolution_engine.SOUL_PATH', missing):
            engine._write_soul_block([])  # Should not raise

    def test_empty_promoted_items(self, engine, soul_file):
        """Empty promoted list still writes markers with no items."""
        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block([])
        content = soul_file.read_text()
        assert '<!-- EVOLVED_WISDOM_START -->' in content
        assert '<!-- EVOLVED_WISDOM_END -->' in content

    def test_idempotent_writes(self, engine, soul_file, promoted_items):
        """Writing the same items twice produces identical content (except timestamp)."""
        with patch('kali_evolution_engine.SOUL_PATH', soul_file):
            engine._write_soul_block(promoted_items)
            first = soul_file.read_text()
            engine._write_soul_block(promoted_items)
            second = soul_file.read_text()
        # Both should have exactly one block
        assert first.count('<!-- EVOLVED_WISDOM_START -->') == 1
        assert second.count('<!-- EVOLVED_WISDOM_START -->') == 1


# ─── 3.2 _sync_promoted_table tests ───

class TestSyncPromotedTable:

    def test_inserts_new_items(self, engine, promoted_items):
        """New items are inserted into kali_promoted_items."""
        engine._sync_promoted_table(promoted_items)
        rows = engine.conn.execute(
            'SELECT * FROM kali_promoted_items WHERE active = 1'
        ).fetchall()
        assert len(rows) == len(promoted_items)

    def test_deactivates_old_items(self, engine, promoted_items):
        """Items not in the new set are deactivated."""
        # Insert an item that won't be in the new promoted set
        engine.conn.execute('''
            INSERT INTO kali_promoted_items
                (source_table, source_id, category, content, confidence, active)
            VALUES ('kali_task_lessons', 999, 'Critical Lessons', 'Old item', 0.85, 1)
        ''')
        engine.conn.commit()

        engine._sync_promoted_table(promoted_items)

        old = engine.conn.execute(
            'SELECT active FROM kali_promoted_items WHERE source_id = 999'
        ).fetchone()
        assert old['active'] == 0

    def test_updates_existing_items(self, engine, promoted_items):
        """Existing items are updated with new confidence."""
        # Pre-insert one item
        engine.conn.execute('''
            INSERT INTO kali_promoted_items
                (source_table, source_id, category, content, confidence, active)
            VALUES ('kali_task_lessons', 1, 'Critical Lessons', 'Old content', 0.80, 1)
        ''')
        engine.conn.commit()

        engine._sync_promoted_table(promoted_items)

        row = engine.conn.execute(
            'SELECT confidence, content FROM kali_promoted_items WHERE source_table = ? AND source_id = ?',
            ('kali_task_lessons', 1)
        ).fetchone()
        assert row['confidence'] == 0.95
        assert row['content'] == 'Always verify file existence'

    def test_preserves_master_pinned(self, engine, promoted_items):
        """Master-pinned items are not deactivated."""
        engine.conn.execute('''
            INSERT INTO kali_promoted_items
                (source_table, source_id, category, content, confidence, active, master_pinned)
            VALUES ('kali_task_lessons', 888, 'Critical Lessons', 'Pinned item', 0.99, 1, 1)
        ''')
        engine.conn.commit()

        engine._sync_promoted_table(promoted_items)

        pinned = engine.conn.execute(
            'SELECT active FROM kali_promoted_items WHERE source_id = 888'
        ).fetchone()
        assert pinned['active'] == 1

    def test_preserves_master_override(self, engine, promoted_items):
        """Master-override items are not deactivated."""
        engine.conn.execute('''
            INSERT INTO kali_promoted_items
                (source_table, source_id, category, content, confidence, active, master_override)
            VALUES ('kali_task_lessons', 777, 'Critical Lessons', 'Override item', 0.0, 1, 1)
        ''')
        engine.conn.commit()

        engine._sync_promoted_table(promoted_items)

        override = engine.conn.execute(
            'SELECT active FROM kali_promoted_items WHERE source_id = 777'
        ).fetchone()
        assert override['active'] == 1


# ─── 3.3 run_promotion_cycle tests ───

class TestRunPromotionCycle:

    def _setup_sources_and_settings(self, engine, tmp_path):
        """Helper to set up source tables and settings for promotion cycle tests."""
        conn = engine.conn

        # Create source tables
        conn.execute('''
            CREATE TABLE IF NOT EXISTS kali_task_lessons (
                id INTEGER PRIMARY KEY, category TEXT, lesson TEXT,
                confidence REAL DEFAULT 0.5, last_confirmed DATETIME, active INTEGER DEFAULT 1
            )
        ''')
        conn.execute('''
            INSERT INTO kali_task_lessons (id, category, lesson, confidence, last_confirmed, active)
            VALUES (1, 'tools', 'Always verify files', 0.95, '2026-04-18', 1)
        ''')
        conn.execute('''
            INSERT INTO kali_task_lessons (id, category, lesson, confidence, last_confirmed, active)
            VALUES (2, 'tools', 'Check schema first', 0.88, '2026-04-17', 1)
        ''')
        conn.commit()

        # Create settings file
        settings_dir = tmp_path / "dashboard"
        settings_dir.mkdir(exist_ok=True)
        settings_file = settings_dir / "settings.json"
        import json
        settings_file.write_text(json.dumps({
            'feature_toggles': {'self_learning_evolution': True},
            'evolution': {'promotion_threshold': 0.8, 'max_promoted_items': 20}
        }))

        # Create SOUL.md
        soul = tmp_path / "SOUL.md"
        soul.write_text("# SOUL.md\n\nExisting content.\n")

        return settings_file, soul

    def test_returns_correct_counts_on_first_run(self, engine, tmp_path):
        """First run should show all items as promoted, none demoted."""
        settings_file, soul = self._setup_sources_and_settings(engine, tmp_path)

        with patch('kali_evolution_engine.SETTINGS_FILE', settings_file), \
             patch('kali_evolution_engine.SOUL_PATH', soul), \
             patch('kali_evolution_engine.WORKSPACE', tmp_path):
            result = engine.run_promotion_cycle()

        assert result['promoted'] == 2
        assert result['demoted'] == 0
        assert result['unchanged'] == 0
        assert result['decayed'] == 0

    def test_returns_zeros_when_disabled(self, engine, tmp_path):
        """Returns all zeros when feature is disabled."""
        settings_dir = tmp_path / "dashboard"
        settings_dir.mkdir(exist_ok=True)
        settings_file = settings_dir / "settings.json"
        import json
        settings_file.write_text(json.dumps({
            'feature_toggles': {'self_learning_evolution': False}
        }))

        with patch('kali_evolution_engine.SETTINGS_FILE', settings_file):
            result = engine.run_promotion_cycle()

        assert result == {'promoted': 0, 'demoted': 0, 'unchanged': 0, 'decayed': 0}

    def test_unchanged_on_second_run(self, engine, tmp_path):
        """Second run with same data shows unchanged, not promoted."""
        settings_file, soul = self._setup_sources_and_settings(engine, tmp_path)

        with patch('kali_evolution_engine.SETTINGS_FILE', settings_file), \
             patch('kali_evolution_engine.SOUL_PATH', soul), \
             patch('kali_evolution_engine.WORKSPACE', tmp_path):
            engine.run_promotion_cycle()
            result = engine.run_promotion_cycle()

        assert result['promoted'] == 0
        assert result['unchanged'] == 2

    def test_demotion_when_item_removed(self, engine, tmp_path):
        """Items that drop below threshold are counted as demoted."""
        settings_file, soul = self._setup_sources_and_settings(engine, tmp_path)

        with patch('kali_evolution_engine.SETTINGS_FILE', settings_file), \
             patch('kali_evolution_engine.SOUL_PATH', soul), \
             patch('kali_evolution_engine.WORKSPACE', tmp_path):
            engine.run_promotion_cycle()

            # Lower one item's confidence below threshold
            engine.conn.execute(
                'UPDATE kali_task_lessons SET confidence = 0.5 WHERE id = 2'
            )
            engine.conn.commit()

            result = engine.run_promotion_cycle()

        assert result['demoted'] == 1
        assert result['unchanged'] == 1

    def test_respects_max_promoted_items(self, engine, tmp_path):
        """Caps promoted items at max_promoted_items setting."""
        conn = engine.conn
        conn.execute('''
            CREATE TABLE IF NOT EXISTS kali_task_lessons (
                id INTEGER PRIMARY KEY, category TEXT, lesson TEXT,
                confidence REAL DEFAULT 0.5, last_confirmed DATETIME, active INTEGER DEFAULT 1
            )
        ''')
        # Insert 5 items
        for i in range(5):
            conn.execute('''
                INSERT INTO kali_task_lessons (id, category, lesson, confidence, last_confirmed, active)
                VALUES (?, 'tools', ?, ?, '2026-04-18', 1)
            ''', (i + 1, f'Lesson {i}', 0.9 + i * 0.01))
        conn.commit()

        settings_dir = tmp_path / "dashboard"
        settings_dir.mkdir(exist_ok=True)
        settings_file = settings_dir / "settings.json"
        import json
        settings_file.write_text(json.dumps({
            'feature_toggles': {'self_learning_evolution': True},
            'evolution': {'promotion_threshold': 0.8, 'max_promoted_items': 3}
        }))
        soul = tmp_path / "SOUL.md"
        soul.write_text("# SOUL.md\n")

        with patch('kali_evolution_engine.SETTINGS_FILE', settings_file), \
             patch('kali_evolution_engine.SOUL_PATH', soul), \
             patch('kali_evolution_engine.WORKSPACE', tmp_path):
            result = engine.run_promotion_cycle()

        assert result['promoted'] == 3
        active = engine.conn.execute(
            'SELECT COUNT(*) as cnt FROM kali_promoted_items WHERE active = 1'
        ).fetchone()['cnt']
        assert active == 3

    def test_logs_promotion_events(self, engine, tmp_path):
        """Promotion events are logged to kali_evolution_log."""
        settings_file, soul = self._setup_sources_and_settings(engine, tmp_path)

        with patch('kali_evolution_engine.SETTINGS_FILE', settings_file), \
             patch('kali_evolution_engine.SOUL_PATH', soul), \
             patch('kali_evolution_engine.WORKSPACE', tmp_path):
            engine.run_promotion_cycle()

        logs = engine.conn.execute(
            "SELECT * FROM kali_evolution_log WHERE event_type = 'promotion'"
        ).fetchall()
        assert len(logs) == 2

    def test_soul_block_written(self, engine, tmp_path):
        """SOUL.md is updated with the promoted items."""
        settings_file, soul = self._setup_sources_and_settings(engine, tmp_path)

        with patch('kali_evolution_engine.SETTINGS_FILE', settings_file), \
             patch('kali_evolution_engine.SOUL_PATH', soul), \
             patch('kali_evolution_engine.WORKSPACE', tmp_path):
            engine.run_promotion_cycle()

        content = soul.read_text()
        assert '<!-- EVOLVED_WISDOM_START -->' in content
        assert 'Always verify files' in content
