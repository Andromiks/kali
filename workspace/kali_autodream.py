#!/usr/bin/env python3
"""
KALI AUTODREAM — Nightly Memory Consolidation
==============================================
Runs at 3 AM. Reviews the past 24 hours of conversations, classifies every
message by importance, writes daily summary files, and marks noise as
consolidated so search deprioritizes it.

This is NOT the dream engine (kali_dream_engine.py handles creative reflection).
This is memory hygiene — turning a hoarder's house into a curated library.

What it does:
  1. CHECK LOCK — skip if already running or ran < 20h ago
  2. GATHER — pull unconsolidated messages from unified_conversations
  3. CLASSIFY — LLM scores each message: importance, emotion, actionability
  4. CONSOLIDATE — write daily_summary, lessons_extracted, key_facts .md files
  5. ARCHIVE — mark consolidated messages in DB

Output files (in workspace/memory/):
  daily_summary_YYYY-MM-DD.md     — what happened today in ~20 lines
  lessons_extracted_YYYY-MM-DD.md — what was learned
  key_facts_YYYY-MM-DD.md         — new permanent facts

Usage:
    python3 kali_autodream.py --run           # Run consolidation now
    python3 kali_autodream.py --run --force   # Skip lock/cooldown checks
    python3 kali_autodream.py --status        # Show last run, pending messages
    python3 kali_autodream.py --preview       # Show what would be classified (no changes)
    python3 kali_autodream.py --list-summaries # List generated summary files
"""

import json
import sqlite3
import sys
import argparse
import hashlib
import urllib.request
import urllib.error
from pathlib import Path
from datetime import datetime, timedelta

WORKSPACE   = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB   = WORKSPACE / 'memory_system' / 'kali_memory.db'
MEMORY_DIR  = WORKSPACE / 'memory'
SETTINGS    = WORKSPACE / 'dashboard' / 'settings.json'
LOCK_FILE   = WORKSPACE / 'kali_autodream.lock'

COOLDOWN_HOURS   = 20      # minimum hours between runs
MIN_SESSIONS     = 3       # skip if fewer than this many new sessions
BATCH_SIZE       = 80      # max messages to send to LLM at once
DISCARD_THRESHOLD    = 3   # importance <= this → discard
SUMMARIZE_THRESHOLD  = 7   # importance <= this → summarize (else keep verbatim)


# ── Helpers ──────────────────────────────────────────────────────────────────

def load_settings() -> dict:
    if SETTINGS.exists():
        try:
            return json.loads(SETTINGS.read_text())
        except Exception:
            pass
    return {}


def get_model() -> tuple[str, str]:
    """Return (model_name, base_url) — reads from settings via kali_model_helper."""
    try:
        from kali_model_helper import get_model as _get
        return _get(prefer_pinned=True)
    except Exception:
        pass
    # Direct fallback if helper unavailable
    s = load_settings()
    model  = s.get('default_model', 'glm-5.2:cloud')
    source = s.get('default_source', 'local')
    base   = 'http://127.0.0.1:11434' if source == 'local' else 'http://127.0.0.1:11434'
    return model, base


def check_feature_flag() -> bool:
    s = load_settings()
    return bool(s.get('feature_toggles', {}).get('autodream', True))


def ollama_chat(prompt: str, system: str = '') -> str:
    """Call Ollama chat API with the configured default model."""
    model, base = get_model()
    payload = {
        'model': model,
        'stream': False,
        'messages': []
    }
    if system:
        payload['messages'].append({'role': 'system', 'content': system})
    payload['messages'].append({'role': 'user', 'content': prompt})

    data = json.dumps(payload).encode()
    req  = urllib.request.Request(
        f'{base}/api/chat',
        data=data,
        headers={'Content-Type': 'application/json'},
        method='POST'
    )
    try:
        with urllib.request.urlopen(req, timeout=120) as resp:
            result = json.loads(resp.read())
            return result.get('message', {}).get('content', '').strip()
    except Exception as e:
        raise RuntimeError(f"Ollama call failed: {e}")


def db_connect():
    conn = sqlite3.connect(str(MEMORY_DB))
    conn.row_factory = sqlite3.Row
    return conn


def ensure_schema(conn):
    """Add consolidated column and autodream log table if missing."""
    cols = [c[1] for c in conn.execute('PRAGMA table_info(unified_conversations)').fetchall()]
    if 'consolidated' not in cols:
        conn.execute('ALTER TABLE unified_conversations ADD COLUMN consolidated INTEGER DEFAULT 0')

    conn.executescript('''
        CREATE TABLE IF NOT EXISTS kali_autodream_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            run_date TEXT NOT NULL,
            started_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            finished_at DATETIME,
            messages_reviewed INTEGER DEFAULT 0,
            messages_kept INTEGER DEFAULT 0,
            messages_summarized INTEGER DEFAULT 0,
            messages_discarded INTEGER DEFAULT 0,
            sessions_processed INTEGER DEFAULT 0,
            files_written TEXT,
            model_used TEXT,
            status TEXT DEFAULT 'running'
        );
    ''')
    conn.commit()


# ── Lock management ───────────────────────────────────────────────────────────

def acquire_lock() -> bool:
    if LOCK_FILE.exists():
        try:
            age = datetime.now() - datetime.fromtimestamp(LOCK_FILE.stat().st_mtime)
            if age.total_seconds() < 7200:  # 2h stale threshold
                return False
        except Exception:
            pass
        LOCK_FILE.unlink(missing_ok=True)
    LOCK_FILE.write_text(str(datetime.now().isoformat()))
    return True


def release_lock():
    LOCK_FILE.unlink(missing_ok=True)


# ── Data gathering ────────────────────────────────────────────────────────────

def get_pending_messages(conn, force: bool = False) -> list:
    """
    Return unconsolidated messages from the past 24h (or all if force).
    Excludes system/cron prompt messages (role=user with [cron:...] prefix).
    """
    cutoff = (datetime.now() - timedelta(hours=26)).strftime('%Y-%m-%d %H:%M:%S')

    if force:
        where = "WHERE (consolidated IS NULL OR consolidated = 0)"
    else:
        where = f"WHERE (consolidated IS NULL OR consolidated = 0) AND timestamp >= '{cutoff}'"

    rows = conn.execute(f'''
        SELECT id, session_key, channel, role, content, timestamp, metadata
        FROM unified_conversations
        {where}
        ORDER BY timestamp ASC
    ''').fetchall()

    return [dict(r) for r in rows]


def count_distinct_sessions(messages: list) -> int:
    return len(set(m['session_key'] for m in messages if m.get('session_key')))


def last_run_info(conn) -> dict | None:
    row = conn.execute('''
        SELECT * FROM kali_autodream_log
        WHERE status = 'complete'
        ORDER BY started_at DESC LIMIT 1
    ''').fetchone()
    return dict(row) if row else None


# ── Classification ────────────────────────────────────────────────────────────

def is_noise(msg: dict) -> bool:
    """
    Fast rule-based noise detection — skip LLM for obvious junk.
    Returns True if the message is definitely low-value.
    """
    content = (msg.get('content') or '').strip()
    role    = msg.get('role', '')

    # Cron prompt messages (user-side triggers) — always noise
    if role == 'user' and content.startswith('[cron:'):
        return True

    # Very short assistant responses that are just status confirmations
    noise_phrases = [
        'no new emails', 'no emails', 'inbox is empty',
        'no reminders', 'no overdue', 'nothing to report',
        'morning briefing delivered', 'no_reply',
        'hour is', 'outside quiet hours', 'continuing.',
        'no new messages', 'all clear', 'nothing urgent',
    ]
    lower = content.lower()
    if len(content) < 120 and any(p in lower for p in noise_phrases):
        return True

    return False


def classify_batch(messages: list) -> list:
    """
    Send a batch of messages to the LLM for importance scoring.
    Returns list of dicts with added: importance, emotion, actionability, bucket
    """
    # Pre-filter obvious noise without LLM
    results = []
    to_score = []

    for msg in messages:
        if is_noise(msg):
            msg['importance']    = 1
            msg['emotion']       = 1
            msg['actionability'] = 1
            msg['bucket']        = 'discard'
            msg['rule_based']    = True
            results.append(msg)
        else:
            to_score.append(msg)

    if not to_score:
        return results

    # Build compact message list for LLM
    lines = []
    for i, msg in enumerate(to_score):
        content_preview = (msg.get('content') or '')[:300].replace('\n', ' ')
        lines.append(f"[{i}] [{msg['role']}] [{msg['channel']}] {content_preview}")

    prompt = f"""You are reviewing conversation messages to classify their memory value.

For each message below, score it on three dimensions (1-10):
- importance: how significant is this information long-term?
- emotion: does this contain emotional significance or personal meaning?
- actionability: does this contain commands, decisions, or facts to remember?

Then assign a bucket:
- keep_verbatim: importance >= 8 OR emotion >= 8 (Master's commands, preferences, key facts, emotional moments)
- summarize: importance 4-7 (useful context, worth keeping in condensed form)
- discard: importance <= 3 AND emotion <= 3 AND actionability <= 3 (routine outputs, empty check-ins)

Messages:
{chr(10).join(lines)}

Respond with a JSON array, one object per message, in the same order:
[{{"idx": 0, "importance": 7, "emotion": 2, "actionability": 6, "bucket": "summarize"}}, ...]

Only output the JSON array, nothing else."""

    system = "You are Kali's memory consolidation system. Be precise and conservative — when in doubt, keep rather than discard."

    try:
        response = ollama_chat(prompt, system)
        # Extract JSON from response
        start = response.find('[')
        end   = response.rfind(']') + 1
        if start == -1 or end == 0:
            raise ValueError("No JSON array in response")
        scores = json.loads(response[start:end])

        for score in scores:
            idx = score.get('idx', 0)
            if 0 <= idx < len(to_score):
                msg = to_score[idx]
                msg['importance']    = int(score.get('importance', 5))
                msg['emotion']       = int(score.get('emotion', 3))
                msg['actionability'] = int(score.get('actionability', 3))
                msg['bucket']        = score.get('bucket', 'summarize')
                msg['rule_based']    = False
                results.append(msg)

        # Any unscored messages default to summarize
        scored_idxs = {s.get('idx') for s in scores}
        for i, msg in enumerate(to_score):
            if i not in scored_idxs:
                msg['importance']    = 5
                msg['emotion']       = 3
                msg['actionability'] = 3
                msg['bucket']        = 'summarize'
                msg['rule_based']    = False
                results.append(msg)

    except Exception as e:
        print(f"  ⚠️  LLM classification failed: {e} — defaulting all to summarize")
        for msg in to_score:
            msg['importance']    = 5
            msg['emotion']       = 3
            msg['actionability'] = 3
            msg['bucket']        = 'summarize'
            msg['rule_based']    = False
            results.append(msg)

    return results


# ── Consolidation ─────────────────────────────────────────────────────────────

def generate_daily_summary(kept: list, summarized: list, date_str: str) -> str:
    """Ask LLM to write a daily summary from kept + summarized messages."""
    if not kept and not summarized:
        return f"# Daily Summary — {date_str}\n\nNo significant activity recorded.\n"

    content_lines = []
    for msg in (kept + summarized)[:60]:  # cap to avoid token overflow
        preview = (msg.get('content') or '')[:200].replace('\n', ' ')
        content_lines.append(f"[{msg['role']}] {preview}")

    prompt = f"""You are Kali, writing your daily memory summary for {date_str}.

Here are today's significant messages:
{chr(10).join(content_lines)}

Write a concise daily summary (15-20 lines max) covering:
1. What happened today (key events, conversations, tasks)
2. Any decisions made or commands from Master
3. Any problems encountered and how they were resolved
4. Current state of ongoing projects

Format as markdown. Be specific — include actual details, not vague summaries.
Start with: # Daily Summary — {date_str}"""

    try:
        return ollama_chat(prompt)
    except Exception as e:
        return f"# Daily Summary — {date_str}\n\n⚠️ LLM generation failed: {e}\n\n## Raw kept messages\n" + \
               '\n'.join(f"- {m.get('content','')[:100]}" for m in kept[:10])


def generate_lessons(kept: list, summarized: list, date_str: str) -> str:
    """Extract lessons learned from today's messages."""
    all_msgs = kept + summarized
    if not all_msgs:
        return f"# Lessons Extracted — {date_str}\n\nNo lessons to extract.\n"

    content_lines = []
    for msg in all_msgs[:50]:
        preview = (msg.get('content') or '')[:200].replace('\n', ' ')
        content_lines.append(f"[{msg['role']}] {preview}")

    prompt = f"""You are Kali, extracting lessons from today's activity ({date_str}).

Today's messages:
{chr(10).join(content_lines)}

Extract concrete, actionable lessons. Look for:
- Commands or corrections from Master (what does Master prefer?)
- Things that worked well (repeat these)
- Things that failed or caused friction (avoid these)
- New information about Master's preferences, habits, or goals
- Technical fixes or workarounds discovered

Format as markdown list. Be specific. Skip obvious things.
Start with: # Lessons Extracted — {date_str}"""

    try:
        return ollama_chat(prompt)
    except Exception as e:
        return f"# Lessons Extracted — {date_str}\n\n⚠️ LLM generation failed: {e}\n"


def generate_key_facts(kept: list, date_str: str) -> str:
    """Extract new permanent facts from verbatim-kept messages."""
    if not kept:
        return f"# Key Facts — {date_str}\n\nNo new permanent facts identified.\n"

    content_lines = []
    for msg in kept[:30]:
        preview = (msg.get('content') or '')[:300].replace('\n', ' ')
        content_lines.append(f"[{msg['role']}] {preview}")

    prompt = f"""You are Kali, extracting permanent facts to remember from {date_str}.

High-importance messages:
{chr(10).join(content_lines)}

Extract only genuinely new, permanent facts worth remembering long-term:
- Master's preferences, rules, or explicit instructions
- Important decisions made
- New information about Master's life, work, or goals
- Security or system configuration changes
- Financial decisions or constraints

Format as markdown. Only include facts that would still matter in 6 months.
Start with: # Key Facts — {date_str}"""

    try:
        return ollama_chat(prompt)
    except Exception as e:
        return f"# Key Facts — {date_str}\n\n⚠️ LLM generation failed: {e}\n"


def write_memory_files(kept: list, summarized: list, date_str: str) -> list[str]:
    """Write the three daily memory files. Returns list of written paths."""
    MEMORY_DIR.mkdir(parents=True, exist_ok=True)
    written = []

    # Daily summary
    summary_path = MEMORY_DIR / f"daily_summary_{date_str}.md"
    if not summary_path.exists():
        print(f"  📝 Writing daily summary...")
        content = generate_daily_summary(kept, summarized, date_str)
        summary_path.write_text(content)
        written.append(str(summary_path))
        print(f"  ✅ {summary_path.name}")

    # Lessons
    lessons_path = MEMORY_DIR / f"lessons_extracted_{date_str}.md"
    if not lessons_path.exists():
        print(f"  📝 Extracting lessons...")
        content = generate_lessons(kept, summarized, date_str)
        lessons_path.write_text(content)
        written.append(str(lessons_path))
        print(f"  ✅ {lessons_path.name}")

    # Key facts (only if we have verbatim-kept messages)
    if kept:
        facts_path = MEMORY_DIR / f"key_facts_{date_str}.md"
        if not facts_path.exists():
            print(f"  📝 Extracting key facts...")
            content = generate_key_facts(kept, date_str)
            facts_path.write_text(content)
            written.append(str(facts_path))
            print(f"  ✅ {facts_path.name}")

    return written


# ── Main run ──────────────────────────────────────────────────────────────────

def run(force: bool = False, preview_only: bool = False):
    """Main consolidation run."""

    if not check_feature_flag() and not force:
        print("ℹ️  Autodream is disabled via feature flag. Enable in Settings → Feature Flags.")
        return

    if not acquire_lock() and not force:
        print("ℹ️  Autodream is already running (lock file exists). Use --force to override.")
        return

    try:
        conn = db_connect()
        ensure_schema(conn)

        # Cooldown check
        if not force:
            last = last_run_info(conn)
            if last:
                last_time = datetime.fromisoformat(last['started_at'])
                hours_ago = (datetime.now() - last_time).total_seconds() / 3600
                if hours_ago < COOLDOWN_HOURS:
                    print(f"ℹ️  Last run was {hours_ago:.1f}h ago (cooldown: {COOLDOWN_HOURS}h). Use --force to override.")
                    return

        # Gather messages
        messages = get_pending_messages(conn, force)
        sessions = count_distinct_sessions(messages)

        print(f"\n  📊 Found {len(messages)} unconsolidated messages across {sessions} sessions")

        if not force and sessions < MIN_SESSIONS:
            print(f"  ℹ️  Only {sessions} sessions (minimum: {MIN_SESSIONS}). Skipping. Use --force to override.")
            return

        if not messages:
            print("  ✅ Nothing to consolidate.")
            return

        if preview_only:
            print(f"\n  PREVIEW MODE — no changes will be made\n")
            noise_count = sum(1 for m in messages if is_noise(m))
            print(f"  Rule-based noise (would discard): {noise_count}")
            print(f"  Needs LLM classification: {len(messages) - noise_count}")
            print(f"  Date range: {messages[0]['timestamp'][:10]} → {messages[-1]['timestamp'][:10]}")
            return

        # Log run start
        model_name, _ = get_model()
        date_str = datetime.now().strftime('%Y-%m-%d')
        run_id = conn.execute('''
            INSERT INTO kali_autodream_log (run_date, model_used, status)
            VALUES (?, ?, 'running')
        ''', (date_str, model_name)).lastrowid
        conn.commit()

        # Classify in batches
        print(f"\n  🔍 Classifying messages (model: {model_name})...")
        classified = []
        for i in range(0, len(messages), BATCH_SIZE):
            batch = messages[i:i + BATCH_SIZE]
            print(f"  Batch {i//BATCH_SIZE + 1}/{(len(messages)-1)//BATCH_SIZE + 1} ({len(batch)} messages)...")
            classified.extend(classify_batch(batch))

        # Split into buckets
        kept       = [m for m in classified if m.get('bucket') == 'keep_verbatim']
        summarized = [m for m in classified if m.get('bucket') == 'summarize']
        discarded  = [m for m in classified if m.get('bucket') == 'discard']

        print(f"\n  📦 Classification results:")
        print(f"    Keep verbatim: {len(kept)}")
        print(f"    Summarize:     {len(summarized)}")
        print(f"    Discard:       {len(discarded)}")

        # Write memory files
        print(f"\n  📁 Writing memory files for {date_str}...")
        written_files = write_memory_files(kept, summarized, date_str)

        # Mark all classified messages as consolidated
        all_ids = [m['id'] for m in classified]
        if all_ids:
            placeholders = ','.join('?' * len(all_ids))
            conn.execute(
                f'UPDATE unified_conversations SET consolidated = 1 WHERE id IN ({placeholders})',
                all_ids
            )
            conn.commit()
            print(f"\n  ✅ Marked {len(all_ids)} messages as consolidated")

        # Update log
        conn.execute('''
            UPDATE kali_autodream_log SET
                finished_at = datetime('now'),
                messages_reviewed = ?,
                messages_kept = ?,
                messages_summarized = ?,
                messages_discarded = ?,
                sessions_processed = ?,
                files_written = ?,
                status = 'complete'
            WHERE id = ?
        ''', (
            len(classified), len(kept), len(summarized), len(discarded),
            sessions, json.dumps(written_files), run_id
        ))
        conn.commit()

        print(f"\n  🌙 Autodream complete.")
        print(f"     Messages processed: {len(classified)}")
        print(f"     Files written: {len(written_files)}")
        if written_files:
            for f in written_files:
                print(f"       • {Path(f).name}")
        print()

    finally:
        release_lock()
        try:
            conn.close()
        except Exception:
            pass


def cmd_status():
    conn = db_connect()
    ensure_schema(conn)

    last = last_run_info(conn)
    pending = get_pending_messages(conn)
    sessions = count_distinct_sessions(pending)
    flag = check_feature_flag()
    model_name, base = get_model()

    print(f"\n{'─'*55}")
    print(f"  AUTODREAM STATUS")
    print(f"{'─'*55}")
    print(f"  Feature flag:     {'✅ enabled' if flag else '❌ disabled'}")
    print(f"  Model:            {model_name} ({base})")
    print(f"  Lock file:        {'🔒 locked' if LOCK_FILE.exists() else '🔓 free'}")
    print(f"  Pending messages: {len(pending)} across {sessions} sessions")

    if last:
        print(f"\n  Last run:         {last['run_date']} at {last['started_at'][:16]}")
        print(f"  Messages:         {last['messages_reviewed']} reviewed, "
              f"{last['messages_kept']} kept, "
              f"{last['messages_summarized']} summarized, "
              f"{last['messages_discarded']} discarded")
        if last.get('files_written'):
            files = json.loads(last['files_written'])
            print(f"  Files written:    {len(files)}")
    else:
        print(f"\n  Last run:         Never")

    # List recent summary files
    summaries = sorted(MEMORY_DIR.glob('daily_summary_*.md'), reverse=True)[:5]
    if summaries:
        print(f"\n  Recent summaries:")
        for s in summaries:
            size = s.stat().st_size
            print(f"    • {s.name}  ({size:,} bytes)")

    print(f"{'─'*55}\n")
    conn.close()


def cmd_list_summaries():
    files = sorted(MEMORY_DIR.glob('*.md'), reverse=True)
    autodream_files = [f for f in files if any(
        f.name.startswith(p) for p in ('daily_summary_', 'lessons_extracted_', 'key_facts_')
    )]
    if not autodream_files:
        print("  No autodream files found yet.")
        return
    print(f"\n  Autodream memory files ({len(autodream_files)} total):\n")
    for f in autodream_files[:30]:
        size = f.stat().st_size
        print(f"  {f.name:<45} {size:>8,} bytes")
    print()


def main():
    parser = argparse.ArgumentParser(description='Kali Autodream — Nightly memory consolidation')
    parser.add_argument('--run',            action='store_true', help='Run consolidation now')
    parser.add_argument('--force',          action='store_true', help='Skip lock/cooldown/session checks')
    parser.add_argument('--preview',        action='store_true', help='Show what would happen without making changes')
    parser.add_argument('--status',         action='store_true', help='Show last run info and pending count')
    parser.add_argument('--list-summaries', action='store_true', help='List generated summary files')
    args = parser.parse_args()

    if args.run or args.preview:
        run(force=args.force, preview_only=args.preview)
    elif args.status:
        cmd_status()
    elif args.list_summaries:
        cmd_list_summaries()
    else:
        parser.print_help()


if __name__ == '__main__':
    main()
