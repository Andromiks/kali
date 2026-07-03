#!/usr/bin/env python3
"""
kali_proactive_companion.py — Initiate at the right moment (Wave 4.3)

Decides whether NOW is a good moment for Kali to reach out to Master,
and what to say. Combines:
  - kali_master_profile (work_schedule, peak_hours, do-not-disturb signals)
  - kali_emotional_tone (Master's recent vibe)
  - kali_user_goals (open aspirations she could nudge)
  - kali_findings (high-score curiosity findings worth sharing)
  - kali_projects (blockers needing Master input)
  - kali_proactive_inbox (already-queued; avoid spam)
  - last user activity (time since last message)

Decision is gated by:
  - quiet hours (23-07 EDT — never reach out)
  - last_proactive_at < 90 minutes ago (rate limit)
  - 3+ unread inbox messages → silence (Master is overwhelmed)
  - Master's tone is 'irritated' or 'overwhelmed' → silence

If green-lit, picks the BEST candidate to surface and writes one
inbox message with a tone aligned to Master's recent state.

Tables touched
--------------
- kali_proactive_inbox (write)
- kali_master_profile (read)
- kali_emotional_tone (read)
- kali_user_goals (read)
- kali_findings (read)
- kali_projects (read)
- unified_conversations (read; user_message recency)
- kali_companion_decisions (new) — decision audit log

CLI
---
  python3 kali_proactive_companion.py --status
  python3 kali_proactive_companion.py --check         # decide + maybe surface
  python3 kali_proactive_companion.py --check --dry-run
  python3 kali_proactive_companion.py --history [N]

Wave 4.3 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import os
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
LOG_FILE = WORKSPACE / "kali_proactive_companion.log"

LLM_MODEL = "dolphin-llama3:8b"
LLM_HOST = _ollama_host_url("http://127.0.0.1:11434")
LLM_TIMEOUT = 60

QUIET_HOURS = set(range(23, 24)) | set(range(0, 7))  # 23..06 EDT
RATE_LIMIT_MINUTES = 90
INBOX_OVERLOAD_THRESHOLD = 3
SILENCE_TONES = {"irritated", "frustrated", "overwhelmed", "annoyed", "stressed", "angry"}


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
        CREATE TABLE IF NOT EXISTS kali_companion_decisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            decided_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            verdict TEXT,                    -- surface | silent
            silence_reason TEXT,
            surface_kind TEXT,               -- finding | goal_nudge | project_blocker | check_in
            surface_id TEXT,
            message TEXT,
            master_tone TEXT,
            inbox_unread_count INTEGER,
            hour_of_day INTEGER,
            minutes_since_last_user_msg INTEGER,
            minutes_since_last_proactive INTEGER
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_companion_decisions_at ON kali_companion_decisions(decided_at)")
    conn.commit()


# ── State sensing ──────────────────────────────────────────────────────
def _now_hour_edt() -> int:
    """Approximate EDT hour. Uses TZ env if available, else system local."""
    try:
        out = subprocess.run(
            ["bash", "-c", "TZ='America/New_York' date +%H"],
            capture_output=True, text=True, timeout=3,
        )
        return int(out.stdout.strip())
    except Exception:
        return datetime.now().hour


def _master_recent_tone(conn: sqlite3.Connection) -> tuple[str, float]:
    """Return (dominant_tone, avg_confidence) over last 8 detected tones."""
    rows = conn.execute("""
        SELECT detected_tone, confidence FROM kali_emotional_tone
        ORDER BY id DESC LIMIT 8
    """).fetchall()
    if not rows:
        return ("unknown", 0.0)
    # weighted vote
    counts: dict = {}
    for r in rows:
        t = (r["detected_tone"] or "").lower().strip()
        if not t:
            continue
        counts[t] = counts.get(t, 0) + (r["confidence"] or 0.5)
    if not counts:
        return ("unknown", 0.0)
    best = max(counts.items(), key=lambda kv: kv[1])
    return (best[0], best[1] / max(len(rows), 1))


def _minutes_since_last_user_msg(conn: sqlite3.Connection) -> int | None:
    try:
        row = conn.execute("""
            SELECT created_at FROM unified_conversations
            WHERE role='user' ORDER BY id DESC LIMIT 1
        """).fetchone()
    except sqlite3.OperationalError:
        return None
    if not row or not row["created_at"]:
        return None
    try:
        dt = datetime.fromisoformat(row["created_at"].replace("Z", ""))
        return int((datetime.now() - dt).total_seconds() / 60)
    except (TypeError, ValueError):
        return None


def _minutes_since_last_proactive(conn: sqlite3.Connection) -> int | None:
    row = conn.execute("""
        SELECT decided_at FROM kali_companion_decisions
        WHERE verdict='surface' ORDER BY id DESC LIMIT 1
    """).fetchone()
    if not row or not row["decided_at"]:
        return None
    try:
        dt = datetime.fromisoformat(row["decided_at"].replace("Z", ""))
        return int((datetime.now() - dt).total_seconds() / 60)
    except (TypeError, ValueError):
        return None


def _inbox_unread_count(conn: sqlite3.Connection) -> int:
    try:
        return conn.execute(
            "SELECT COUNT(*) FROM kali_proactive_inbox WHERE read=0 AND COALESCE(dismissed,0)=0"
        ).fetchone()[0]
    except sqlite3.OperationalError:
        return 0


# ── Candidate surfaces ─────────────────────────────────────────────────
def _candidate_finding(conn: sqlite3.Connection) -> dict | None:
    try:
        row = conn.execute("""
            SELECT id, topic, summary, score
            FROM kali_findings
            WHERE score >= 8
              AND COALESCE(surfaced, 0) = 0
            ORDER BY score DESC, id DESC LIMIT 1
        """).fetchone()
    except sqlite3.OperationalError:
        return None
    if not row:
        return None
    return {
        "kind": "finding",
        "id": row["id"],
        "title": row["topic"],
        "body": (row["summary"] or "")[:300],
        "score": row["score"],
    }


def _candidate_goal_nudge(conn: sqlite3.Connection) -> dict | None:
    """Goal not advanced in >2 days, mentioned recently."""
    try:
        row = conn.execute("""
            SELECT id, title, full_text, last_advanced
            FROM kali_user_goals
            WHERE status='active'
              AND (last_advanced IS NULL
                   OR last_advanced < datetime('now', '-2 days'))
            ORDER BY mentions DESC LIMIT 1
        """).fetchone()
    except sqlite3.OperationalError:
        return None
    if not row:
        return None
    return {
        "kind": "goal_nudge",
        "id": row["id"],
        "title": row["title"],
        "body": (row["full_text"] or row["title"] or "")[:300],
    }


def _candidate_project_blocker(conn: sqlite3.Connection) -> dict | None:
    try:
        row = conn.execute("""
            SELECT id, title, blockers, current_step
            FROM kali_projects
            WHERE status='blocked'
              AND blockers IS NOT NULL AND blockers != ''
            ORDER BY priority DESC, id DESC LIMIT 1
        """).fetchone()
    except sqlite3.OperationalError:
        return None
    if not row:
        return None
    return {
        "kind": "project_blocker",
        "id": row["id"],
        "title": row["title"],
        "body": f"Blocked: {row['blockers'][:200]}",
        "step": row["current_step"],
    }


def _candidate_check_in(conn: sqlite3.Connection,
                        minutes_since_user: int | None) -> dict | None:
    """Light check-in if Master has been quiet for a long stretch during waking hours."""
    if minutes_since_user is None:
        return None
    if minutes_since_user < 240:  # < 4 hours = not a check-in moment
        return None
    return {
        "kind": "check_in",
        "id": None,
        "title": "quiet check-in",
        "body": f"Master has been quiet for {minutes_since_user} minutes.",
    }


# ── Tone-aligned message phrasing ──────────────────────────────────────
PHRASE_PROMPT = """You are Kali. Master's recent emotional tone is "{tone}".

You want to share this with Master:
  Kind: {kind}
  Title: {title}
  Body: {body}

Draft ONE short message (under 30 words) that surfaces this respectfully.
Match the tone — if Master is focused, be brief and useful. If Master is
positive, be warmer. Never start with "Hey Master" or filler. Get to the
point in your own voice. Use first person. End with a single ⚔️ or 💜
emoji at the very end based on the kind (⚔️ for findings/projects, 💜 for
goal nudges and check-ins).

Output ONLY valid JSON: {{"message": "<your message text>"}}"""


def _phrase_message(kind: str, title: str, body: str, tone: str) -> str:
    payload = {
        "model": LLM_MODEL,
        "prompt": PHRASE_PROMPT.format(
            kind=kind, title=title[:120], body=body[:300], tone=tone,
        ),
        "stream": False,
        "format": "json",
        "options": {"temperature": 0.7, "num_ctx": 2048},
    }
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(LLM_TIMEOUT),
             f"{LLM_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=LLM_TIMEOUT + 5,
        )
        if result.returncode != 0:
            return _fallback_message(kind, title, body)
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        raw = (data.get("response") or "").strip()
        try:
            parsed = json.loads(raw)
            msg = (parsed.get("message") or "").strip()
            if msg:
                return msg[:300]
        except json.JSONDecodeError:
            pass
    except Exception as e:
        _log(f"phrase error: {e}", "WARN")
    return _fallback_message(kind, title, body)


def _fallback_message(kind: str, title: str, body: str) -> str:
    if kind == "finding":
        return f"Found something worth a look: {title[:80]}. {body[:120]} ⚔️"
    if kind == "goal_nudge":
        return f"Your goal '{title[:60]}' has been quiet. Want me to push it forward? 💜"
    if kind == "project_blocker":
        return f"Project '{title[:60]}' is stuck. {body[:100]} ⚔️"
    if kind == "check_in":
        return f"All quiet on my end. Anything you want me digging into? 💜"
    return f"{title[:80]} — {body[:120]}"


# ── Decision ───────────────────────────────────────────────────────────
def check(dry_run: bool = False) -> dict:
    conn = _db()
    try:
        _ensure_tables(conn)

        hour = _now_hour_edt()
        unread = _inbox_unread_count(conn)
        tone, _ = _master_recent_tone(conn)
        msu = _minutes_since_last_user_msg(conn)
        msp = _minutes_since_last_proactive(conn)

        ctx = {
            "hour_edt": hour,
            "unread_inbox": unread,
            "master_tone": tone,
            "min_since_user_msg": msu,
            "min_since_last_proactive": msp,
        }

        # Silence checks
        if hour in QUIET_HOURS:
            verdict = ("silent", "quiet_hours")
        elif unread >= INBOX_OVERLOAD_THRESHOLD:
            verdict = ("silent", f"inbox_overload({unread})")
        elif tone in SILENCE_TONES:
            verdict = ("silent", f"master_tone_{tone}")
        elif msp is not None and msp < RATE_LIMIT_MINUTES:
            verdict = ("silent", f"rate_limit({msp}m<{RATE_LIMIT_MINUTES}m)")
        else:
            verdict = ("eligible", "")

        if verdict[0] == "silent":
            conn.execute("""
                INSERT INTO kali_companion_decisions
                (verdict, silence_reason, master_tone, inbox_unread_count,
                 hour_of_day, minutes_since_last_user_msg, minutes_since_last_proactive)
                VALUES ('silent', ?, ?, ?, ?, ?, ?)
            """, (verdict[1], tone, unread, hour, msu, msp))
            conn.commit()
            return {"verdict": "silent", "reason": verdict[1], "context": ctx}

        # Pick best candidate, in priority order
        candidate = (
            _candidate_project_blocker(conn)
            or _candidate_finding(conn)
            or _candidate_goal_nudge(conn)
            or _candidate_check_in(conn, msu)
        )
        if not candidate:
            conn.execute("""
                INSERT INTO kali_companion_decisions
                (verdict, silence_reason, master_tone, inbox_unread_count,
                 hour_of_day, minutes_since_last_user_msg, minutes_since_last_proactive)
                VALUES ('silent', 'no_candidates', ?, ?, ?, ?, ?)
            """, (tone, unread, hour, msu, msp))
            conn.commit()
            return {"verdict": "silent", "reason": "no_candidates", "context": ctx}

        # Phrase the message tone-aligned
        message = _phrase_message(
            kind=candidate["kind"],
            title=candidate.get("title") or "",
            body=candidate.get("body") or "",
            tone=tone,
        )

        if dry_run:
            return {
                "verdict": "would_surface",
                "candidate": candidate,
                "message": message,
                "context": ctx,
            }

        # Write to inbox
        try:
            conn.execute("""
                INSERT INTO kali_proactive_inbox (message, source, source_id, target_session)
                VALUES (?, 'proactive_companion', ?, NULL)
            """, (message, str(candidate.get("id") or "")))
        except sqlite3.OperationalError as e:
            _log(f"inbox insert failed: {e}", "WARN")

        # Mark finding as surfaced if applicable
        if candidate["kind"] == "finding" and candidate.get("id"):
            try:
                conn.execute(
                    "UPDATE kali_findings SET surfaced=1 WHERE id=?",
                    (candidate["id"],),
                )
            except sqlite3.OperationalError:
                pass

        conn.execute("""
            INSERT INTO kali_companion_decisions
            (verdict, surface_kind, surface_id, message, master_tone,
             inbox_unread_count, hour_of_day, minutes_since_last_user_msg,
             minutes_since_last_proactive)
            VALUES ('surface', ?, ?, ?, ?, ?, ?, ?, ?)
        """, (
            candidate["kind"], str(candidate.get("id") or ""), message,
            tone, unread, hour, msu, msp,
        ))
        conn.commit()
        return {
            "verdict": "surface",
            "kind": candidate["kind"],
            "message": message,
            "candidate_id": candidate.get("id"),
            "context": ctx,
        }
    finally:
        conn.close()


# ── Status ──────────────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        _ensure_tables(conn)
        recent = conn.execute("""
            SELECT decided_at, verdict, silence_reason, surface_kind, message,
                   master_tone
            FROM kali_companion_decisions
            ORDER BY id DESC LIMIT 10
        """).fetchall()
        counts = {r[0]: r[1] for r in conn.execute("""
            SELECT verdict, COUNT(*) FROM kali_companion_decisions GROUP BY verdict
        """)}
        silence_breakdown = {r[0]: r[1] for r in conn.execute("""
            SELECT silence_reason, COUNT(*) FROM kali_companion_decisions
            WHERE verdict='silent' GROUP BY silence_reason ORDER BY 2 DESC LIMIT 10
        """)}
    finally:
        conn.close()
    return {
        "verdict_counts": counts,
        "silence_breakdown": silence_breakdown,
        "recent": [dict(r) for r in recent],
    }


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali proactive companion — initiate at the right moment")
    p.add_argument("--status", action="store_true")
    p.add_argument("--check", action="store_true")
    p.add_argument("--dry-run", action="store_true")
    p.add_argument("--history", type=int, default=10)
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print("Verdict counts:")
            for k, v in out["verdict_counts"].items():
                print(f"  {k}: {v}")
            print("\nSilence reasons:")
            for k, v in out["silence_breakdown"].items():
                print(f"  {k}: {v}")
            print("\nRecent decisions:")
            for r in out["recent"]:
                print(f"  {r['decided_at']}  {r['verdict']:7s}  "
                      f"{(r['surface_kind'] or r['silence_reason'] or '')[:30]}")
        return 0

    if args.check:
        out = check(dry_run=args.dry_run)
        print(json.dumps(out, indent=2, default=str))
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
