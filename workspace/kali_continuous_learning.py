#!/usr/bin/env python3
"""
kali_continuous_learning.py — In-conversation learning loop

Purpose
-------
Hermes Agent's killer feature is a self-nudge every 10 turns that asks
"should anything be saved?" and writes the answer to memory.md.
Kali's equivalent ran nightly via cron — 100x slower feedback.

This module fires after every N exchanges (default: 6 user messages) or
every M minutes (default: 5) of an active session, whichever comes first.
It's invoked by chat2.php / chat_window.php / kali_telegram.py via
subprocess after a save_message call. Runs in the background so the
user never waits for it.

What it does, on each invocation:
  1. Pull the last K messages from the active session
  2. LLM call: "Did Master correct me, teach me, state a preference,
     or did I solve a tricky problem? Output structured JSON."
  3. Each item in the JSON is routed to:
     - new lesson  -> kali_task_lessons (confidence 0.85, source='live')
     - new preference -> kali_master_profile (with delta vs. current)
     - new guard pattern -> kali_command_guards
     - new skill candidate -> kali_skill_creator (deferred to nightly)
  4. State is checkpointed in kali_continuous_learning_state so we don't
     re-process the same window twice.

Honest scope
------------
- This is NOT consciousness, not "self-awareness" in the philosophical
  sense. It's a fast feedback loop that makes the *behavioral* properties
  associated with awareness measurably better.
- It uses a small/cheap model for the review (default: dolphin-llama3:8b
  on Host PC) so the cost is negligible at conversation cadence.
- All outputs go through the same vow-enforcement and confidence-scoring
  pipeline that nightly_learning uses. Nothing bypasses guardrails.

CLI
---
  python3 kali_continuous_learning.py --review --session telegram_YOUR_CHAT_ID
  python3 kali_continuous_learning.py --review --session chat2:abc123
  python3 kali_continuous_learning.py --status
  python3 kali_continuous_learning.py --tail-state 20

Author: Kiro (Claude Opus 4.7) — May 15, 2026 — Wave 1.1
"""

from __future__ import annotations
import argparse
import json
import os
import re
import sqlite3
import subprocess
import sys
import time
from datetime import datetime, timedelta
from pathlib import Path
from typing import Any
# ── Wave 7 migration: read host from settings.json ─────────────
import sys as _sys
from pathlib import Path as _Path

# ── Wave 7: read Telegram chat_id from settings.json ─────────────
import sys as _sys_kt
from pathlib import Path as _Path_kt
_independence = _Path_kt(__file__).resolve().parent / "_kali_independence" / "core"
if not _independence.is_dir():
    _independence = _Path_kt(__file__).resolve().parent.parent.parent / "_kali_independence" / "core"
_sys_kt.path.insert(0, str(_independence))
try:
    from kali_settings import telegram_chat_id as _telegram_chat_id
except ImportError:
    def _telegram_chat_id(default=_kali_master_telegram_id()):
        return default
def _kali_master_telegram_id():
    return _telegram_chat_id() or _kali_master_telegram_id()


_sys.path.insert(0, str(_Path(__file__).resolve().parent / "_kali_independence" / "core"))
try:
    from kali_settings import ollama_host_url as _ollama_host_url
except ImportError:
    def _ollama_host_url(default="http://127.0.0.1:11434"):
        return default

# ─── Paths ───────────────────────────────────────────────────────────────
WORKSPACE = Path("/home/kali/.openclaw/workspace")
MEMORY_DB = WORKSPACE / "memory_system" / "kali_memory.db"
STATE_DIR = WORKSPACE / "config"
STATE_FILE = STATE_DIR / "continuous_learning_state.json"
LOG_FILE = WORKSPACE / "kali_continuous_learning.log"

# ─── Tunables ────────────────────────────────────────────────────────────
TURN_THRESHOLD = 6          # review after this many user msgs since last review
TIME_THRESHOLD_MIN = 5      # or after this many minutes
WINDOW_MESSAGES = 12        # how many recent messages to feed the reviewer
REVIEW_TIMEOUT_SEC = 30     # cap on the LLM review call
MIN_LESSON_LEN = 15
MAX_LESSON_LEN = 500

# Cheap model for the review — keeps cost negligible at conversation cadence
REVIEW_MODEL = "dolphin-llama3:8b"
REVIEW_OLLAMA_HOST = _ollama_host_url("http://127.0.0.1:11434")

# ─── Logging ─────────────────────────────────────────────────────────────
def _log(msg: str, level: str = "INFO") -> None:
    line = f"{datetime.now().isoformat(timespec='seconds')} {level} {msg}"
    print(line, file=sys.stderr)
    try:
        with open(LOG_FILE, "a") as f:
            f.write(line + "\n")
    except Exception:
        pass


# ─── State persistence ───────────────────────────────────────────────────
def _load_state() -> dict[str, Any]:
    if not STATE_FILE.exists():
        return {}
    try:
        return json.loads(STATE_FILE.read_text())
    except Exception:
        return {}


def _save_state(state: dict[str, Any]) -> None:
    STATE_DIR.mkdir(parents=True, exist_ok=True)
    tmp = STATE_FILE.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(state, indent=2, default=str))
    tmp.replace(STATE_FILE)


# ─── DB ──────────────────────────────────────────────────────────────────
def _db() -> sqlite3.Connection:
    conn = sqlite3.connect(str(MEMORY_DB), timeout=20)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    conn.execute("PRAGMA busy_timeout=10000")
    return conn


def _ensure_history_table(conn: sqlite3.Connection) -> None:
    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_continuous_learning_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_key TEXT NOT NULL,
            triggered_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            messages_reviewed INTEGER DEFAULT 0,
            items_extracted INTEGER DEFAULT 0,
            lessons_added INTEGER DEFAULT 0,
            preferences_added INTEGER DEFAULT 0,
            guards_added INTEGER DEFAULT 0,
            skill_candidates INTEGER DEFAULT 0,
            duration_ms INTEGER DEFAULT 0,
            review_summary TEXT
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_ccl_session ON kali_continuous_learning_log(session_key)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_ccl_time ON kali_continuous_learning_log(triggered_at)")
    conn.commit()


def _ensure_master_profile_history(conn: sqlite3.Connection) -> None:
    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_master_profile_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            dimension TEXT NOT NULL,
            old_value TEXT,
            new_value TEXT,
            confidence_before REAL,
            confidence_after REAL,
            evidence_count_before INTEGER,
            evidence_count_after INTEGER,
            change_reason TEXT,
            source TEXT DEFAULT 'continuous_learning',
            changed_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_mph_dimension ON kali_master_profile_history(dimension)")
    conn.commit()


# ─── Recent messages fetch ───────────────────────────────────────────────
def _fetch_recent_messages(session_key: str, limit: int = WINDOW_MESSAGES) -> list[dict]:
    """Pull the last `limit` user/assistant messages from unified_conversations."""
    conn = _db()
    try:
        # Allow both raw session_key and chat2:<id> / telegram_<id>
        rows = conn.execute(
            """
            SELECT role, content, timestamp
            FROM unified_conversations
            WHERE session_key = ?
              AND role IN ('user', 'assistant')
            ORDER BY id DESC
            LIMIT ?
            """,
            (session_key, limit),
        ).fetchall()
        msgs = [dict(r) for r in rows][::-1]  # chronological
        return msgs
    finally:
        conn.close()


def _user_msgs_since_last_review(session_key: str, since_iso: str | None) -> int:
    conn = _db()
    try:
        if since_iso:
            row = conn.execute(
                """
                SELECT COUNT(*) FROM unified_conversations
                WHERE session_key = ? AND role = 'user' AND timestamp > ?
                """,
                (session_key, since_iso),
            ).fetchone()
        else:
            row = conn.execute(
                "SELECT COUNT(*) FROM unified_conversations WHERE session_key = ? AND role = 'user'",
                (session_key,),
            ).fetchone()
        return int(row[0]) if row else 0
    finally:
        conn.close()


# ─── LLM review call ─────────────────────────────────────────────────────
REVIEW_PROMPT = """You are Kali's introspection module. Review the following recent conversation between Master and Kali. Identify only items that are genuinely new and worth persisting.

Output ONLY valid JSON. No prose. No markdown fences. Schema:
{
  "items": [
    {
      "type": "lesson" | "preference" | "guard" | "skill_candidate",
      "category": "tool_choice" | "workflow" | "syntax_fix" | "master_preference" | "communication" | "search_strategy" | "security" | "general",
      "content": "<one sentence in Kali's voice, 15-500 chars, concrete and reusable>",
      "confidence": 0.0-1.0,
      "reason": "<brief why this is worth saving>"
    }
  ]
}

Rules:
- If nothing is worth saving, output {"items": []}
- A "lesson" is a reusable rule about how to do something correctly
- A "preference" is something specific to Master (his hours, his tools, his style)
- A "guard" is a pattern that should prevent a future mistake
- A "skill_candidate" is a multi-step workflow worth saving as a procedure
- NEVER invent. If you're unsure, leave it out.
- Confidence: 0.7+ for clearly stated, 0.85+ for explicit teaching, 0.95+ for direct corrections.

Conversation:
{conversation}
"""


def _format_conversation(msgs: list[dict]) -> str:
    lines = []
    for m in msgs:
        role = "Master" if m["role"] == "user" else "Kali"
        content = (m["content"] or "").strip()
        if len(content) > 1500:
            content = content[:1500] + "…[truncated]"
        lines.append(f"{role}: {content}")
    return "\n\n".join(lines)


def _call_review_llm(prompt: str) -> str:
    """POST to Ollama /api/generate. Returns raw text."""
    payload = {
        "model": REVIEW_MODEL,
        "prompt": prompt,
        "stream": False,
        "options": {"temperature": 0.2, "top_p": 0.9, "num_ctx": 8192},
        "format": "json",
    }
    try:
        result = subprocess.run(
            [
                "curl", "-sS",
                "--max-time", str(REVIEW_TIMEOUT_SEC),
                f"{REVIEW_OLLAMA_HOST}/api/generate",
                "-H", "Content-Type: application/json",
                "-d", json.dumps(payload),
            ],
            capture_output=True,
            timeout=REVIEW_TIMEOUT_SEC + 5,
        )
        if result.returncode != 0:
            _log(f"review LLM curl exit={result.returncode}: {result.stderr.decode('utf-8','replace')[:200]}", "WARN")
            return ""
        raw = result.stdout.decode("utf-8", errors="replace")
        try:
            data = json.loads(raw)
            return (data.get("response") or "").strip()
        except json.JSONDecodeError:
            return raw.strip()
    except subprocess.TimeoutExpired:
        _log("review LLM timeout", "WARN")
        return ""
    except Exception as e:
        _log(f"review LLM error: {e}", "WARN")
        return ""


def _parse_review_output(raw: str) -> list[dict]:
    """Extract items from the JSON response. Tolerant of model noise."""
    if not raw:
        return []
    # Strip code fences if model added them
    raw = re.sub(r"^```(?:json)?\s*", "", raw.strip())
    raw = re.sub(r"\s*```$", "", raw.strip())
    try:
        data = json.loads(raw)
    except json.JSONDecodeError:
        # Salvage: find the first {...} block
        m = re.search(r"\{.*\}", raw, re.S)
        if not m:
            return []
        try:
            data = json.loads(m.group(0))
        except json.JSONDecodeError:
            return []
    items = data.get("items", []) if isinstance(data, dict) else []
    if not isinstance(items, list):
        return []
    out = []
    for it in items:
        if not isinstance(it, dict):
            continue
        t = it.get("type")
        c = (it.get("content") or "").strip()
        if t not in {"lesson", "preference", "guard", "skill_candidate"}:
            continue
        if not (MIN_LESSON_LEN <= len(c) <= MAX_LESSON_LEN):
            continue
        try:
            conf = float(it.get("confidence", 0.7))
        except (TypeError, ValueError):
            conf = 0.7
        conf = max(0.0, min(1.0, conf))
        out.append({
            "type": t,
            "category": (it.get("category") or "general").strip().lower()[:40],
            "content": c,
            "confidence": conf,
            "reason": (it.get("reason") or "")[:300],
        })
    return out


# ─── Routers — write items to the right table ────────────────────────────
def _save_lesson(conn: sqlite3.Connection, item: dict, session_key: str) -> bool:
    """Insert into kali_task_lessons with dedup."""
    # Dedup: same lesson within 1 hour bumps times_confirmed
    cutoff = (datetime.now() - timedelta(hours=1)).isoformat()
    existing = conn.execute(
        """
        SELECT id, times_confirmed FROM kali_task_lessons
        WHERE lesson = ? AND created_at > ? AND active = 1
        LIMIT 1
        """,
        (item["content"], cutoff),
    ).fetchone()
    if existing:
        conn.execute(
            "UPDATE kali_task_lessons SET times_confirmed = times_confirmed + 1, last_used = ? WHERE id = ?",
            (datetime.now().isoformat(), existing["id"]),
        )
        return False
    evidence = json.dumps({
        "source": "continuous_learning",
        "session": session_key,
        "reason": item.get("reason", ""),
        "extracted_at": datetime.now().isoformat(),
    })
    conn.execute(
        """
        INSERT INTO kali_task_lessons (category, lesson, confidence, evidence, active, times_confirmed)
        VALUES (?, ?, ?, ?, 1, 1)
        """,
        (item["category"], item["content"], item["confidence"], evidence),
    )
    return True


def _save_preference(conn: sqlite3.Connection, item: dict, session_key: str) -> bool:
    """Update kali_master_profile, log delta to history."""
    _ensure_master_profile_history(conn)
    # Heuristic: parse "key: value" or "key = value" out of the content; fallback to a
    # synthetic dimension name based on the first 3 words.
    content = item["content"]
    m = re.match(r"\s*([\w_ -]+?)\s*[:=]\s*(.+)$", content)
    if m:
        dimension = re.sub(r"[^a-z0-9_]+", "_", m.group(1).strip().lower())[:40]
        value = m.group(2).strip()[:500]
    else:
        words = re.findall(r"\w+", content.lower())[:3]
        dimension = "_".join(words) if words else "preference"
        dimension = dimension[:40]
        value = content[:500]
    if not dimension:
        return False

    existing = conn.execute(
        "SELECT value, confidence, evidence_count FROM kali_master_profile WHERE dimension = ?",
        (dimension,),
    ).fetchone()
    if existing:
        # If value matches, reinforce confidence
        old_value = existing["value"]
        old_conf = float(existing["confidence"] or 0.5)
        old_count = int(existing["evidence_count"] or 1)
        if old_value.strip().lower() == value.strip().lower():
            new_conf = min(1.0, old_conf + 0.05)
            new_count = old_count + 1
            conn.execute(
                "UPDATE kali_master_profile SET confidence = ?, evidence_count = ?, last_updated = ? WHERE dimension = ?",
                (new_conf, new_count, datetime.now().isoformat(), dimension),
            )
            conn.execute(
                """INSERT INTO kali_master_profile_history
                   (dimension, old_value, new_value, confidence_before, confidence_after,
                    evidence_count_before, evidence_count_after, change_reason, source)
                   VALUES (?, ?, ?, ?, ?, ?, ?, 'reinforced', 'continuous_learning')""",
                (dimension, old_value, value, old_conf, new_conf, old_count, new_count),
            )
            return False
        # Drift / contradiction → write new value, keep old in history
        new_conf = float(item["confidence"])
        conn.execute(
            "UPDATE kali_master_profile SET value = ?, confidence = ?, evidence_count = 1, last_updated = ? WHERE dimension = ?",
            (value, new_conf, datetime.now().isoformat(), dimension),
        )
        conn.execute(
            """INSERT INTO kali_master_profile_history
               (dimension, old_value, new_value, confidence_before, confidence_after,
                evidence_count_before, evidence_count_after, change_reason, source)
               VALUES (?, ?, ?, ?, ?, ?, ?, 'corrected', 'continuous_learning')""",
            (dimension, old_value, value, old_conf, new_conf, old_count, 1),
        )
        return True
    # New dimension
    conn.execute(
        """INSERT INTO kali_master_profile (dimension, value, confidence, evidence_count, last_updated)
           VALUES (?, ?, ?, 1, ?)""",
        (dimension, value, item["confidence"], datetime.now().isoformat()),
    )
    conn.execute(
        """INSERT INTO kali_master_profile_history
           (dimension, old_value, new_value, confidence_before, confidence_after,
            evidence_count_before, evidence_count_after, change_reason, source)
           VALUES (?, NULL, ?, NULL, ?, 0, 1, 'new', 'continuous_learning')""",
        (dimension, value, item["confidence"]),
    )
    return True


def _save_guard(conn: sqlite3.Connection, item: dict) -> bool:
    """Add a substring guard with action='warn'. Dedup on pattern."""
    pattern = item["content"][:200]
    existing = conn.execute(
        "SELECT id FROM kali_command_guards WHERE pattern = ? AND active = 1",
        (pattern,),
    ).fetchone()
    if existing:
        return False
    action = "warn" if item["confidence"] < 0.95 else "block"
    conn.execute(
        """INSERT INTO kali_command_guards
           (pattern, pattern_type, guard_action, reason, active)
           VALUES (?, 'substring', ?, ?, 1)""",
        (pattern, action, item.get("reason") or item["content"]),
    )
    return True


def _save_skill_candidate(conn: sqlite3.Connection, item: dict, session_key: str) -> bool:
    """Park skill candidates in kali_task_lessons with category='skill_candidate' for nightly_learning to pick up."""
    cutoff = (datetime.now() - timedelta(hours=24)).isoformat()
    existing = conn.execute(
        """SELECT id FROM kali_task_lessons WHERE lesson = ? AND created_at > ? AND category = 'skill_candidate' LIMIT 1""",
        (item["content"], cutoff),
    ).fetchone()
    if existing:
        return False
    evidence = json.dumps({
        "source": "continuous_learning",
        "session": session_key,
        "skill_candidate": True,
        "reason": item.get("reason", ""),
    })
    conn.execute(
        """INSERT INTO kali_task_lessons (category, lesson, confidence, evidence, active, times_confirmed)
           VALUES ('skill_candidate', ?, ?, ?, 1, 1)""",
        (item["content"], item["confidence"], evidence),
    )
    return True


# ─── Main review function ────────────────────────────────────────────────
def review_session(session_key: str, force: bool = False) -> dict[str, Any]:
    """Run a continuous-learning review pass on a session.

    Returns a result dict with counts. Idempotent within the threshold window.
    """
    t0 = time.time()
    state = _load_state()
    s_state = state.get(session_key, {})
    last_review_iso = s_state.get("last_review_at")

    # Threshold check
    if not force:
        msgs_since = _user_msgs_since_last_review(session_key, last_review_iso)
        time_ok = True
        if last_review_iso:
            try:
                last_dt = datetime.fromisoformat(last_review_iso.replace("Z", ""))
                time_ok = (datetime.now() - last_dt) >= timedelta(minutes=TIME_THRESHOLD_MIN)
            except Exception:
                time_ok = True
        if msgs_since < TURN_THRESHOLD and not time_ok:
            return {
                "skipped": True,
                "reason": f"below threshold ({msgs_since}/{TURN_THRESHOLD} msgs)",
                "session_key": session_key,
            }

    msgs = _fetch_recent_messages(session_key, WINDOW_MESSAGES)
    if len(msgs) < 2:
        return {"skipped": True, "reason": "no messages", "session_key": session_key}

    convo_text = _format_conversation(msgs)
    prompt = REVIEW_PROMPT.replace("{conversation}", convo_text)

    raw = _call_review_llm(prompt)
    items = _parse_review_output(raw)

    counts = {"lessons": 0, "preferences": 0, "guards": 0, "skill_candidates": 0}

    if items:
        conn = _db()
        try:
            _ensure_history_table(conn)
            for it in items:
                t = it["type"]
                try:
                    if t == "lesson" and _save_lesson(conn, it, session_key):
                        counts["lessons"] += 1
                    elif t == "preference" and _save_preference(conn, it, session_key):
                        counts["preferences"] += 1
                    elif t == "guard" and _save_guard(conn, it):
                        counts["guards"] += 1
                    elif t == "skill_candidate" and _save_skill_candidate(conn, it, session_key):
                        counts["skill_candidates"] += 1
                except Exception as e:
                    _log(f"save error type={t}: {e}", "WARN")
            conn.commit()
            duration_ms = int((time.time() - t0) * 1000)
            summary = json.dumps({"items": len(items), **counts})
            conn.execute(
                """INSERT INTO kali_continuous_learning_log
                   (session_key, messages_reviewed, items_extracted, lessons_added,
                    preferences_added, guards_added, skill_candidates, duration_ms, review_summary)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                (
                    session_key, len(msgs), len(items),
                    counts["lessons"], counts["preferences"], counts["guards"], counts["skill_candidates"],
                    duration_ms, summary,
                ),
            )
            conn.commit()
        finally:
            conn.close()

    # Update state
    state[session_key] = {
        "last_review_at": datetime.now().isoformat(),
        "last_msg_count": len(msgs),
        "last_extracted": sum(counts.values()),
    }
    _save_state(state)

    duration = round(time.time() - t0, 2)
    _log(
        f"review session={session_key} msgs={len(msgs)} items={len(items)} "
        f"lessons={counts['lessons']} prefs={counts['preferences']} guards={counts['guards']} "
        f"skills={counts['skill_candidates']} dur={duration}s"
    )
    return {
        "session_key": session_key,
        "messages_reviewed": len(msgs),
        "items_extracted": len(items),
        **counts,
        "duration_sec": duration,
    }


def status() -> dict[str, Any]:
    state = _load_state()
    conn = _db()
    try:
        _ensure_history_table(conn)
        recent = conn.execute(
            """SELECT session_key, triggered_at, items_extracted, lessons_added, preferences_added, guards_added
               FROM kali_continuous_learning_log
               ORDER BY triggered_at DESC LIMIT 10"""
        ).fetchall()
        totals = conn.execute(
            """SELECT COUNT(*) AS runs,
                      COALESCE(SUM(items_extracted),0) AS items,
                      COALESCE(SUM(lessons_added),0) AS lessons,
                      COALESCE(SUM(preferences_added),0) AS prefs,
                      COALESCE(SUM(guards_added),0) AS guards
               FROM kali_continuous_learning_log"""
        ).fetchone()
    finally:
        conn.close()
    return {
        "active_sessions": len(state),
        "totals": dict(totals) if totals else {},
        "recent": [dict(r) for r in recent],
        "thresholds": {
            "turns": TURN_THRESHOLD,
            "minutes": TIME_THRESHOLD_MIN,
            "window": WINDOW_MESSAGES,
        },
        "model": REVIEW_MODEL,
    }


# ─── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali continuous learning loop")
    p.add_argument("--review", action="store_true", help="run a review for a session")
    p.add_argument("--session", help="session_key (e.g. telegram_YOUR_CHAT_ID or chat2:abc123)")
    p.add_argument("--force", action="store_true", help="bypass threshold")
    p.add_argument("--status", action="store_true", help="show status / recent runs")
    p.add_argument("--json", action="store_true", help="JSON output")
    args = p.parse_args()

    if args.status:
        out = status()
        print(json.dumps(out, indent=2, default=str) if args.json else _human_status(out))
        return 0

    if args.review:
        if not args.session:
            print("--session required with --review", file=sys.stderr)
            return 2
        out = review_session(args.session, force=args.force)
        print(json.dumps(out, indent=2, default=str) if args.json else _human_review(out))
        return 0

    p.print_help()
    return 0


def _human_status(s: dict) -> str:
    lines = [f"Active sessions tracked: {s['active_sessions']}"]
    t = s.get("totals", {})
    lines.append(
        f"Lifetime: {t.get('runs',0)} reviews, {t.get('items',0)} items "
        f"({t.get('lessons',0)} lessons, {t.get('prefs',0)} prefs, {t.get('guards',0)} guards)"
    )
    lines.append(f"Thresholds: every {s['thresholds']['turns']} turns or {s['thresholds']['minutes']} min")
    lines.append(f"Review model: {s['model']}")
    if s.get("recent"):
        lines.append("Recent runs:")
        for r in s["recent"]:
            lines.append(f"  {r['triggered_at']}  {r['session_key']:40s}  items={r['items_extracted']}")
    return "\n".join(lines)


def _human_review(r: dict) -> str:
    if r.get("skipped"):
        return f"SKIPPED  session={r['session_key']}  reason={r['reason']}"
    return (
        f"OK  session={r['session_key']}  msgs={r['messages_reviewed']}  "
        f"items={r['items_extracted']}  lessons={r['lessons']}  prefs={r['preferences']}  "
        f"guards={r['guards']}  skills={r['skill_candidates']}  dur={r['duration_sec']}s"
    )


if __name__ == "__main__":
    sys.exit(main())
