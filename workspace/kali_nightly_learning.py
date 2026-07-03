#!/usr/bin/env python3
"""
KALI NIGHTLY LEARNING — Daily Learning Consolidation
=====================================================
Runs at ~2:00 AM via cron. Consolidates the day's learnings from all sources,
updates behavioral patterns, triggers conversation learning on unprocessed
sessions, and feeds consolidated insights into the evolution engine.

This is the bridge between raw data collection (daytime) and knowledge
synthesis (nighttime).

Usage:
    python3 kali_nightly_learning.py              # Full nightly run
    python3 kali_nightly_learning.py --status      # Show learning stats
    python3 kali_nightly_learning.py --bootstrap   # Process all historical data
"""

import json
import sqlite3
import sys
import time
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
DB_PATH = WORKSPACE / 'memory_system' / 'kali_memory.db'
LOG_FILE = WORKSPACE / 'kali_nightly_learning.log'


def log(msg, level='INFO'):
    ts = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    line = f"[{ts}] [{level}] {msg}"
    print(line)
    try:
        with open(LOG_FILE, 'a') as f:
            f.write(line + '\n')
    except Exception:
        pass


def get_db():
    conn = sqlite3.connect(str(DB_PATH), timeout=30)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    return conn


def run_nightly():
    """Full nightly learning consolidation."""
    log("=== NIGHTLY LEARNING CYCLE START ===")
    results = {}

    # Step 1: Run conversation learning on unprocessed sessions
    log("Step 1: Conversation learning...")
    try:
        sys.path.insert(0, str(WORKSPACE))
        from kali_evolution_engine import EvolutionEngine
        ee = EvolutionEngine()
        insights = ee.run_conversation_learning()
        results['conversation_insights'] = insights
        log(f"  Extracted {insights} conversation insight(s)")
        ee.close()
    except Exception as e:
        log(f"  Conversation learning failed: {e}", 'ERROR')
        results['conversation_insights'] = 0

    # Step 2: Run behavioral learning analysis
    log("Step 2: Behavioral learning...")
    try:
        from kali_behavioral_learning import BehavioralLearning
        bl = BehavioralLearning()
        bl.analyze_activity_schedule()
        bl.analyze_engagement_patterns()
        results['behavioral'] = 'ok'
        log("  Activity schedule and engagement patterns updated")
        bl.close()
    except Exception as e:
        log(f"  Behavioral learning failed: {e}", 'ERROR')
        results['behavioral'] = str(e)

    # Step 3: Run task retrospective if enough tasks accumulated
    log("Step 3: Task retrospective...")
    try:
        from kali_task_retrospective import TaskRetrospective
        retro = TaskRetrospective()
        weight = retro.count_unreviewed_weight()
        if weight >= 10:  # Lower threshold for nightly (normally 15)
            result = retro.run_retrospective(force=True)
            results['retrospective'] = result
            log(f"  Retrospective: {result.get('new_lessons', 0)} new lessons, "
                f"{result.get('skill_candidates', [])} skill candidates")

            # Evaluate skill candidates
            for task_id in result.get('skill_candidates', []):
                try:
                    from kali_skill_creator import SkillCreator
                    sc = SkillCreator()
                    created = sc.evaluate_for_skill(task_id)
                    if created:
                        log(f"  Auto-skill created from task #{task_id}")
                    sc.close()
                except Exception as e:
                    log(f"  Skill creation error for task #{task_id}: {e}", 'ERROR')
        else:
            results['retrospective'] = f'skipped ({weight} weight, need 10)'
            log(f"  Skipped — only {weight} weight (need 10)")
        retro.close()
    except Exception as e:
        log(f"  Task retrospective failed: {e}", 'ERROR')
        results['retrospective'] = str(e)

    # Step 4: Run evolution engine promotion cycle
    log("Step 4: Evolution engine promotion...")
    try:
        from kali_evolution_engine import EvolutionEngine
        ee = EvolutionEngine()
        promo = ee.run_promotion_cycle()
        results['promotion'] = promo
        log(f"  Promotion: +{promo['promoted']} promoted, -{promo['demoted']} demoted")
        ee.close()
    except Exception as e:
        log(f"  Promotion cycle failed: {e}", 'ERROR')
        results['promotion'] = str(e)

    # Step 5: Self-model update
    log("Step 5: Self-model update...")
    try:
        from kali_self_model import SelfModel
        sm = SelfModel()
        if sm.has_new_retrospective_data():
            update = sm.update_incremental()
            results['self_model'] = update
            log(f"  Self-model updated: {update.get('updated', 0)} domain(s)")
        else:
            results['self_model'] = 'no new data'
            log("  No new retrospective data")
        sm.close()
    except Exception as e:
        log(f"  Self-model update failed: {e}", 'ERROR')
        results['self_model'] = str(e)

    # Step 6: Decay stale items
    log("Step 6: Decay cycle...")
    try:
        from kali_task_retrospective import TaskRetrospective
        retro = TaskRetrospective()
        retro.decay_stale_lessons()
        retro.close()

        from kali_error_memory import ErrorMemory
        em = ErrorMemory()
        em.decay_stale_fixes()
        em.close()
        results['decay'] = 'ok'
        log("  Stale lessons and fixes decayed")
    except Exception as e:
        log(f"  Decay failed: {e}", 'ERROR')
        results['decay'] = str(e)

    # Step 7: Write daily summary
    log("Step 7: Writing daily summary...")
    try:
        write_daily_summary(results)
        log("  Daily summary written")
    except Exception as e:
        log(f"  Summary write failed: {e}", 'ERROR')

    log(f"=== NIGHTLY LEARNING CYCLE COMPLETE === Results: {json.dumps(results, default=str)}")
    return results


def write_daily_summary(results):
    """Write a daily learning summary to memory/ directory."""
    memory_dir = WORKSPACE / 'memory'
    memory_dir.mkdir(exist_ok=True)

    today = datetime.now().strftime('%Y-%m-%d')
    summary_path = memory_dir / f'daily_learning_{today}.md'

    conn = get_db()

    # Gather stats
    insights_today = 0
    try:
        row = conn.execute('''
            SELECT COUNT(*) as cnt FROM kali_conversation_insights
            WHERE first_extracted >= date('now', '-1 day')
        ''').fetchone()
        insights_today = row['cnt'] if row else 0
    except Exception:
        pass

    lessons_today = 0
    try:
        row = conn.execute('''
            SELECT COUNT(*) as cnt FROM kali_task_lessons
            WHERE first_learned >= date('now', '-1 day')
        ''').fetchone()
        lessons_today = row['cnt'] if row else 0
    except Exception:
        pass

    tasks_today = 0
    try:
        row = conn.execute('''
            SELECT COUNT(*) as cnt FROM kali_task_log
            WHERE created_at >= date('now', '-1 day')
        ''').fetchone()
        tasks_today = row['cnt'] if row else 0
    except Exception:
        pass

    conn.close()

    content = f"""# Daily Learning Summary — {today}
**Generated by: kali_nightly_learning.py**

## Today's Numbers
- Tasks executed: {tasks_today}
- New conversation insights: {insights_today}
- New task lessons: {lessons_today}
- Retrospective: {results.get('retrospective', 'N/A')}
- Promotion: {results.get('promotion', 'N/A')}
- Self-model: {results.get('self_model', 'N/A')}

## What I Learned
{json.dumps(results, indent=2, default=str)}
"""
    summary_path.write_text(content)


def run_bootstrap():
    """Process all historical unprocessed conversations. Use sparingly."""
    log("=== BOOTSTRAP MODE — Processing all historical conversations ===")
    try:
        sys.path.insert(0, str(WORKSPACE))
        from kali_evolution_engine import EvolutionEngine
        ee = EvolutionEngine()

        total = 0
        batch = 0
        while True:
            batch += 1
            insights = ee.run_conversation_learning()
            total += insights
            log(f"  Batch {batch}: {insights} insights (total: {total})")
            if insights == 0:
                break
            time.sleep(2)  # Don't hammer the LLM

        log(f"=== BOOTSTRAP COMPLETE — {total} total insights extracted ===")
        ee.close()
    except Exception as e:
        log(f"Bootstrap failed: {e}", 'ERROR')


def show_status():
    """Show current learning system status."""
    conn = get_db()

    print("=== KALI LEARNING STATUS ===\n")

    tables = [
        ('kali_conversation_insights', 'Conversation Insights'),
        ('kali_task_lessons', 'Task Lessons'),
        ('kali_error_fixes', 'Error Fixes'),
        ('kali_auto_skills', 'Auto Skills'),
        ('kali_learned_behaviors', 'Learned Behaviors'),
        ('kali_promoted_items', 'Promoted Items'),
        ('kali_self_model', 'Self-Model Domains'),
    ]

    for table, label in tables:
        try:
            row = conn.execute(f'SELECT COUNT(*) as cnt FROM {table}').fetchone()
            print(f"  {label}: {row['cnt']} records")
        except Exception:
            print(f"  {label}: TABLE MISSING")

    # Unprocessed conversations
    try:
        row = conn.execute('''
            SELECT COUNT(DISTINCT session_key) as cnt
            FROM unified_conversations
            WHERE role = 'user'
              AND (learning_processed = 0 OR learning_processed IS NULL)
        ''').fetchone()
        print(f"\n  Unprocessed conversation sessions: {row['cnt']}")
    except Exception:
        pass

    conn.close()


if __name__ == '__main__':
    sys.path.insert(0, str(WORKSPACE))

    if '--status' in sys.argv:
        show_status()
    elif '--bootstrap' in sys.argv:
        run_bootstrap()
    else:
        run_nightly()
