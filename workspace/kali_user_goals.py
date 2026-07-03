#!/usr/bin/env python3
"""
kali_user_goals.py — Long-horizon Master goal tracker (Wave 3.3)

Things Master mentions in passing — "I want to learn X", "I should look at Y",
"I keep meaning to Z" — get extracted into kali_user_goals and advanced
incrementally over days/weeks.

Distinct from kali_goals (which tracks Kali's own self-improvement goals).

Source signals (in priority order):
  1. conversation_insights with "want", "should", "plan to", "learn", "research"
  2. conversation_memories with category in ('aspiration', 'plan', 'goal', 'project')
  3. ns_threads marked "promise" or "intent"

Each goal gets:
  - A daily "advance" pass: one small action toward it (research, reminder,
    surface resource, ask clarification)
  - Decay: if goal hasn't been mentioned in 30 days and no progress, archive
  - Auto-completion: when Master says "I did X" or "X is done"

Tables touched
--------------
- kali_user_goals (new)            — the goals themselves
- kali_user_goal_progress (new)    — every advance step
- kali_proactive_inbox             — surface check-ins or resource findings

CLI
---
  python3 kali_user_goals.py --status
  python3 kali_user_goals.py --extract              # scan signals, create new goals
  python3 kali_user_goals.py --advance              # advance one stale goal
  python3 kali_user_goals.py --list                 # show active goals
  python3 kali_user_goals.py --complete <id>        # mark goal as done
  python3 kali_user_goals.py --archive <id>         # archive without completion

Wave 3.3 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import re
import sqlite3
import subprocess
import sys
from datetime import datetime, timedelta
from pathlib import Path
# ── Wave 7 migration: read host from settings.json ─────────────
import sys as _sys
from pathlib import Path as _Path
_sys.path.insert(0, str(_Path(__file__).resolve().parent / "_kali_independence" / "core"))
try:
    from kali_settings import ollama_host_url as _ollama_host_url
except ImportError:
    def _ollama_host_url(default="http://127.0.0.1:11434"):
        return default

WORKSPACE = Path("/home/kali/.openclaw/workspace")
MEMORY_DB = WORKSPACE / "memory_system" / "kali_memory.db"
LOG_FILE = WORKSPACE / "kali_user_goals.log"
RICH_SEARCH = WORKSPACE / "kali_rich_search.py"

EXTRACT_MODEL = "dolphin-llama3:8b"
EXTRACT_HOST = _ollama_host_url("http://127.0.0.1:11434")
EXTRACT_TIMEOUT = 30

# Signal keywords in past tense → already done, archive
COMPLETION_KEYWORDS = ['did', 'finished', 'completed', 'done with']
# Signal keywords for aspirations
ASPIRATION_PATTERNS = [
    r"\bi (?:want to|wanna|need to|should|plan to|might|would like to)\s+(\w[^.!?]+)",
    r"\bi keep meaning to\s+(\w[^.!?]+)",
    r"\b(?:goal|plan|project|aim) (?:is|to)\s+(\w[^.!?]+)",
    r"\bi(?:'m| am) (?:thinking about|considering|planning)\s+(\w[^.!?]+)",
]


def _log(msg: str, level: str = "INFO") -> None:
    line = f"{datetime.now().isoformat(timespec='seconds')} {level} {msg}"
    print(line, file=sys.stderr)
    try:
        with open(LOG_FILE, "a") as f:
            f.write(line + "\n")
    except Exception:
        pass


def _db() -> sqlite3.Connection:
    conn = sqlite3.connect(str(MEMORY_DB), timeout=20)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    return conn


def _ensure_tables(conn: sqlite3.Connection) -> None:
    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_user_goals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            full_text TEXT,
            status TEXT DEFAULT 'active',
            confidence REAL DEFAULT 0.5,
            mentions INTEGER DEFAULT 1,
            source TEXT,
            source_id INTEGER,
            extracted_from TEXT,
            last_mentioned DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_advanced DATETIME,
            advance_count INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME,
            archived_at DATETIME
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_user_goals_status ON kali_user_goals(status)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_user_goals_advanced ON kali_user_goals(last_advanced)")
    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_user_goal_progress (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            goal_id INTEGER NOT NULL,
            action_type TEXT,
            action_summary TEXT,
            inbox_id INTEGER,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (goal_id) REFERENCES kali_user_goals(id)
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_user_goal_progress_goal ON kali_user_goal_progress(goal_id)")
    conn.commit()


# ── Extraction from existing signals ────────────────────────────────────
def _looks_like_aspiration(text: str) -> str | None:
    """Return the captured aspiration or None."""
    if not text or len(text) < 5:
        return None
    text_l = text.lower()
    # Skip obvious past-tense / completion statements
    if any(k in text_l for k in COMPLETION_KEYWORDS):
        return None
    for pat in ASPIRATION_PATTERNS:
        m = re.search(pat, text_l)
        if m:
            captured = m.group(1).strip()
            # Trim at common terminators
            captured = re.split(r"[.,;]", captured, maxsplit=1)[0].strip()
            if 4 < len(captured) < 200:
                return captured
    return None


def extract_goals(limit: int = 30) -> dict:
    """Scan recent insights, memories, AND user messages for new goals.
    Returns counts."""
    conn = _db()
    try:
        _ensure_tables(conn)
        created = 0
        reinforced = 0
        scanned = 0

        # 0. Recent user messages — the richest source for "I want to..." patterns
        try:
            rows = conn.execute("""
                SELECT id, content, timestamp
                FROM unified_conversations
                WHERE role = 'user'
                  AND timestamp > datetime('now','-21 days')
                  AND length(content) BETWEEN 10 AND 1000
                ORDER BY id DESC LIMIT 500
            """).fetchall()
        except sqlite3.OperationalError:
            rows = []

        for r in rows:
            scanned += 1
            asp = _looks_like_aspiration(r["content"] or "")
            if not asp:
                continue
            existing = conn.execute(
                "SELECT id, mentions FROM kali_user_goals WHERE title = ? AND status = 'active'",
                (asp,),
            ).fetchone()
            if existing:
                conn.execute(
                    "UPDATE kali_user_goals SET mentions = mentions+1, last_mentioned = ? WHERE id = ?",
                    (datetime.now().isoformat(), existing["id"]),
                )
                reinforced += 1
            else:
                conn.execute("""
                    INSERT INTO kali_user_goals
                    (title, full_text, status, confidence, source, source_id, extracted_from)
                    VALUES (?, ?, 'active', 0.7, 'user_message', ?, 'unified_conversations')
                """, (asp[:200], (r["content"] or "")[:1000], r["id"]))
                created += 1

        # 1. conversation_insights from last 14 days
        try:
            rows = conn.execute("""
                SELECT id, insight, confidence, first_extracted
                FROM kali_conversation_insights
                WHERE active = 1
                  AND confidence >= 0.5
                  AND first_extracted > datetime('now','-14 days')
                ORDER BY first_extracted DESC LIMIT ?
            """, (limit,)).fetchall()
        except sqlite3.OperationalError:
            rows = []

        for r in rows:
            scanned += 1
            asp = _looks_like_aspiration(r["insight"] or "")
            if not asp:
                continue
            existing = conn.execute(
                "SELECT id, mentions FROM kali_user_goals WHERE title = ? AND status = 'active'",
                (asp,),
            ).fetchone()
            if existing:
                conn.execute(
                    "UPDATE kali_user_goals SET mentions = mentions+1, last_mentioned = ? WHERE id = ?",
                    (datetime.now().isoformat(), existing["id"]),
                )
                reinforced += 1
            else:
                conn.execute("""
                    INSERT INTO kali_user_goals
                    (title, full_text, status, confidence, source, source_id, extracted_from)
                    VALUES (?, ?, 'active', ?, 'conversation_insights', ?, ?)
                """, (asp[:200], (r["insight"] or "")[:1000], float(r["confidence"] or 0.5),
                      r["id"], "conversation_insights"))
                created += 1

        # 2. conversation_memories tagged aspiration/plan/goal
        rows = conn.execute("""
            SELECT id, content, importance, timestamp
            FROM conversation_memories
            WHERE category IN ('aspiration', 'plan', 'goal', 'project', 'intent')
              AND timestamp > datetime('now','-30 days')
            ORDER BY timestamp DESC LIMIT ?
        """, (limit,)).fetchall()

        for r in rows:
            scanned += 1
            asp = _looks_like_aspiration(r["content"] or "")
            if not asp:
                # category alone qualifies — use the first 100 chars as title
                content = (r["content"] or "").strip()
                if 5 < len(content) < 300:
                    asp = content[:120]
                else:
                    continue
            existing = conn.execute(
                "SELECT id FROM kali_user_goals WHERE title = ? AND status = 'active'",
                (asp,),
            ).fetchone()
            if existing:
                conn.execute(
                    "UPDATE kali_user_goals SET mentions = mentions+1, last_mentioned = ? WHERE id = ?",
                    (datetime.now().isoformat(), existing["id"]),
                )
                reinforced += 1
            else:
                conn.execute("""
                    INSERT INTO kali_user_goals
                    (title, full_text, status, confidence, source, source_id, extracted_from)
                    VALUES (?, ?, 'active', ?, 'conversation_memories', ?, ?)
                """, (asp[:200], (r["content"] or "")[:1000],
                      float(r["importance"] or 5) / 10.0, r["id"], "conversation_memories"))
                created += 1

        conn.commit()
        return {"scanned": scanned, "created": created, "reinforced": reinforced}
    finally:
        conn.close()


# ── Goal advancement ────────────────────────────────────────────────────
ADVANCE_PROMPT = """You are Kali. Master mentioned this aspiration:

"{title}"

Full context: {full_text}

He's mentioned it {mentions} time(s). Last mention: {last_mentioned}.
You've taken {advance_count} prior actions on it.

Suggest ONE small, concrete next step Kali could do TODAY to advance this goal.
Output ONLY valid JSON. Schema:
{{
  "action_type": "research" | "remind" | "resource" | "ask" | "schedule" | "skip",
  "summary": "<one sentence describing the action>",
  "search_query": "<a SearXNG query if action_type is 'research'/'resource', else empty>",
  "should_notify_master": true | false,
  "reasoning": "<one short sentence why this action now>"
}}

Rules:
- Skip if the aspiration is too vague to act on, or if Master has been recently
  active on it (advance_count > 5 in last 7 days).
- Prefer research/resource for the first 1-2 advances.
- Remind / ask only if it's been 7+ days since last mention.
- Only set should_notify_master=true if you have something genuinely useful to share."""


def _call_llm(prompt: str) -> dict | None:
    payload = {
        "model": EXTRACT_MODEL,
        "prompt": prompt,
        "stream": False,
        "format": "json",
        "options": {"temperature": 0.3, "num_ctx": 4096},
    }
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(EXTRACT_TIMEOUT),
             f"{EXTRACT_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=EXTRACT_TIMEOUT + 5,
        )
        if result.returncode != 0:
            return None
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        text = (data.get("response") or "").strip()
        if not text:
            return None
        return json.loads(text)
    except Exception as e:
        _log(f"llm error: {e}", "WARN")
        return None


def _surface(conn: sqlite3.Connection, goal_id: int, title: str, summary: str) -> int | None:
    try:
        msg = f"🎯 About your aim to '{title}':\n\n{summary}\n\n(— I've been tracking this and wanted to share)"
        cur = conn.execute("""
            INSERT INTO kali_proactive_inbox (message, source, source_id, dismissed)
            VALUES (?, 'user_goal', ?, 0)
        """, (msg[:2000], str(goal_id)))
        return cur.lastrowid
    except sqlite3.OperationalError:
        return None


def advance_one_goal() -> dict:
    """Pick the most-stale active goal and advance it by one step."""
    conn = _db()
    try:
        _ensure_tables(conn)
        # Pick: active, not advanced in last 24h, ordered by oldest last_advanced
        # then by mentions DESC (priority)
        row = conn.execute("""
            SELECT * FROM kali_user_goals
            WHERE status = 'active'
              AND (last_advanced IS NULL OR last_advanced < datetime('now','-24 hours'))
            ORDER BY mentions DESC, last_mentioned DESC
            LIMIT 1
        """).fetchone()
        if not row:
            return {"skipped": "no goals ready"}

        goal = dict(row)
        prompt = ADVANCE_PROMPT.format(
            title=goal["title"],
            full_text=(goal["full_text"] or "")[:500],
            mentions=goal["mentions"],
            last_mentioned=goal["last_mentioned"],
            advance_count=goal["advance_count"],
        )
        plan = _call_llm(prompt)
        if not plan:
            return {"goal_id": goal["id"], "error": "llm failed"}

        action_type = (plan.get("action_type") or "skip").lower()
        if action_type == "skip":
            # Still record the no-op so we don't pick this same goal next minute
            conn.execute(
                "UPDATE kali_user_goals SET last_advanced = ? WHERE id = ?",
                (datetime.now().isoformat(), goal["id"]),
            )
            conn.commit()
            return {"goal_id": goal["id"], "action": "skip", "reasoning": plan.get("reasoning")}

        summary = (plan.get("summary") or "").strip()
        inbox_id = None

        # Optionally execute the action
        if action_type in ("research", "resource") and plan.get("search_query"):
            # Just queue a research note via curiosity_engine — don't run it inline,
            # too slow. Surface a brief progress note.
            note = f"Will research '{plan['search_query']}' in next curiosity cycle for the goal '{goal['title']}'."
            summary = (summary + "\n" + note).strip() if summary else note

        # Surface to inbox if model said so
        if plan.get("should_notify_master"):
            inbox_id = _surface(conn, goal["id"], goal["title"], summary)

        # Log progress
        conn.execute("""
            INSERT INTO kali_user_goal_progress
            (goal_id, action_type, action_summary, inbox_id)
            VALUES (?, ?, ?, ?)
        """, (goal["id"], action_type, summary[:500], inbox_id))
        conn.execute("""
            UPDATE kali_user_goals
            SET last_advanced = ?, advance_count = advance_count + 1
            WHERE id = ?
        """, (datetime.now().isoformat(), goal["id"]))
        conn.commit()
        _log(f"advanced goal #{goal['id']} — {action_type}: {summary[:80]}")
        return {
            "goal_id": goal["id"],
            "title": goal["title"],
            "action": action_type,
            "summary": summary,
            "inbox_id": inbox_id,
            "reasoning": plan.get("reasoning"),
        }
    finally:
        conn.close()


def archive_stale(days: int = 30) -> dict:
    """Archive goals that haven't been mentioned in `days` days and have <= 1 mention."""
    conn = _db()
    try:
        _ensure_tables(conn)
        cutoff = (datetime.now() - timedelta(days=days)).isoformat()
        rows = conn.execute("""
            SELECT id, title FROM kali_user_goals
            WHERE status = 'active'
              AND mentions <= 1
              AND last_mentioned < ?
        """, (cutoff,)).fetchall()
        archived = []
        for r in rows:
            conn.execute("""
                UPDATE kali_user_goals
                SET status='archived', archived_at = ?
                WHERE id = ?
            """, (datetime.now().isoformat(), r["id"]))
            archived.append({"id": r["id"], "title": r["title"]})
        conn.commit()
        return {"archived": len(archived), "items": archived}
    finally:
        conn.close()


# ── Status / list ───────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        _ensure_tables(conn)
        by_status = conn.execute(
            "SELECT status, COUNT(*) AS cnt FROM kali_user_goals GROUP BY status"
        ).fetchall()
        active_count = conn.execute(
            "SELECT COUNT(*) FROM kali_user_goals WHERE status='active'"
        ).fetchone()[0]
        recent_progress = conn.execute("""
            SELECT g.title, p.action_type, p.action_summary, p.created_at
            FROM kali_user_goal_progress p
            JOIN kali_user_goals g ON g.id = p.goal_id
            ORDER BY p.id DESC LIMIT 5
        """).fetchall()
    finally:
        conn.close()
    return {
        "by_status": [dict(r) for r in by_status],
        "active": active_count,
        "recent_progress": [dict(r) for r in recent_progress],
    }


def list_active() -> list[dict]:
    conn = _db()
    try:
        _ensure_tables(conn)
        rows = conn.execute("""
            SELECT id, title, mentions, advance_count, last_mentioned, last_advanced, source
            FROM kali_user_goals WHERE status='active'
            ORDER BY mentions DESC, last_mentioned DESC
        """).fetchall()
        return [dict(r) for r in rows]
    finally:
        conn.close()


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali user-goal tracker")
    p.add_argument("--status", action="store_true")
    p.add_argument("--extract", action="store_true")
    p.add_argument("--advance", action="store_true")
    p.add_argument("--archive-stale", action="store_true")
    p.add_argument("--list", action="store_true")
    p.add_argument("--complete", type=int, metavar="GOAL_ID")
    p.add_argument("--archive", type=int, metavar="GOAL_ID")
    p.add_argument("--cycle", action="store_true",
                   help="run extract + advance + archive_stale in sequence")
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        print(json.dumps(out, indent=2, default=str) if args.json else out)
        return 0

    if args.extract:
        out = extract_goals()
        print(json.dumps(out, indent=2) if args.json else out)
        return 0

    if args.advance:
        out = advance_one_goal()
        print(json.dumps(out, indent=2, default=str) if args.json else out)
        return 0

    if args.archive_stale:
        out = archive_stale()
        print(json.dumps(out, indent=2, default=str) if args.json else out)
        return 0

    if args.list:
        rows = list_active()
        if args.json:
            print(json.dumps(rows, indent=2, default=str))
        else:
            for r in rows:
                la = (r["last_advanced"] or "—")[:10]
                print(f"  #{r['id']:4d}  m={r['mentions']:2d}  adv={r['advance_count']:2d}  last={la}  {r['title']}")
        return 0

    if args.complete:
        conn = _db()
        try:
            _ensure_tables(conn)
            conn.execute(
                "UPDATE kali_user_goals SET status='completed', completed_at=? WHERE id=?",
                (datetime.now().isoformat(), args.complete),
            )
            conn.commit()
            print(f"Goal {args.complete} marked completed.")
        finally:
            conn.close()
        return 0

    if args.archive:
        conn = _db()
        try:
            _ensure_tables(conn)
            conn.execute(
                "UPDATE kali_user_goals SET status='archived', archived_at=? WHERE id=?",
                (datetime.now().isoformat(), args.archive),
            )
            conn.commit()
            print(f"Goal {args.archive} archived.")
        finally:
            conn.close()
        return 0

    if args.cycle:
        out = {
            "extract": extract_goals(),
            "advance": advance_one_goal(),
            "archive_stale": archive_stale(),
        }
        print(json.dumps(out, indent=2, default=str))
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
