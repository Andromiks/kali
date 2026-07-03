#!/usr/bin/env python3
"""
Unit tests for EvolutionEngine Task 2: _gather_candidates, _deduplicate_candidates, _categorize_item
"""

import os
import sys
import sqlite3
import tempfile
import pytest
from pathlib import Path
from unittest.mock import patch

# Add workspace to path
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from kali_evolution_engine import EvolutionEngine, WORKSPACE


@pytest.fixture
def engine(tmp_path):
    """Create an EvolutionEngine with a temp database."""
    db_path = tmp_path / "test_memory.db"
    ee = EvolutionEngine(db_path=db_path)
    yield ee
    ee.close()


@pytest.fixture
def engine_with_sources(engine):
    """Engine with populated source tables for testing _gather_candidates."""
    conn = engine.conn

    # Create kali_task_lessons
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_task_lessons (
            id INTEGER PRIMARY KEY,
            category TEXT NOT NULL,
            lesson TEXT NOT NULL,
            confidence REAL DEFAULT 0.5,
            last_confirmed DATETIME,
            active INTEGER DEFAULT 1
        )
    ''')
    conn.execute('''
        INSERT INTO kali_task_lessons (id, category, lesson, confidence, last_confirmed, active)
        VALUES (1, 'tools', 'Always use fallback engines', 0.92, '2026-04-18', 1)
    ''')
    conn.execute('''
        INSERT INTO kali_task_lessons (id, category, lesson, confidence, last_confirmed, active)
        VALUES (2, 'tools', 'Low confidence lesson', 0.5, '2026-04-18', 1)
    ''')
    conn.execute('''
        INSERT INTO kali_task_lessons (id, category, lesson, confidence, last_confirmed, active)
        VALUES (3, 'tools', 'Inactive lesson', 0.95, '2026-04-18', 0)
    ''')

    # Create kali_error_fixes
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_error_fixes (
            id INTEGER PRIMARY KEY,
            error_pattern TEXT,
            fix_description TEXT,
            confidence REAL DEFAULT 0.7,
            times_fix_worked INTEGER DEFAULT 0,
            last_seen DATETIME,
            active INTEGER DEFAULT 1
        )
    ''')
    conn.execute('''
        INSERT INTO kali_error_fixes (id, fix_description, confidence, times_fix_worked, last_seen, active)
        VALUES (1, 'Run apt update before apt install', 0.91, 5, '2026-04-17', 1)
    ''')
    conn.execute('''
        INSERT INTO kali_error_fixes (id, fix_description, confidence, times_fix_worked, last_seen, active)
        VALUES (2, 'Fix with only 1 confirmation', 0.85, 1, '2026-04-17', 1)
    ''')

    # Create kali_learned_behaviors
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_learned_behaviors (
            id INTEGER PRIMARY KEY,
            category TEXT NOT NULL,
            behavior_key TEXT NOT NULL,
            behavior_value TEXT NOT NULL,
            confidence REAL DEFAULT 0.3,
            last_observed DATETIME,
            active INTEGER DEFAULT 1
        )
    ''')
    conn.execute('''
        INSERT INTO kali_learned_behaviors (id, category, behavior_key, behavior_value, confidence, last_observed, active)
        VALUES (1, 'schedule', 'active_hours', 'Most active 17:00-23:00 EST', 0.90, '2026-04-18', 1)
    ''')

    # Create kali_auto_skills
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_auto_skills (
            id INTEGER PRIMARY KEY,
            skill_name TEXT NOT NULL,
            skill_path TEXT,
            description TEXT,
            confidence REAL DEFAULT 0.5,
            times_used INTEGER DEFAULT 0,
            last_used DATETIME
        )
    ''')
    conn.execute('''
        INSERT INTO kali_auto_skills (id, skill_name, description, confidence, times_used, last_used)
        VALUES (1, 'osint_chain', 'Person OSINT chain: maigret then holehe then ghunt', 0.87, 3, '2026-04-15')
    ''')
    conn.execute('''
        INSERT INTO kali_auto_skills (id, skill_name, description, confidence, times_used, last_used)
        VALUES (2, 'unused_skill', 'Never used skill', 0.90, 0, NULL)
    ''')

    # kali_conversation_insights is already created by _ensure_tables
    conn.execute('''
        INSERT INTO kali_conversation_insights (id, category, insight, confidence, last_confirmed, active)
        VALUES (1, 'preference', 'Master prefers brief messages', 0.85, '2026-04-18', 1)
    ''')
    conn.execute('''
        INSERT INTO kali_conversation_insights (id, category, insight, confidence, last_confirmed, active)
        VALUES (2, 'correction', 'Always confirm before deleting files', 0.82, '2026-04-17', 1)
    ''')

    conn.commit()
    return engine


class TestCategorizeItem:
    """Tests for _categorize_item."""

    def test_task_lessons_category(self, engine):
        assert engine._categorize_item({'source_table': 'kali_task_lessons'}) == 'Critical Lessons'

    def test_error_fixes_category(self, engine):
        assert engine._categorize_item({'source_table': 'kali_error_fixes'}) == 'Error Prevention'

    def test_learned_behaviors_category(self, engine):
        assert engine._categorize_item({'source_table': 'kali_learned_behaviors'}) == 'Behavioral Insights'

    def test_auto_skills_category(self, engine):
        assert engine._categorize_item({'source_table': 'kali_auto_skills'}) == 'Proven Workflows'

    def test_dreams_category(self, engine):
        assert engine._categorize_item({'source_table': 'kali_dreams'}) == 'Behavioral Insights'

    def test_conversation_insight_preference(self, engine):
        item = {'source_table': 'kali_conversation_insights', 'insight_category': 'preference'}
        assert engine._categorize_item(item) == 'Behavioral Insights'

    def test_conversation_insight_correction(self, engine):
        item = {'source_table': 'kali_conversation_insights', 'insight_category': 'correction'}
        assert engine._categorize_item(item) == 'Critical Lessons'

    def test_conversation_insight_fact(self, engine):
        item = {'source_table': 'kali_conversation_insights', 'insight_category': 'fact'}
        assert engine._categorize_item(item) == 'Behavioral Insights'

    def test_conversation_insight_pattern(self, engine):
        item = {'source_table': 'kali_conversation_insights', 'insight_category': 'pattern'}
        assert engine._categorize_item(item) == 'Behavioral Insights'

    def test_unknown_source_defaults_to_critical_lessons(self, engine):
        assert engine._categorize_item({'source_table': 'unknown_table'}) == 'Critical Lessons'

    def test_empty_source_defaults_to_critical_lessons(self, engine):
        assert engine._categorize_item({}) == 'Critical Lessons'

    def test_conversation_insight_unknown_category(self, engine):
        item = {'source_table': 'kali_conversation_insights', 'insight_category': 'unknown'}
        assert engine._categorize_item(item) == 'Critical Lessons'


class TestDeduplicateCandidates:
    """Tests for _deduplicate_candidates and _normalize."""

    def test_no_duplicates_returns_all(self, engine):
        candidates = [
            {'content': 'Lesson A', 'confidence': 0.9, 'source_table': 'kali_task_lessons'},
            {'content': 'Lesson B', 'confidence': 0.8, 'source_table': 'kali_error_fixes'},
        ]
        result = engine._deduplicate_candidates(candidates)
        assert len(result) == 2

    def test_exact_duplicate_keeps_higher_confidence(self, engine):
        candidates = [
            {'content': 'Same lesson', 'confidence': 0.7, 'source_table': 'a'},
            {'content': 'Same lesson', 'confidence': 0.9, 'source_table': 'b'},
        ]
        result = engine._deduplicate_candidates(candidates)
        assert len(result) == 1
        assert result[0]['confidence'] == 0.9

    def test_punctuation_difference_treated_as_duplicate(self, engine):
        candidates = [
            {'content': 'Use sudo for scans!', 'confidence': 0.8, 'source_table': 'a'},
            {'content': 'Use sudo for scans', 'confidence': 0.85, 'source_table': 'b'},
        ]
        result = engine._deduplicate_candidates(candidates)
        assert len(result) == 1
        assert result[0]['confidence'] == 0.85

    def test_case_difference_treated_as_duplicate(self, engine):
        candidates = [
            {'content': 'Always Use Sudo', 'confidence': 0.9, 'source_table': 'a'},
            {'content': 'always use sudo', 'confidence': 0.7, 'source_table': 'b'},
        ]
        result = engine._deduplicate_candidates(candidates)
        assert len(result) == 1
        assert result[0]['confidence'] == 0.9

    def test_empty_list(self, engine):
        assert engine._deduplicate_candidates([]) == []

    def test_normalize_basic(self, engine):
        assert engine._normalize('Hello, World!') == 'hello world'

    def test_normalize_extra_whitespace(self, engine):
        assert engine._normalize('  too   many   spaces  ') == 'too many spaces'

    def test_normalize_punctuation(self, engine):
        assert engine._normalize("it's a test — really!") == 'its a test really'


class TestGatherCandidates:
    """Tests for _gather_candidates."""

    def test_gathers_from_task_lessons(self, engine_with_sources):
        candidates = engine_with_sources._gather_candidates()
        task_lessons = [c for c in candidates if c['source_table'] == 'kali_task_lessons']
        # Should get id=1 (0.92, active=1), not id=2 (0.5 < threshold), not id=3 (active=0)
        assert len(task_lessons) == 1
        assert task_lessons[0]['content'] == 'Always use fallback engines'
        assert task_lessons[0]['confidence'] == 0.92
        assert task_lessons[0]['category'] == 'Critical Lessons'

    def test_gathers_from_error_fixes_with_extra_filter(self, engine_with_sources):
        candidates = engine_with_sources._gather_candidates()
        error_fixes = [c for c in candidates if c['source_table'] == 'kali_error_fixes']
        # Should get id=1 (times_fix_worked=5 >= 2), not id=2 (times_fix_worked=1 < 2)
        assert len(error_fixes) == 1
        assert error_fixes[0]['content'] == 'Run apt update before apt install'

    def test_gathers_from_learned_behaviors(self, engine_with_sources):
        candidates = engine_with_sources._gather_candidates()
        behaviors = [c for c in candidates if c['source_table'] == 'kali_learned_behaviors']
        assert len(behaviors) == 1
        assert behaviors[0]['category'] == 'Behavioral Insights'

    def test_gathers_from_auto_skills_with_usage_filter(self, engine_with_sources):
        candidates = engine_with_sources._gather_candidates()
        skills = [c for c in candidates if c['source_table'] == 'kali_auto_skills']
        # Should get id=1 (times_used=3 >= 1), not id=2 (times_used=0)
        assert len(skills) == 1
        assert skills[0]['content'] == 'Person OSINT chain: maigret then holehe then ghunt'

    def test_gathers_from_conversation_insights(self, engine_with_sources):
        candidates = engine_with_sources._gather_candidates()
        insights = [c for c in candidates if c['source_table'] == 'kali_conversation_insights']
        assert len(insights) == 2

    def test_missing_table_does_not_crash(self, engine):
        # Engine with no source tables (only evolution tables exist)
        candidates = engine._gather_candidates()
        # Should return empty or only dreams, no crash
        assert isinstance(candidates, list)

    def test_gathers_from_key_facts_files(self, engine, tmp_path):
        # Create a fake memory dir with key_facts file
        memory_dir = tmp_path / 'memory'
        memory_dir.mkdir()
        kf = memory_dir / 'key_facts_2026-04-20.md'
        kf.write_text('# Key Facts\n\n- Master likes coffee\n- Master works late\n\nNo other facts.\n')

        with patch('kali_evolution_engine.WORKSPACE', tmp_path):
            candidates = engine._gather_candidates()

        dreams = [c for c in candidates if c['source_table'] == 'kali_dreams']
        assert len(dreams) == 2
        assert dreams[0]['content'] == 'Master likes coffee'
        assert dreams[1]['content'] == 'Master works late'
        assert all(d['confidence'] == 0.8 for d in dreams)
        assert all(d['category'] == 'Behavioral Insights' for d in dreams)

    def test_total_candidate_count(self, engine_with_sources, tmp_path):
        # Patch WORKSPACE to tmp_path so no real key_facts files are picked up
        with patch('kali_evolution_engine.WORKSPACE', tmp_path):
            candidates = engine_with_sources._gather_candidates()
        # 1 task_lesson + 1 error_fix + 1 behavior + 1 skill + 2 insights = 6
        assert len(candidates) == 6
