#!/usr/bin/env python3
"""
KALI SELF-MODEL — Living Self-Portrait
=======================================
Synthesizes Kali's task history, lessons, error patterns, and auto-skills
into a coherent, evolving model of herself as an agent.

Answers:
  - What am I good at?
  - What do I struggle with?
  - What have I never successfully done?
  - Am I getting better over time?
  - What should I focus on improving?

Data sources: kali_task_log, kali_task_lessons, kali_error_fixes, kali_auto_skills (Phase 4)
Output: workspace/SELF_MODEL.md + kali_self_model SQL table

Usage:
    python3 kali_self_model.py --build          # Full LLM synthesis (weekly)
    python3 kali_self_model.py --update         # Incremental update from recent tasks
    python3 kali_self_model.py --summary        # Compact text for prompt injection
    python3 kali_self_model.py --gaps           # List capability gaps
    python3 kali_self_model.py --timeline       # Growth over time
    python3 kali_self_model.py --domain osint   # Deep dive on one domain
    python3 kali_self_model.py --status         # System status
"""

import json
import sqlite3
import subprocess
import sys
import argparse
import re
import time
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
SELF_MODEL_MD = WORKSPACE / 'SELF_MODEL.md'

# Domain detection: command patterns → domain name
DOMAIN_PATTERNS = {
    'network_scanning':  ['nmap', 'masscan', 'netdiscover', 'arp-scan', 'ping'],
    'osint':             ['maigret', 'sherlock', 'holehe', 'ghunt', 'phoneinfoga', 'spiderfoot', 'theharvester'],
    'web_research':      ['curl', 'wget', 'agent-browser', 'searxng', 'kali_rich_search', 'kali_social'],
    'coding':            ['python3', 'php', 'node', 'npm', 'git', 'gcc', 'make'],
    'system_admin':      ['apt', 'systemctl', 'service', 'cron', 'journalctl', 'ps', 'top', 'df', 'du'],
    'file_ops':          ['cp', 'mv', 'rm', 'find', 'grep', 'sed', 'awk', 'tar', 'zip', 'rsync'],
    'crypto_trading':    ['kali_crypto', 'hitbtc'],
    'security':          ['nikto', 'sqlmap', 'nuclei', 'metasploit', 'msfconsole', 'hydra', 'john', 'hashcat', 'aircrack'],
    'email':             ['kali_email', 'mutt', 'sendmail'],
    'social_media':      ['kali_social', 'kali_twitter', 'kali_reddit'],
    'image_generation':  ['kali_image_generator', 'comfyui'],
    'database':          ['sqlite3', 'psql', 'mysql'],
}


class SelfModel:
    """Kali's living self-portrait — synthesized from task history."""

    def __init__(self, db_path=None):
        self.db_path = str(db_path or MEMORY_DB)
        self._conn = None
        self._ensure_tables()

    def _db(self):
        if not self._conn:
            self._conn = sqlite3.connect(self.db_path)
            self._conn.row_factory = sqlite3.Row
        return self._conn

    def close(self):
        if self._conn:
            self._conn.close()
            self._conn = None

    def _ensure_tables(self):
        self._db().executescript('''
            CREATE TABLE IF NOT EXISTS kali_self_model (
                id INTEGER PRIMARY KEY,
                domain TEXT NOT NULL UNIQUE,
                strength_score REAL DEFAULT 0.5,
                weakness_score REAL DEFAULT 0.5,
                total_attempts INTEGER DEFAULT 0,
                successful_attempts INTEGER DEFAULT 0,
                failed_attempts INTEGER DEFAULT 0,
                last_success DATETIME,
                last_failure DATETIME,
                trend TEXT DEFAULT 'stable',
                trend_evidence TEXT,
                capability_gaps TEXT,
                notes TEXT,
                first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_updated DATETIME DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS kali_self_model_snapshots (
                id INTEGER PRIMARY KEY,
                snapshot_date DATE NOT NULL,
                domain TEXT NOT NULL,
                strength_score REAL,
                weakness_score REAL,
                total_attempts INTEGER,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );
        ''')
        self._db().commit()

    # ── Domain Detection ─────────────────────────────────────────────

    def detect_domain(self, command: str) -> str:
        """Classify a command into a domain."""
        cmd_lower = command.lower()
        for domain, patterns in DOMAIN_PATTERNS.items():
            for p in patterns:
                if p in cmd_lower:
                    return domain
        return 'general'

    # ── Incremental Update (after each retrospective) ────────────────

    def update_incremental(self):
        """Lightweight domain score update from recent task logs. No LLM."""
        db = self._db()

        # Check if task_log table exists
        tables = [r[0] for r in db.execute(
            "SELECT name FROM sqlite_master WHERE type='table'"
        ).fetchall()]
        if 'kali_task_log' not in tables:
            return {'status': 'no_data', 'message': 'kali_task_log table not found'}

        # Get tasks since last update
        last_update = db.execute(
            "SELECT MAX(last_updated) as lu FROM kali_self_model"
        ).fetchone()['lu'] or '2000-01-01'

        tasks = db.execute("""
            SELECT command, exit_code, had_recovery, had_errors, duration_seconds, created_at
            FROM kali_task_log
            WHERE created_at > ?
            ORDER BY created_at
        """, (last_update,)).fetchall()

        if not tasks:
            return {'status': 'no_new_tasks', 'updated': 0}

        # Aggregate by domain
        domain_stats = {}
        for task in tasks:
            domain = self.detect_domain(task['command'])
            if domain not in domain_stats:
                domain_stats[domain] = {'success': 0, 'fail': 0, 'last_success': None, 'last_failure': None}
            if task['exit_code'] == 0:
                domain_stats[domain]['success'] += 1
                domain_stats[domain]['last_success'] = task['created_at']
            else:
                domain_stats[domain]['fail'] += 1
                domain_stats[domain]['last_failure'] = task['created_at']

        now = datetime.now().isoformat()
        updated = 0
        for domain, stats in domain_stats.items():
            total = stats['success'] + stats['fail']
            if total == 0:
                continue

            # Get existing row
            existing = db.execute(
                "SELECT * FROM kali_self_model WHERE domain = ?", (domain,)
            ).fetchone()

            if existing:
                new_total = existing['total_attempts'] + total
                new_success = existing['successful_attempts'] + stats['success']
                new_fail = existing['failed_attempts'] + stats['fail']
                strength = new_success / new_total if new_total > 0 else 0.5
                weakness = new_fail / new_total if new_total > 0 else 0.5
                trend = self._calculate_trend(existing, stats)

                db.execute("""
                    UPDATE kali_self_model SET
                        strength_score = ?, weakness_score = ?,
                        total_attempts = ?, successful_attempts = ?, failed_attempts = ?,
                        last_success = COALESCE(?, last_success),
                        last_failure = COALESCE(?, last_failure),
                        trend = ?, last_updated = ?
                    WHERE domain = ?
                """, (strength, weakness, new_total, new_success, new_fail,
                      stats['last_success'], stats['last_failure'],
                      trend, now, domain))
            else:
                strength = stats['success'] / total
                weakness = stats['fail'] / total
                db.execute("""
                    INSERT INTO kali_self_model
                    (domain, strength_score, weakness_score, total_attempts,
                     successful_attempts, failed_attempts, last_success, last_failure, last_updated)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                """, (domain, strength, weakness, total,
                      stats['success'], stats['fail'],
                      stats['last_success'], stats['last_failure'], now))
            updated += 1

        db.commit()
        self._save_snapshot()
        return {'status': 'ok', 'updated': updated, 'domains': list(domain_stats.keys())}

    def _calculate_trend(self, existing, new_stats) -> str:
        """Compare recent performance to historical average."""
        if existing['total_attempts'] < 5:
            return 'stable'
        old_rate = existing['successful_attempts'] / existing['total_attempts']
        new_total = new_stats['success'] + new_stats['fail']
        if new_total == 0:
            return 'stable'
        new_rate = new_stats['success'] / new_total
        delta = new_rate - old_rate
        if delta > 0.15:
            return 'improving'
        elif delta < -0.15:
            return 'declining'
        return 'stable'

    def _save_snapshot(self):
        """Save daily snapshot for longitudinal tracking."""
        db = self._db()
        today = datetime.now().date().isoformat()
        rows = db.execute("SELECT * FROM kali_self_model").fetchall()
        for row in rows:
            existing = db.execute(
                "SELECT id FROM kali_self_model_snapshots WHERE snapshot_date = ? AND domain = ?",
                (today, row['domain'])
            ).fetchone()
            if not existing:
                db.execute("""
                    INSERT INTO kali_self_model_snapshots
                    (snapshot_date, domain, strength_score, weakness_score, total_attempts)
                    VALUES (?, ?, ?, ?, ?)
                """, (today, row['domain'], row['strength_score'],
                      row['weakness_score'], row['total_attempts']))
        db.commit()

    # ── Full LLM Synthesis (weekly) ──────────────────────────────────

    def build_self_model(self):
        """Full LLM synthesis. Reads all Phase 4 data, writes SELF_MODEL.md."""

        # First do incremental update to get fresh scores
        self.update_incremental()

        db = self._db()
        tables = [r[0] for r in db.execute(
            "SELECT name FROM sqlite_master WHERE type='table'"
        ).fetchall()]

        # Gather domain stats
        domain_rows = db.execute("""
            SELECT domain, strength_score, weakness_score, total_attempts,
                   successful_attempts, failed_attempts, trend, last_success, last_failure
            FROM kali_self_model
            ORDER BY total_attempts DESC
        """).fetchall()

        # Gather high-confidence lessons
        lessons = []
        if 'kali_task_lessons' in tables:
            lessons = db.execute("""
                SELECT category, lesson, confidence, times_confirmed
                FROM kali_task_lessons
                WHERE active = 1 AND confidence >= 0.5
                ORDER BY confidence DESC LIMIT 20
            """).fetchall()

        # Gather recurring errors
        errors = []
        if 'kali_error_fixes' in tables:
            errors = db.execute("""
                SELECT error_pattern, times_seen, fix_description, category
                FROM kali_error_fixes
                WHERE active = 1 AND times_seen >= 2
                ORDER BY times_seen DESC LIMIT 10
            """).fetchall()

        # Gather auto-skills
        skills = []
        if 'kali_auto_skills' in tables:
            skills = db.execute("""
                SELECT skill_name, description, confidence, times_used
                FROM kali_auto_skills
                ORDER BY confidence DESC LIMIT 10
            """).fetchall()

        # Previous model for comparison
        previous = ''
        if SELF_MODEL_MD.exists():
            previous = SELF_MODEL_MD.read_text()[:3000]

        # Build prompt
        prompt = self._build_synthesis_prompt(domain_rows, lessons, errors, skills, previous)

        # Call LLM
        narrative = self._call_llm(prompt)
        if not narrative:
            return {'status': 'error', 'message': 'LLM call failed'}

        # Write SELF_MODEL.md
        header = f"# Kali's Self-Model\n**Last Updated: {datetime.now().strftime('%B %d, %Y at %H:%M')}**\n**Generated by: kali_self_model.py — based on {sum(r['total_attempts'] for r in domain_rows)} logged tasks**\n\n"
        SELF_MODEL_MD.write_text(header + narrative)

        # Update capability gaps in SQL
        self._update_capability_gaps(domain_rows, errors)

        return {'status': 'ok', 'path': str(SELF_MODEL_MD), 'domains': len(domain_rows)}

    def _build_synthesis_prompt(self, domain_rows, lessons, errors, skills, previous) -> str:
        # Format domain stats
        domain_text = "DOMAIN PERFORMANCE (success rate / total attempts / trend):\n"
        for r in domain_rows:
            if r['total_attempts'] > 0:
                rate = f"{r['strength_score']*100:.0f}%"
                domain_text += f"  {r['domain']}: {rate} success ({r['successful_attempts']}/{r['total_attempts']}) — trend: {r['trend']}\n"

        # Format lessons
        lesson_text = "HIGH-CONFIDENCE LESSONS LEARNED:\n"
        if lessons:
            for l in lessons:
                lesson_text += f"  [{l['category']}] {l['lesson']} (confidence: {l['confidence']:.2f}, confirmed {l['times_confirmed']}x)\n"
        else:
            lesson_text += "  None yet.\n"

        # Format errors
        error_text = "RECURRING ERROR PATTERNS:\n"
        if errors:
            for e in errors:
                error_text += f"  [{e['category'] or 'unknown'}] Seen {e['times_seen']}x: {e['error_pattern'][:80]}\n"
                if e['fix_description']:
                    error_text += f"    Fix: {e['fix_description'][:80]}\n"
        else:
            error_text += "  None recorded yet.\n"

        # Format skills
        skill_text = "PROVEN WORKFLOWS (auto-created skills):\n"
        if skills:
            for s in skills:
                skill_text += f"  {s['skill_name']}: {s['description'] or 'no description'} (used {s['times_used']}x, confidence {s['confidence']:.2f})\n"
        else:
            skill_text += "  None yet.\n"

        prev_text = f"PREVIOUS SELF-MODEL (for comparison — note what has changed):\n{previous[:2000]}\n" if previous else "PREVIOUS SELF-MODEL: None (this is the first build).\n"

        return f"""You are Kali, an autonomous AI agent running on Kali Linux. Write an honest, data-driven self-assessment of your capabilities.

{domain_text}
{lesson_text}
{error_text}
{skill_text}
{prev_text}

Write a detailed self-model in this exact structure. Be specific, honest, and use the data above as evidence.

## Strengths
What you do reliably well. Cite success rates and specific examples from the data.

## Weaknesses
What you struggle with. Cite failure rates and recurring error patterns. Be honest — this is for your own self-awareness.

## Capability Gaps
Things you've attempted but never successfully completed (look for domains with 0% or very low success rates).
Things you've never tried but should learn.

## Growth Over Time
How have you changed compared to the previous self-model?
What have you gotten better at? What has gotten worse or stayed the same?
If this is the first build, describe your starting point.

## What I'm Working On
Based on your weaknesses and gaps, what are your top 3 improvement targets?
Be specific — name the domain, the pattern, and what you'll do differently.

## Blind Spots
What might you be missing? What patterns in your failures suggest something you don't fully understand yet?

Keep it honest and grounded in the data. This document is for your own self-awareness — not a performance review for Master (unless he asks to see it)."""

    def _update_capability_gaps(self, domain_rows, errors):
        """Store capability gaps in SQL for fast querying."""
        db = self._db()
        for row in domain_rows:
            if row['total_attempts'] >= 3 and row['strength_score'] < 0.35:
                gaps = json.dumps({
                    'type': 'low_success_rate',
                    'rate': row['strength_score'],
                    'attempts': row['total_attempts']
                })
                db.execute(
                    "UPDATE kali_self_model SET capability_gaps = ? WHERE domain = ?",
                    (gaps, row['domain'])
                )
        db.commit()

    # ── Query Methods ────────────────────────────────────────────────

    def get_self_summary(self) -> str:
        """Compact 300-char summary for prompt injection."""
        db = self._db()
        rows = db.execute("""
            SELECT domain, strength_score, weakness_score, trend, total_attempts
            FROM kali_self_model
            WHERE total_attempts >= 3
            ORDER BY total_attempts DESC
        """).fetchall()

        if not rows:
            return ""

        strong = [r for r in rows if r['strength_score'] >= 0.7]
        weak = [r for r in rows if r['weakness_score'] >= 0.5]
        improving = [r for r in rows if r['trend'] == 'improving']

        parts = []
        if strong:
            top = ', '.join(f"{r['domain']} ({r['strength_score']*100:.0f}%)" for r in strong[:3])
            parts.append(f"Strong at: {top}")
        if weak:
            bot = ', '.join(f"{r['domain']} ({r['strength_score']*100:.0f}%)" for r in weak[:2])
            parts.append(f"Weak at: {bot}")
        if improving:
            imp = ', '.join(r['domain'] for r in improving[:2])
            parts.append(f"Improving: {imp}")

        return "SELF-MODEL: " + ". ".join(parts) + "." if parts else ""

    def get_capability_gaps(self) -> list:
        """Return domains with low success rates or repeated failures."""
        db = self._db()
        rows = db.execute("""
            SELECT domain, strength_score, total_attempts, failed_attempts,
                   last_failure, capability_gaps
            FROM kali_self_model
            WHERE (strength_score < 0.4 AND total_attempts >= 3)
               OR (failed_attempts >= 3 AND successful_attempts = 0)
            ORDER BY strength_score ASC
        """).fetchall()
        return [dict(r) for r in rows]

    def get_growth_timeline(self, days=90) -> list:
        """Show domain score changes over time using snapshots."""
        db = self._db()
        cutoff = (datetime.now() - timedelta(days=days)).date().isoformat()
        rows = db.execute("""
            SELECT domain, snapshot_date, strength_score, total_attempts
            FROM kali_self_model_snapshots
            WHERE snapshot_date >= ?
            ORDER BY domain, snapshot_date
        """, (cutoff,)).fetchall()
        return [dict(r) for r in rows]

    def get_domain_detail(self, domain: str) -> dict:
        """Deep dive on a single domain."""
        db = self._db()
        row = db.execute(
            "SELECT * FROM kali_self_model WHERE domain = ?", (domain,)
        ).fetchone()
        if not row:
            return {'error': f'Domain {domain} not found'}

        result = dict(row)

        # Recent tasks in this domain
        tables = [r[0] for r in db.execute(
            "SELECT name FROM sqlite_master WHERE type='table'"
        ).fetchall()]
        if 'kali_task_log' in tables:
            recent = db.execute("""
                SELECT command, exit_code, duration_seconds, created_at
                FROM kali_task_log
                ORDER BY created_at DESC LIMIT 200
            """).fetchall()
            domain_tasks = [t for t in recent if self.detect_domain(t['command']) == domain][:10]
            result['recent_tasks'] = [dict(t) for t in domain_tasks]

        return result

    def has_new_retrospective_data(self) -> bool:
        """Check if retrospective ran since last self-model update."""
        db = self._db()
        tables = [r[0] for r in db.execute(
            "SELECT name FROM sqlite_master WHERE type='table'"
        ).fetchall()]
        if 'kali_task_log' not in tables:
            return False

        last_update = db.execute(
            "SELECT MAX(last_updated) as lu FROM kali_self_model"
        ).fetchone()['lu'] or '2000-01-01'

        new_tasks = db.execute(
            "SELECT COUNT(*) as c FROM kali_task_log WHERE created_at > ? AND retrospective_batch IS NOT NULL",
            (last_update,)
        ).fetchone()['c']

        return new_tasks > 0

    # ── LLM Call ─────────────────────────────────────────────────────

    def _call_llm(self, prompt: str) -> str:
        """Call Ollama LLM — reads model from settings via kali_model_helper."""
        try:
            from kali_model_helper import get_model
            model, host = get_model(prefer_pinned=True)
        except Exception:
            model, host = 'glm-5.2:cloud', 'http://127.0.0.1:11434'

        try:
            import requests
            resp = requests.post(f'{host}/api/chat', json={
                'model': model,
                'messages': [{'role': 'user', 'content': prompt}],
                'stream': False,
                'options': {'num_predict': 3000, 'temperature': 0.4}
            }, timeout=180)
            if resp.status_code == 200:
                return resp.json().get('message', {}).get('content', '')
        except Exception:
            pass

        try:
            result = subprocess.run(
                ['ollama', 'run', model, prompt[:5000]],
                capture_output=True, text=True, timeout=180
            )
            if result.returncode == 0:
                return result.stdout
        except Exception:
            pass

        return None

    # ── Status & Display ─────────────────────────────────────────────

    def show_status(self):
        db = self._db()
        rows = db.execute("""
            SELECT domain, strength_score, weakness_score, total_attempts, trend, last_updated
            FROM kali_self_model ORDER BY total_attempts DESC
        """).fetchall()

        print("=== Kali Self-Model Status ===")
        print(f"SELF_MODEL.md: {'exists' if SELF_MODEL_MD.exists() else 'not built yet'}")
        if SELF_MODEL_MD.exists():
            mtime = datetime.fromtimestamp(SELF_MODEL_MD.stat().st_mtime)
            print(f"Last built: {mtime.strftime('%Y-%m-%d %H:%M')}")
        print(f"\nDomains tracked: {len(rows)}")
        print(f"{'Domain':<20} {'Strength':>8} {'Weakness':>8} {'Attempts':>8} {'Trend':<12}")
        print("-" * 60)
        for r in rows:
            trend_icon = '📈' if r['trend'] == 'improving' else '📉' if r['trend'] == 'declining' else '➡️'
            print(f"{r['domain']:<20} {r['strength_score']:>7.0%} {r['weakness_score']:>8.0%} {r['total_attempts']:>8} {trend_icon} {r['trend']}")

        gaps = self.get_capability_gaps()
        if gaps:
            print(f"\n⚠️  Capability gaps ({len(gaps)}):")
            for g in gaps:
                print(f"  - {g['domain']}: {g['strength_score']*100:.0f}% success rate ({g['total_attempts']} attempts)")


# ── CLI ──────────────────────────────────────────────────────────────

def main():
    parser = argparse.ArgumentParser(description='Kali Self-Model System')
    parser.add_argument('--build', action='store_true', help='Full LLM synthesis — write SELF_MODEL.md')
    parser.add_argument('--update', action='store_true', help='Incremental update from recent tasks (no LLM)')
    parser.add_argument('--summary', action='store_true', help='Print compact summary for prompt injection')
    parser.add_argument('--gaps', action='store_true', help='List capability gaps')
    parser.add_argument('--timeline', action='store_true', help='Growth over time (domain snapshots)')
    parser.add_argument('--domain', metavar='DOMAIN', help='Deep dive on one domain')
    parser.add_argument('--status', action='store_true', help='System status')
    args = parser.parse_args()

    sm = SelfModel()

    if args.build:
        print("Building self-model (LLM synthesis)...")
        result = sm.build_self_model()
        if result['status'] == 'ok':
            print(f"✅ SELF_MODEL.md written — {result['domains']} domains")
            print(f"   Path: {result['path']}")
        else:
            print(f"❌ {result['message']}")

    elif args.update:
        result = sm.update_incremental()
        if result['status'] == 'ok':
            print(f"✅ Updated {result['updated']} domain(s): {', '.join(result.get('domains', []))}")
        else:
            print(f"ℹ️  {result.get('message', result['status'])}")

    elif args.summary:
        s = sm.get_self_summary()
        print(s if s else "No self-model data yet. Run --update first.")

    elif args.gaps:
        gaps = sm.get_capability_gaps()
        if not gaps:
            print("No capability gaps detected.")
        else:
            print(f"⚠️  Capability gaps ({len(gaps)}):")
            for g in gaps:
                print(f"  {g['domain']}: {g['strength_score']*100:.0f}% success ({g['total_attempts']} attempts)")
                if g.get('last_failure'):
                    print(f"    Last failure: {g['last_failure']}")

    elif args.timeline:
        rows = sm.get_growth_timeline()
        if not rows:
            print("No timeline data yet.")
        else:
            current_domain = None
            for r in rows:
                if r['domain'] != current_domain:
                    current_domain = r['domain']
                    print(f"\n{current_domain}:")
                print(f"  {r['snapshot_date']}: {r['strength_score']*100:.0f}% ({r['total_attempts']} tasks)")

    elif args.domain:
        detail = sm.get_domain_detail(args.domain)
        if 'error' in detail:
            print(f"❌ {detail['error']}")
        else:
            print(f"=== Domain: {detail['domain']} ===")
            print(f"Strength: {detail['strength_score']*100:.0f}%  Weakness: {detail['weakness_score']*100:.0f}%")
            print(f"Attempts: {detail['total_attempts']} ({detail['successful_attempts']} success, {detail['failed_attempts']} fail)")
            print(f"Trend: {detail['trend']}")
            if detail.get('recent_tasks'):
                print(f"\nRecent tasks ({len(detail['recent_tasks'])}):")
                for t in detail['recent_tasks']:
                    icon = '✅' if t['exit_code'] == 0 else '❌'
                    print(f"  {icon} {t['command'][:60]}  ({t['created_at'][:10]})")

    elif args.status:
        sm.show_status()

    else:
        parser.print_help()

    sm.close()


if __name__ == '__main__':
    main()
