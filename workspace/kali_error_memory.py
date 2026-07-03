#!/usr/bin/env python3
"""
KALI ERROR MEMORY — Never Repeat The Same Mistake
===================================================
Captures error→fix pairs from task execution. When a command fails
and then succeeds, the error and fix are paired and indexed via FTS5.
Before executing similar commands, known fixes can be injected into context.

Part of Phase 4: Self-Improvement System.

Usage:
    # Log an error
    python3 kali_error_memory.py --log-error "Permission denied" --command "nmap -sV" --context "network scan"

    # Log a fix for the last error
    python3 kali_error_memory.py --log-fix --fix-command "sudo nmap -sV" --fix-desc "Need sudo for SYN scan"

    # Search for known fixes
    python3 kali_error_memory.py --search "SearXNG 0 results"

    # Stats and maintenance
    python3 kali_error_memory.py --stats
    python3 kali_error_memory.py --list
    python3 kali_error_memory.py --decay

    # Python API
    from kali_error_memory import ErrorMemory
    em = ErrorMemory()
    error_id = em.log_error("Permission denied", command="nmap -sV", context="network scan")
    em.log_fix(error_id, fix_command="sudo nmap -sV", fix_description="Need sudo for SYN scan")
    fixes = em.find_fix_for_error("Permission denied")
"""

import json
import sqlite3
import re
import sys
import argparse
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'


class ErrorMemory:
    def __init__(self, db_path=None):
        self.db_path = db_path or MEMORY_DB
        self._conn = None
        self._last_error_id = None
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
            CREATE TABLE IF NOT EXISTS kali_error_fixes (
                id INTEGER PRIMARY KEY,
                error_pattern TEXT NOT NULL,
                error_normalized TEXT,
                error_context TEXT,
                command_that_failed TEXT,
                fix_description TEXT,
                fix_command TEXT,
                category TEXT,
                confidence REAL DEFAULT 0.7,
                times_seen INTEGER DEFAULT 1,
                times_fix_worked INTEGER DEFAULT 0,
                first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
                active INTEGER DEFAULT 1
            );

            CREATE INDEX IF NOT EXISTS idx_error_fixes_active ON kali_error_fixes(active, confidence);
        """)

        # Create FTS5 table if it doesn't exist
        try:
            db.execute("""
                CREATE VIRTUAL TABLE IF NOT EXISTS kali_error_fixes_fts USING fts5(
                    error_normalized,
                    error_context,
                    fix_description,
                    content='kali_error_fixes',
                    content_rowid='id'
                )
            """)
        except sqlite3.OperationalError:
            pass  # Already exists

        # Create sync triggers (ignore if exist)
        for trigger_sql in [
            """CREATE TRIGGER IF NOT EXISTS kali_error_fixes_ai AFTER INSERT ON kali_error_fixes BEGIN
                INSERT INTO kali_error_fixes_fts(rowid, error_normalized, error_context, fix_description)
                VALUES (new.id, new.error_normalized, new.error_context, new.fix_description);
            END""",
            """CREATE TRIGGER IF NOT EXISTS kali_error_fixes_ad AFTER DELETE ON kali_error_fixes BEGIN
                INSERT INTO kali_error_fixes_fts(kali_error_fixes_fts, rowid, error_normalized, error_context, fix_description)
                VALUES ('delete', old.id, old.error_normalized, old.error_context, old.fix_description);
            END""",
            """CREATE TRIGGER IF NOT EXISTS kali_error_fixes_au AFTER UPDATE ON kali_error_fixes BEGIN
                INSERT INTO kali_error_fixes_fts(kali_error_fixes_fts, rowid, error_normalized, error_context, fix_description)
                VALUES ('delete', old.id, old.error_normalized, old.error_context, old.fix_description);
                INSERT INTO kali_error_fixes_fts(rowid, error_normalized, error_context, fix_description)
                VALUES (new.id, new.error_normalized, new.error_context, new.fix_description);
            END"""
        ]:
            try:
                db.execute(trigger_sql)
            except sqlite3.OperationalError:
                pass

        db.commit()

    # ── Normalization ────────────────────────────────────────────────

    @staticmethod
    def normalize_error(error_text):
        """Strip variable data so similar errors match in FTS5."""
        if not error_text:
            return ''
        text = error_text
        text = re.sub(r'/[\w/.\-]+', '<PATH>', text)
        text = re.sub(r'\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}', '<IP>', text)
        text = re.sub(r':\d{2,5}\b', ':<PORT>', text)
        text = re.sub(r'[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}',
                       '<UUID>', text, flags=re.IGNORECASE)
        text = re.sub(r'\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}', '<TIMESTAMP>', text)
        text = re.sub(r'\b\d{5,}\b', '<NUM>', text)
        return text.strip()

    # ── Error Logging ────────────────────────────────────────────────

    def log_error(self, error_text, command=None, context=None, category=None):
        """Record a command failure. Returns error_id."""
        normalized = self.normalize_error(error_text)

        # Check if we've seen this normalized error before
        existing = self._find_existing_error(normalized)
        db = self._db()

        if existing:
            # Bump times_seen
            db.execute("""
                UPDATE kali_error_fixes
                SET times_seen = times_seen + 1, last_seen = CURRENT_TIMESTAMP
                WHERE id = ?
            """, (existing['id'],))
            db.commit()
            self._last_error_id = existing['id']
            return existing['id']
        else:
            db.execute("""
                INSERT INTO kali_error_fixes
                (error_pattern, error_normalized, error_context, command_that_failed, category)
                VALUES (?, ?, ?, ?, ?)
            """, (error_text[:1000], normalized[:1000], (context or '')[:500],
                  (command or '')[:500], category))
            db.commit()
            error_id = db.execute("SELECT last_insert_rowid()").fetchone()[0]
            self._last_error_id = error_id
            return error_id

    def _find_existing_error(self, normalized_error):
        """Find an existing error with the same normalized pattern."""
        if not normalized_error:
            return None
        # Exact match on normalized text
        row = self._db().execute(
            "SELECT * FROM kali_error_fixes WHERE error_normalized = ? AND active = 1",
            (normalized_error,)
        ).fetchone()
        return row

    def log_fix(self, error_id=None, fix_command=None, fix_description=None):
        """Pair a fix with a previous error."""
        if error_id is None:
            error_id = self._last_error_id
        if error_id is None:
            return False

        db = self._db()
        db.execute("""
            UPDATE kali_error_fixes
            SET fix_command = ?, fix_description = ?,
                times_fix_worked = times_fix_worked + 1,
                last_seen = CURRENT_TIMESTAMP
            WHERE id = ?
        """, ((fix_command or '')[:500], (fix_description or '')[:500], error_id))
        db.commit()
        return True

    def auto_pair_fix(self, command, exit_code, previous_error_id=None):
        """Detect if a successful command fixes a previous error."""
        if exit_code != 0:
            return False
        if previous_error_id is None:
            previous_error_id = self._last_error_id
        if previous_error_id is None:
            return False

        # Check if the previous error has no fix yet
        row = self._db().execute(
            "SELECT * FROM kali_error_fixes WHERE id = ? AND fix_command IS NULL",
            (previous_error_id,)
        ).fetchone()

        if row:
            self.log_fix(
                error_id=previous_error_id,
                fix_command=command,
                fix_description=f"Resolved by running: {command[:200]}"
            )
            self._last_error_id = None  # Reset
            return True
        return False

    # ── Fix Lookup ───────────────────────────────────────────────────

    def find_fix_for_error(self, error_text, limit=3):
        """Search for known fixes matching an error pattern."""
        normalized = self.normalize_error(error_text)
        if not normalized:
            return []

        # FTS5 search
        try:
            rows = self._db().execute("""
                SELECT ef.*, fts.rank
                FROM kali_error_fixes_fts fts
                JOIN kali_error_fixes ef ON ef.id = fts.rowid
                WHERE kali_error_fixes_fts MATCH ?
                AND ef.active = 1 AND ef.fix_description IS NOT NULL
                ORDER BY rank
                LIMIT ?
            """, (normalized, limit)).fetchall()
            return [dict(r) for r in rows]
        except sqlite3.OperationalError:
            pass

        # Fallback: LIKE search on normalized
        words = normalized.split()[:5]  # First 5 words
        if not words:
            return []
        like_pattern = '%' + '%'.join(words) + '%'
        rows = self._db().execute("""
            SELECT * FROM kali_error_fixes
            WHERE error_normalized LIKE ? AND active = 1 AND fix_description IS NOT NULL
            ORDER BY confidence DESC, times_fix_worked DESC
            LIMIT ?
        """, (like_pattern, limit)).fetchall()
        return [dict(r) for r in rows]

    def get_error_context(self, limit=5):
        """Compact text for prompt injection — top known error-fix pairs."""
        rows = self._db().execute("""
            SELECT error_pattern, fix_description, fix_command, confidence, times_fix_worked
            FROM kali_error_fixes
            WHERE active = 1 AND fix_description IS NOT NULL AND confidence >= 0.6
            ORDER BY times_seen DESC, confidence DESC
            LIMIT ?
        """, (limit,)).fetchall()

        if not rows:
            return ""

        lines = ["KNOWN ERROR FIXES (from past experience):"]
        for r in rows:
            line = f"- Error: \"{r['error_pattern'][:100]}\" → Fix: {r['fix_description']}"
            if r['fix_command']:
                line += f" (cmd: {r['fix_command'][:80]})"
            lines.append(line)
        return '\n'.join(lines)

    # ── Maintenance ──────────────────────────────────────────────────

    def decay_stale_fixes(self, stale_days=60):
        """Reduce confidence on fixes not seen recently."""
        cutoff = (datetime.now() - timedelta(days=stale_days)).isoformat()
        self._db().execute("""
            UPDATE kali_error_fixes
            SET confidence = MAX(confidence - 0.05, 0.1)
            WHERE active = 1 AND last_seen < ? AND confidence > 0.1
        """, (cutoff,))
        self._db().commit()

    def get_error_stats(self):
        """Error frequency and fix statistics."""
        db = self._db()
        total = db.execute("SELECT COUNT(*) as c FROM kali_error_fixes WHERE active = 1").fetchone()['c']
        with_fix = db.execute("SELECT COUNT(*) as c FROM kali_error_fixes WHERE active = 1 AND fix_description IS NOT NULL").fetchone()['c']
        total_seen = db.execute("SELECT COALESCE(SUM(times_seen), 0) as c FROM kali_error_fixes WHERE active = 1").fetchone()['c']
        total_fixed = db.execute("SELECT COALESCE(SUM(times_fix_worked), 0) as c FROM kali_error_fixes WHERE active = 1").fetchone()['c']

        # Top recurring errors
        top_errors = db.execute("""
            SELECT error_pattern, times_seen, fix_description
            FROM kali_error_fixes WHERE active = 1
            ORDER BY times_seen DESC LIMIT 5
        """).fetchall()

        return {
            'unique_errors': total,
            'errors_with_fixes': with_fix,
            'fix_rate': f"{(with_fix/total*100):.0f}%" if total > 0 else "N/A",
            'total_error_occurrences': total_seen,
            'total_fixes_applied': total_fixed,
            'top_recurring': [{'error': r['error_pattern'][:80], 'seen': r['times_seen'],
                              'has_fix': r['fix_description'] is not None} for r in top_errors]
        }

    # ── Display ──────────────────────────────────────────────────────

    def show_list(self):
        rows = self._db().execute("""
            SELECT * FROM kali_error_fixes WHERE active = 1
            ORDER BY times_seen DESC
        """).fetchall()

        if not rows:
            print("No error-fix pairs recorded yet.")
            return

        print(f"=== Kali Error Memory ({len(rows)} entries) ===")
        for r in rows:
            has_fix = "✅" if r['fix_description'] else "❌"
            print(f"\n{has_fix} Error #{r['id']} (seen {r['times_seen']}x, confidence {r['confidence']:.2f})")
            print(f"   Error: {r['error_pattern'][:120]}")
            print(f"   Command: {r['command_that_failed'] or 'N/A'}")
            if r['fix_description']:
                print(f"   Fix: {r['fix_description']}")
                if r['fix_command']:
                    print(f"   Fix cmd: {r['fix_command']}")
                print(f"   Fix worked: {r['times_fix_worked']}x")


# ── CLI ──────────────────────────────────────────────────────────────

def main():
    parser = argparse.ArgumentParser(description='Kali Error Memory')
    parser.add_argument('--log-error', metavar='ERROR', help='Log an error')
    parser.add_argument('--command', help='Command that failed (with --log-error)')
    parser.add_argument('--context', help='What was being done (with --log-error)')
    parser.add_argument('--category', help='Error category (permission, dependency, config, syntax, network, timeout, resource)')
    parser.add_argument('--log-fix', action='store_true', help='Log a fix for the last error')
    parser.add_argument('--error-id', type=int, help='Error ID to fix (with --log-fix)')
    parser.add_argument('--fix-command', help='Command that fixed it')
    parser.add_argument('--fix-desc', help='Description of the fix')
    parser.add_argument('--search', metavar='ERROR', help='Search for known fixes')
    parser.add_argument('--stats', action='store_true', help='Error statistics')
    parser.add_argument('--list', action='store_true', help='List all error-fix pairs')
    parser.add_argument('--decay', action='store_true', help='Decay stale fixes')
    args = parser.parse_args()

    em = ErrorMemory()

    try:
        if args.log_error:
            error_id = em.log_error(args.log_error, command=args.command,
                                     context=args.context, category=args.category)
            print(f"Logged error #{error_id}")

        elif args.log_fix:
            success = em.log_fix(error_id=args.error_id,
                                  fix_command=args.fix_command,
                                  fix_description=args.fix_desc)
            print("Fix logged." if success else "No error to fix (provide --error-id).")

        elif args.search:
            fixes = em.find_fix_for_error(args.search)
            if fixes:
                print(f"Found {len(fixes)} known fix(es):")
                for f in fixes:
                    print(f"  #{f['id']}: {f['fix_description']}")
                    if f.get('fix_command'):
                        print(f"    Command: {f['fix_command']}")
            else:
                print("No known fixes for this error.")

        elif args.stats:
            stats = em.get_error_stats()
            print(json.dumps(stats, indent=2))

        elif args.list:
            em.show_list()

        elif args.decay:
            em.decay_stale_fixes()
            print("Stale fixes decayed.")

        else:
            parser.print_help()
    finally:
        em.close()


if __name__ == '__main__':
    main()
