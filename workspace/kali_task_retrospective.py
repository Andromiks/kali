#!/usr/bin/env python3
"""
KALI TASK RETROSPECTIVE — Learn From Every Task
=================================================
Logs every task execution, runs periodic LLM-powered retrospectives
to extract lessons, and feeds insights back into Kali's decision-making.

Part of Phase 4: Self-Improvement System.

Usage:
    # Log a task
    python3 kali_task_retrospective.py --log "nmap -sV 192.168.0.1" --exit-code 0 --duration 45.2

    # Force retrospective
    python3 kali_task_retrospective.py --review

    # Show lessons
    python3 kali_task_retrospective.py --lessons
    python3 kali_task_retrospective.py --lessons --min-confidence 0.7

    # Stats
    python3 kali_task_retrospective.py --stats
    python3 kali_task_retrospective.py --status

    # Cleanup
    python3 kali_task_retrospective.py --purge --days 90

    # Python API
    from kali_task_retrospective import TaskRetrospective
    retro = TaskRetrospective()
    retro.log_task_execution(task_type='cmd_single', command='nmap -sV 192.168.0.1',
                             exit_code=0, duration_seconds=45.2)
    retro.run_retrospective()
    insights = retro.get_task_insights()
"""

import json
import sqlite3
import subprocess
import sys
import argparse
import time
import re
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'

# Task weights for retrospective trigger
TASK_WEIGHTS = {
    'cmd_single': 1,
    'cmd_chain': 3,
    'bg_task': 3,
    'durable_task': 5,
}
RETROSPECTIVE_THRESHOLD = 15  # weighted points before triggering


class TaskRetrospective:
    def __init__(self, db_path=None):
        self.db_path = db_path or MEMORY_DB
        self._conn = None
        self._ensure_tables()

    def _db(self):
        if self._conn is None:
            self._conn = sqlite3.connect(str(self.db_path), timeout=10)
            self._conn.row_factory = sqlite3.Row
            self._conn.execute("PRAGMA journal_mode=WAL")
        return self._conn

    def close(self):
        if self._conn:
            self._conn.close()
            self._conn = None

    def _ensure_tables(self):
        db = self._db()
        db.executescript("""
            CREATE TABLE IF NOT EXISTS kali_task_log (
                id INTEGER PRIMARY KEY,
                task_type TEXT NOT NULL,
                task_weight INTEGER DEFAULT 1,
                command TEXT NOT NULL,
                description TEXT,
                channel TEXT DEFAULT 'chat2',
                exit_code INTEGER,
                output_preview TEXT,
                error_output TEXT,
                duration_seconds REAL,
                commands_count INTEGER DEFAULT 1,
                had_errors INTEGER DEFAULT 0,
                had_recovery INTEGER DEFAULT 0,
                user_correction INTEGER DEFAULT 0,
                model_used TEXT,
                session_id TEXT,
                retrospective_batch INTEGER,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS kali_task_lessons (
                id INTEGER PRIMARY KEY,
                category TEXT NOT NULL,
                lesson TEXT NOT NULL,
                evidence TEXT,
                confidence REAL DEFAULT 0.5,
                times_confirmed INTEGER DEFAULT 1,
                times_applied INTEGER DEFAULT 0,
                first_learned DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_confirmed DATETIME DEFAULT CURRENT_TIMESTAMP,
                active INTEGER DEFAULT 1,
                master_override TEXT
            );

            CREATE INDEX IF NOT EXISTS idx_task_log_batch ON kali_task_log(retrospective_batch);
            CREATE INDEX IF NOT EXISTS idx_task_log_created ON kali_task_log(created_at);
            CREATE INDEX IF NOT EXISTS idx_task_lessons_active ON kali_task_lessons(active, confidence);
        """)
        db.commit()

    # ── Logging ──────────────────────────────────────────────────────

    def log_task_execution(self, task_type, command, exit_code=0,
                           duration_seconds=0, description=None,
                           channel='chat2', output_preview=None,
                           error_output=None, commands_count=1,
                           had_errors=False, had_recovery=False,
                           user_correction=False, model_used=None,
                           session_id=None):
        """Log a single task execution."""
        weight = TASK_WEIGHTS.get(task_type, 1)
        db = self._db()
        db.execute("""
            INSERT INTO kali_task_log
            (task_type, task_weight, command, description, channel, exit_code,
             output_preview, error_output, duration_seconds, commands_count,
             had_errors, had_recovery, user_correction, model_used, session_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        """, (task_type, weight, command, description, channel, exit_code,
              (output_preview or '')[:2000], (error_output or '')[:2000],
              duration_seconds, commands_count,
              int(had_errors), int(had_recovery), int(user_correction),
              model_used, session_id))
        db.commit()
        return db.execute("SELECT last_insert_rowid()").fetchone()[0]

    # ── Retrospective ────────────────────────────────────────────────

    def count_unreviewed_weight(self):
        """Get total weight of unreviewed tasks."""
        row = self._db().execute(
            "SELECT COALESCE(SUM(task_weight), 0) as total FROM kali_task_log WHERE retrospective_batch IS NULL"
        ).fetchone()
        return row['total']

    def _get_unreviewed_tasks(self):
        """Get all tasks not yet reviewed."""
        return self._db().execute(
            "SELECT * FROM kali_task_log WHERE retrospective_batch IS NULL ORDER BY created_at"
        ).fetchall()

    def _next_batch_id(self):
        row = self._db().execute(
            "SELECT COALESCE(MAX(retrospective_batch), 0) + 1 as next_id FROM kali_task_log"
        ).fetchone()
        return row['next_id']

    def run_retrospective(self, force=False):
        """Analyze recent tasks and extract lessons."""
        tasks = self._get_unreviewed_tasks()
        total_weight = sum(t['task_weight'] for t in tasks)

        if not force and total_weight < RETROSPECTIVE_THRESHOLD:
            return {'status': 'skipped', 'reason': f'Only {total_weight}/{RETROSPECTIVE_THRESHOLD} weighted points'}

        if not tasks:
            return {'status': 'skipped', 'reason': 'No unreviewed tasks'}

        batch_id = self._next_batch_id()

        # Build analysis prompt
        prompt = self._build_retrospective_prompt(tasks)

        # Call LLM
        analysis = self._call_llm(prompt)
        if not analysis:
            return {'status': 'error', 'reason': 'LLM call failed'}

        # Parse lessons
        lessons = self._parse_lessons(analysis)

        # Upsert lessons
        new_count = 0
        updated_count = 0
        for lesson in lessons:
            was_new = self._upsert_lesson(lesson)
            if was_new:
                new_count += 1
            else:
                updated_count += 1

        # Mark tasks as reviewed
        task_ids = [t['id'] for t in tasks]
        self._db().execute(
            f"UPDATE kali_task_log SET retrospective_batch = ? WHERE id IN ({','.join('?' * len(task_ids))})",
            [batch_id] + task_ids
        )
        self._db().commit()

        # Check for skill-worthy tasks
        skill_candidates = []
        for t in tasks:
            if self._qualifies_for_skill(t):
                skill_candidates.append(t['id'])

        return {
            'status': 'complete',
            'batch_id': batch_id,
            'tasks_reviewed': len(tasks),
            'new_lessons': new_count,
            'updated_lessons': updated_count,
            'skill_candidates': skill_candidates
        }

    def _build_retrospective_prompt(self, tasks):
        lines = []
        for t in tasks:
            status = '✅' if t['exit_code'] == 0 else '❌'
            line = f"Task #{t['id']} [{t['task_type']}] {status}: {t['command'][:200]}"
            if t['duration_seconds']:
                line += f" ({t['duration_seconds']:.1f}s)"
            if t['had_errors']:
                line += " [HAD ERRORS]"
            if t['had_recovery']:
                line += " [RECOVERED]"
            if t['user_correction']:
                line += " [MASTER CORRECTED]"
            if t['error_output']:
                line += f"\n  Error: {t['error_output'][:300]}"
            lines.append(line)

        task_block = '\n'.join(lines)

        return f"""You are Kali, reviewing your recent task executions to learn and improve.

Here are the last {len(tasks)} tasks you executed:
{task_block}

Analyze these tasks and extract lessons. For each lesson, provide:
1. category: one of 'efficiency', 'error_pattern', 'workflow', 'tool_choice', 'approach'
2. lesson: a clear, actionable insight (one sentence)
3. confidence: 0.0 to 1.0 based on how strong the evidence is
4. evidence: which task IDs support this lesson

Look for:
- Commands that failed and what fixed them
- Workflows that could be more efficient
- Tools that worked better than others for specific tasks
- Patterns in errors (same error appearing multiple times)
- Approaches that Master corrected (user_correction = true)
- Tasks that took unusually long — why?

Return ONLY a JSON array, no other text:
[
  {{"category": "error_pattern", "lesson": "description here", "confidence": 0.8, "evidence": [42, 45]}}
]

Be specific and actionable. Focus on insights that will change how you approach similar tasks next time."""

    def _parse_lessons(self, llm_response):
        """Extract JSON lessons from LLM response."""
        # Try to find JSON array in response
        text = llm_response.strip()
        # Strip markdown code fences if present
        text = re.sub(r'^```(?:json)?\s*', '', text)
        text = re.sub(r'\s*```$', '', text)

        try:
            data = json.loads(text)
            if isinstance(data, list):
                return data
        except json.JSONDecodeError:
            pass

        # Try to extract JSON array from mixed text
        match = re.search(r'\[[\s\S]*\]', text)
        if match:
            try:
                return json.loads(match.group())
            except json.JSONDecodeError:
                pass

        return []

    def _upsert_lesson(self, lesson):
        """Insert new lesson or update existing similar one. Returns True if new."""
        category = lesson.get('category', 'general')
        text = lesson.get('lesson', '')
        confidence = min(max(lesson.get('confidence', 0.5), 0.0), 0.95)
        evidence = json.dumps(lesson.get('evidence', []))

        if not text:
            return False

        # Check for similar existing lesson
        existing = self._find_similar_lesson(text)
        db = self._db()

        if existing:
            # Update: bump confidence and confirmation count
            new_conf = min(existing['confidence'] + 0.15, 0.95)
            db.execute("""
                UPDATE kali_task_lessons
                SET confidence = ?, times_confirmed = times_confirmed + 1,
                    last_confirmed = CURRENT_TIMESTAMP,
                    evidence = ?
                WHERE id = ?
            """, (new_conf, evidence, existing['id']))
            db.commit()
            return False
        else:
            db.execute("""
                INSERT INTO kali_task_lessons (category, lesson, evidence, confidence)
                VALUES (?, ?, ?, ?)
            """, (category, text, evidence, confidence))
            db.commit()
            return True

    def _find_similar_lesson(self, lesson_text):
        """Find an existing lesson that's similar enough to merge."""
        # Simple keyword overlap check
        words = set(lesson_text.lower().split())
        existing = self._db().execute(
            "SELECT * FROM kali_task_lessons WHERE active = 1"
        ).fetchall()

        for row in existing:
            existing_words = set(row['lesson'].lower().split())
            overlap = len(words & existing_words)
            union = len(words | existing_words)
            if union > 0 and overlap / union > 0.5:  # Jaccard similarity > 50%
                return row
        return None

    def _qualifies_for_skill(self, task):
        """Check if a task should become an auto-skill."""
        if task['exit_code'] != 0 and not task['had_recovery']:
            return False  # Failed without recovery — not a good skill
        if task['commands_count'] >= 3:
            return True  # Multi-step workflow
        if task['had_errors'] and task['had_recovery']:
            return True  # Error recovery is valuable
        if task['user_correction']:
            return True  # Master's correction is a learning moment

        # Check if this task is part of a multi-step session workflow
        # (individual CMDs logged separately but executed in sequence)
        try:
            session_id = task.get('session_id', '')
            if session_id:
                row = self._db().execute('''
                    SELECT COUNT(*) as cnt FROM kali_task_log
                    WHERE session_id = ? AND exit_code = 0
                ''', (session_id,)).fetchone()
                if row and row['cnt'] >= 3:
                    return True  # Part of a 3+ step session
        except Exception:
            pass

        # Check if this command pattern has appeared 3+ times successfully
        try:
            # Normalize command to first word (the tool name)
            cmd_tool = task['command'].strip().split()[0] if task['command'] else ''
            if cmd_tool and cmd_tool not in ('ls', 'cat', 'echo', 'cd', 'pwd', 'whoami', 'date', 'head', 'tail', 'wc'):
                row = self._db().execute('''
                    SELECT COUNT(*) as cnt FROM kali_task_log
                    WHERE command LIKE ? AND exit_code = 0
                ''', (cmd_tool + '%',)).fetchone()
                if row and row['cnt'] >= 5:
                    return True  # Frequently used tool — worth documenting
        except Exception:
            pass

        return False

    # ── LLM Integration ──────────────────────────────────────────────

    def _call_llm(self, prompt, thinking='medium'):
        """Call Ollama LLM for analysis."""
        try:
            from kali_model_helper import get_model
            model, host = get_model(prefer_pinned=True)
        except ImportError:
            model, host = 'glm-5.2:cloud', 'http://127.0.0.1:11434'

        try:
            import requests
            resp = requests.post(f'{host}/api/chat', json={
                'model': model,
                'messages': [{'role': 'user', 'content': prompt}],
                'stream': False,
                'options': {'num_predict': 2048, 'temperature': 0.3}
            }, timeout=120)
            if resp.status_code == 200:
                data = resp.json()
                return data.get('message', {}).get('content', '')
        except Exception:
            pass

        # Fallback: try via CLI
        try:
            result = subprocess.run(
                ['ollama', 'run', model, prompt[:4000]],
                capture_output=True, text=True, timeout=120
            )
            if result.returncode == 0:
                return result.stdout
        except Exception:
            pass

        return None

    # ── Insights for Prompt Injection ────────────────────────────────

    def get_task_insights(self, min_confidence=0.6, limit=10):
        """Get compact text block for injection into cron prompts."""
        lessons = self._db().execute("""
            SELECT category, lesson, confidence, times_confirmed
            FROM kali_task_lessons
            WHERE active = 1 AND confidence >= ?
            ORDER BY confidence DESC, times_confirmed DESC
            LIMIT ?
        """, (min_confidence, limit)).fetchall()

        if not lessons:
            return ""

        lines = ["TASK PERFORMANCE INSIGHTS (from self-improvement):"]
        for l in lessons:
            lines.append(f"- [{l['category']}] {l['lesson']} (confidence: {l['confidence']:.2f}, confirmed {l['times_confirmed']}x)")
        return '\n'.join(lines)

    def get_performance_stats(self):
        """Get overall task performance statistics."""
        db = self._db()
        total = db.execute("SELECT COUNT(*) as c FROM kali_task_log").fetchone()['c']
        success = db.execute("SELECT COUNT(*) as c FROM kali_task_log WHERE exit_code = 0").fetchone()['c']
        failed = db.execute("SELECT COUNT(*) as c FROM kali_task_log WHERE exit_code != 0").fetchone()['c']
        recovered = db.execute("SELECT COUNT(*) as c FROM kali_task_log WHERE had_recovery = 1").fetchone()['c']
        corrected = db.execute("SELECT COUNT(*) as c FROM kali_task_log WHERE user_correction = 1").fetchone()['c']
        avg_dur = db.execute("SELECT AVG(duration_seconds) as a FROM kali_task_log WHERE duration_seconds > 0").fetchone()['a']
        lessons = db.execute("SELECT COUNT(*) as c FROM kali_task_lessons WHERE active = 1").fetchone()['c']
        batches = db.execute("SELECT COUNT(DISTINCT retrospective_batch) as c FROM kali_task_log WHERE retrospective_batch IS NOT NULL").fetchone()['c']

        return {
            'total_tasks': total,
            'successful': success,
            'failed': failed,
            'success_rate': f"{(success/total*100):.1f}%" if total > 0 else "N/A",
            'recovered': recovered,
            'master_corrections': corrected,
            'avg_duration_seconds': round(avg_dur, 1) if avg_dur else 0,
            'active_lessons': lessons,
            'retrospectives_run': batches,
            'unreviewed_weight': self.count_unreviewed_weight()
        }

    # ── Maintenance ──────────────────────────────────────────────────

    def decay_stale_lessons(self, stale_days=30):
        """Reduce confidence on lessons not confirmed recently."""
        cutoff = (datetime.now() - timedelta(days=stale_days)).isoformat()
        self._db().execute("""
            UPDATE kali_task_lessons
            SET confidence = MAX(confidence - 0.1, 0.0)
            WHERE active = 1 AND last_confirmed < ? AND confidence > 0.1
        """, (cutoff,))
        self._db().commit()

    def purge_old_logs(self, days=90):
        """Remove old task logs (lessons are kept)."""
        cutoff = (datetime.now() - timedelta(days=days)).isoformat()
        result = self._db().execute(
            "DELETE FROM kali_task_log WHERE created_at < ? AND retrospective_batch IS NOT NULL",
            (cutoff,)
        )
        self._db().commit()
        return result.rowcount

    # ── Display ──────────────────────────────────────────────────────

    def show_status(self):
        stats = self.get_performance_stats()
        print("=== Kali Task Retrospective — Status ===")
        print(f"Total tasks logged:    {stats['total_tasks']}")
        print(f"Success rate:          {stats['success_rate']}")
        print(f"Recovered from errors: {stats['recovered']}")
        print(f"Master corrections:    {stats['master_corrections']}")
        print(f"Avg duration:          {stats['avg_duration_seconds']}s")
        print(f"Active lessons:        {stats['active_lessons']}")
        print(f"Retrospectives run:    {stats['retrospectives_run']}")
        print(f"Unreviewed weight:     {stats['unreviewed_weight']}/{RETROSPECTIVE_THRESHOLD}")

    def show_lessons(self, min_confidence=0.0):
        lessons = self._db().execute("""
            SELECT * FROM kali_task_lessons
            WHERE active = 1 AND confidence >= ?
            ORDER BY confidence DESC
        """, (min_confidence,)).fetchall()

        if not lessons:
            print("No lessons learned yet.")
            return

        print(f"=== Kali Task Lessons ({len(lessons)}) ===")
        for l in lessons:
            status = "🟢" if l['confidence'] >= 0.6 else "🟡" if l['confidence'] >= 0.3 else "⚪"
            print(f"{status} [{l['category']}] {l['lesson']}")
            print(f"   Confidence: {l['confidence']:.2f} | Confirmed: {l['times_confirmed']}x | Applied: {l['times_applied']}x")
            print(f"   Learned: {l['first_learned']} | Last confirmed: {l['last_confirmed']}")
            print()


# ── CLI ──────────────────────────────────────────────────────────────

def main():
    parser = argparse.ArgumentParser(description='Kali Task Retrospective')
    parser.add_argument('--log', metavar='CMD', help='Log a task execution')
    parser.add_argument('--exit-code', type=int, default=0, help='Exit code of logged task')
    parser.add_argument('--duration', type=float, default=0, help='Duration in seconds')
    parser.add_argument('--task-type', default='cmd_single', help='Task type (cmd_single, cmd_chain, bg_task, durable_task)')
    parser.add_argument('--channel', default='chat2', help='Channel (chat2, telegram, cron)')
    parser.add_argument('--output', default=None, help='Output preview')
    parser.add_argument('--error', default=None, help='Error output')
    parser.add_argument('--desc', default=None, help='Task description')
    parser.add_argument('--commands-count', type=int, default=1, help='Number of commands')
    parser.add_argument('--session', default=None, help='Session id (for skill grouping)')
    parser.add_argument('--review', action='store_true', help='Force retrospective now')
    parser.add_argument('--lessons', action='store_true', help='Show learned lessons')
    parser.add_argument('--min-confidence', type=float, default=0.0, help='Min confidence for --lessons')
    parser.add_argument('--stats', action='store_true', help='Show performance stats')
    parser.add_argument('--status', action='store_true', help='Show system status')
    parser.add_argument('--purge', action='store_true', help='Purge old task logs')
    parser.add_argument('--days', type=int, default=90, help='Days to keep for --purge')
    args = parser.parse_args()

    retro = TaskRetrospective()

    try:
        if args.log:
            task_id = retro.log_task_execution(
                task_type=args.task_type, command=args.log,
                exit_code=args.exit_code, duration_seconds=args.duration,
                channel=args.channel, output_preview=args.output,
                error_output=args.error, description=args.desc,
                commands_count=args.commands_count,
                session_id=args.session,
            )
            print(f"Logged task #{task_id} (weight: {TASK_WEIGHTS.get(args.task_type, 1)})")
            weight = retro.count_unreviewed_weight()
            print(f"Unreviewed weight: {weight}/{RETROSPECTIVE_THRESHOLD}")

        elif args.review:
            print("Running retrospective...")
            result = retro.run_retrospective(force=True)
            print(json.dumps(result, indent=2))

        elif args.lessons:
            retro.show_lessons(min_confidence=args.min_confidence)

        elif args.stats:
            stats = retro.get_performance_stats()
            print(json.dumps(stats, indent=2))

        elif args.status:
            retro.show_status()

        elif args.purge:
            count = retro.purge_old_logs(days=args.days)
            print(f"Purged {count} old task logs (older than {args.days} days)")

        else:
            parser.print_help()
    finally:
        retro.close()


if __name__ == '__main__':
    main()
