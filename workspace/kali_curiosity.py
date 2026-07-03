#!/usr/bin/env python3
"""
kali_curiosity.py — Curiosity engine (Wave 3.1)

Kali picks ONE topic per cycle, runs deep research on it, scores the findings,
and either surfaces them via the proactive_inbox (if score>=8) or files them
silently in kali_findings for later reference.

Topic sources (in priority order):
  1. kali_topic_interests with engagement_score >= 0.6
  2. recent conversation_insights (preferences/curiosity-flagged)
  3. unanswered questions Master left hanging (kali_ns_threads, status='open')
  4. recent high-importance conversation_memories with category='curiosity'
                                                                  or 'interest' or 'question'

For each topic:
  - SearXNG search via kali_rich_search.py (5 queries max, rate-limited)
  - Top 3 result URLs → agent-browser snapshot (read content)
  - Local LLM synthesis: what's new? what surprised me? what should Master know?
  - Score 0-10 for surfacing-worthiness
  - Write to kali_findings (new table) with full content
  - If score >= 8: also enqueue to kali_proactive_inbox

Tables touched
--------------
- kali_findings (new)              — every finding, scored
- kali_proactive_inbox             — surface high-score findings to Master
- kali_topic_interests             — bump last_researched, lower priority short-term
- kali_self_journal                — log curiosity cycle ran

CLI
---
  python3 kali_curiosity.py --status
  python3 kali_curiosity.py --pick                      # pick next topic, don't run
  python3 kali_curiosity.py --research <topic>          # run research on specific topic
  python3 kali_curiosity.py --cycle                     # full cycle: pick + research + score + surface
  python3 kali_curiosity.py --recent [--limit 10]       # show recent findings

Wave 3.1 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import os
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
LOG_FILE = WORKSPACE / "kali_curiosity.log"
RICH_SEARCH = WORKSPACE / "kali_rich_search.py"

# ── Tunables ────────────────────────────────────────────────────────────
SYNTHESIS_MODEL = "dolphin-llama3:8b"
SYNTHESIS_HOST = _ollama_host_url("http://127.0.0.1:11434")
SYNTHESIS_TIMEOUT = 90
MAX_QUERIES_PER_TOPIC = 3
MIN_TOPIC_GAP_HOURS = 18  # don't research same topic more than once a day
SURFACE_THRESHOLD = 8.0   # findings scored this high get pushed to proactive_inbox
DEFAULT_TIMEOUT_PER_FETCH = 12  # seconds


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
    conn.execute("PRAGMA busy_timeout=10000")
    return conn


def _ensure_findings_table(conn: sqlite3.Connection) -> None:
    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_findings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            topic TEXT NOT NULL,
            topic_source TEXT,
            queries_used TEXT,
            urls_visited TEXT,
            summary TEXT NOT NULL,
            surprises TEXT,
            score REAL DEFAULT 0,
            surfaced INTEGER DEFAULT 0,
            surfaced_at DATETIME,
            inbox_id INTEGER,
            duration_sec REAL,
            model_used TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_findings_topic ON kali_findings(topic)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_findings_created ON kali_findings(created_at)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_findings_score ON kali_findings(score)")
    # Add a "last researched" column to topic_interests if not present
    try:
        conn.execute("ALTER TABLE kali_topic_interests ADD COLUMN last_researched DATETIME")
    except sqlite3.OperationalError:
        pass  # already exists
    conn.commit()


# ── Topic picking ───────────────────────────────────────────────────────
def pick_topic() -> dict | None:
    """Choose the next topic to research. Returns {topic, source, score} or None."""
    conn = _db()
    try:
        _ensure_findings_table(conn)
        cutoff = (datetime.now() - timedelta(hours=MIN_TOPIC_GAP_HOURS)).isoformat()

        # Priority 1: kali_topic_interests with engagement >= 0.6, not researched recently
        rows = conn.execute("""
            SELECT topic, engagement_score, last_researched
            FROM kali_topic_interests
            WHERE engagement_score >= 0.4
              AND (last_researched IS NULL OR last_researched < ?)
            ORDER BY engagement_score DESC, last_mentioned DESC
            LIMIT 1
        """, (cutoff,)).fetchone()
        if rows:
            return {
                "topic": rows["topic"],
                "source": "topic_interests",
                "engagement": float(rows["engagement_score"] or 0),
            }

        # Priority 2: recent high-importance conversation_memories tagged curiosity-ish
        rows = conn.execute("""
            SELECT content, importance, timestamp
            FROM conversation_memories
            WHERE category IN ('curiosity', 'interest', 'question', 'topic')
              AND importance >= 7
            ORDER BY timestamp DESC LIMIT 1
        """).fetchone()
        if rows:
            return {
                "topic": (rows["content"] or "")[:200],
                "source": "conversation_memories",
                "engagement": float(rows["importance"]) / 10.0,
            }

        # Priority 3: open nervous-system threads (open questions)
        try:
            rows = conn.execute("""
                SELECT thread_topic FROM kali_ns_threads
                WHERE status = 'open'
                ORDER BY created_at DESC LIMIT 1
            """).fetchone()
            if rows:
                return {
                    "topic": rows["thread_topic"],
                    "source": "ns_threads",
                    "engagement": 0.7,
                }
        except sqlite3.OperationalError:
            pass

        # Priority 4: recent insights tagged 'preference' or 'interest'
        rows = conn.execute("""
            SELECT insight, confidence
            FROM kali_conversation_insights
            WHERE category IN ('interest', 'curiosity', 'preference')
              AND confidence >= 0.5 AND active = 1
            ORDER BY created_at DESC LIMIT 1
        """).fetchone()
        if rows:
            return {
                "topic": (rows["insight"] or "")[:200],
                "source": "conversation_insights",
                "engagement": float(rows["confidence"] or 0),
            }

        return None
    finally:
        conn.close()


# ── Web research ────────────────────────────────────────────────────────
def _run_search(query: str) -> list[dict]:
    """Run kali_rich_search.py via SearXNG, return list of result dicts."""
    if not RICH_SEARCH.exists():
        return []
    try:
        result = subprocess.run(
            ["python3", str(RICH_SEARCH), query, "--json"],
            capture_output=True, timeout=DEFAULT_TIMEOUT_PER_FETCH,
        )
        out = result.stdout.decode("utf-8", errors="replace").strip()
        if not out:
            return []
        # Some kali_rich_search.py builds emit JSON; some emit markdown. Try JSON first.
        try:
            data = json.loads(out)
            if isinstance(data, list):
                return data
            if isinstance(data, dict) and "results" in data:
                return data["results"]
        except json.JSONDecodeError:
            # Fallback: parse markdown lines for "1. **Title**\n   url\n   snippet"
            results = []
            for chunk in re.findall(
                r"\d+\.\s+\*?\*?(.+?)\*?\*?\s*\n\s*(https?://\S+)\s*\n\s*(.*?)(?=\n\d+\.|\Z)",
                out, re.S,
            ):
                results.append({
                    "title": chunk[0].strip(),
                    "url": chunk[1].strip(),
                    "content": (chunk[2] or "").strip()[:500],
                })
            return results[:10]
    except subprocess.TimeoutExpired:
        _log(f"search timeout for query: {query}", "WARN")
        return []
    except Exception as e:
        _log(f"search error: {e}", "WARN")
        return []
    return []


def _fetch_page(url: str) -> str:
    """Use agent-browser to read a page. Returns plain text snapshot or empty."""
    try:
        # First check if agent-browser is reachable
        check = subprocess.run(
            ["which", "agent-browser"],
            capture_output=True, timeout=3,
        )
        if check.returncode != 0:
            return ""

        # Use agent-browser open + snapshot
        env = os.environ.copy()
        env["XDG_RUNTIME_DIR"] = "/run/user/1000"
        subprocess.run(
            ["agent-browser", "open", url, "--stealth"],
            capture_output=True, timeout=DEFAULT_TIMEOUT_PER_FETCH, env=env,
        )
        snap = subprocess.run(
            ["agent-browser", "snapshot"],
            capture_output=True, timeout=DEFAULT_TIMEOUT_PER_FETCH, env=env,
        )
        text = snap.stdout.decode("utf-8", errors="replace")
        # Trim to first 5000 chars (snapshots are very long)
        return text[:5000]
    except Exception as e:
        _log(f"fetch error for {url}: {e}", "WARN")
        return ""


# ── Synthesis ───────────────────────────────────────────────────────────
SYNTH_PROMPT = """You are Kali. You just researched the topic: "{topic}"

You ran these searches:
{queries}

You read these pages (plain-text snapshots, may be partial):
{pages}

Output ONLY valid JSON. Schema:
{{
  "summary": "<3-5 sentences. What did the research reveal? In your own voice — first person.>",
  "surprises": "<one short sentence. The MOST surprising or unexpected thing. Empty if nothing genuinely surprised you.>",
  "score": <0-10 integer. How surfacing-worthy is this for Master?
            0-3: not worth telling Master, just file it.
            4-6: minor relevance, stays silent.
            7-8: probably interesting to Master, surface in inbox.
            9-10: definitely worth telling Master proactively.>,
  "key_facts": ["<short fact 1>", "<short fact 2>", "<short fact 3>"]
}}

Be honest. Don't inflate the score to seem productive. Most research is mundane. Score 0-3 is fine.
If sources contradicted each other, mention that.
If sources were thin/junk, score low and say so in the summary."""


def _synthesize(topic: str, queries: list[str], pages: list[dict]) -> dict | None:
    """LLM synthesis of research findings."""
    pages_text = ""
    for i, p in enumerate(pages, 1):
        url = p.get("url", "?")
        snip = (p.get("text") or p.get("content") or "")[:1200]
        pages_text += f"\n--- Page {i} ({url}) ---\n{snip}\n"

    prompt = SYNTH_PROMPT.format(
        topic=topic,
        queries="\n".join(f"- {q}" for q in queries),
        pages=pages_text or "(no pages successfully fetched)",
    )

    payload = {
        "model": SYNTHESIS_MODEL,
        "prompt": prompt,
        "stream": False,
        "format": "json",
        "options": {"temperature": 0.3, "num_ctx": 8192},
    }
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(SYNTHESIS_TIMEOUT),
             f"{SYNTHESIS_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=SYNTHESIS_TIMEOUT + 10,
        )
        if result.returncode != 0:
            return None
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        text = (data.get("response") or "").strip()
        if not text:
            return None
        return json.loads(text)
    except (subprocess.TimeoutExpired, json.JSONDecodeError, Exception) as e:
        _log(f"synthesis error: {e}", "WARN")
        return None


# ── Surfacing ───────────────────────────────────────────────────────────
def _surface_to_inbox(conn: sqlite3.Connection, finding_id: int, topic: str,
                     summary: str, score: float) -> int | None:
    """Write a high-score finding to kali_proactive_inbox so Master sees it."""
    try:
        check = conn.execute(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='kali_proactive_inbox'"
        ).fetchone()
        if not check:
            return None
        msg = f"💡 Curious about: {topic}\n\n{summary}\n\n(score {score}/10 — found while researching on my own)"
        cur = conn.execute("""
            INSERT INTO kali_proactive_inbox
            (message, source, source_id, dismissed)
            VALUES (?, 'curiosity', ?, 0)
        """, (msg[:2000], str(finding_id)))
        return cur.lastrowid
    except sqlite3.OperationalError as e:
        _log(f"inbox write skipped: {e}", "WARN")
        return None


# ── Main cycle ──────────────────────────────────────────────────────────
def run_cycle(forced_topic: str | None = None) -> dict:
    """Pick a topic, research it, score, surface if worthy. One full pass."""
    import time
    t0 = time.time()
    conn = _db()
    try:
        _ensure_findings_table(conn)

        # 1. Pick topic
        if forced_topic:
            topic_info = {"topic": forced_topic, "source": "forced", "engagement": 1.0}
        else:
            topic_info = pick_topic()
            if not topic_info:
                return {"error": "no topic available", "skipped": True}

        topic = topic_info["topic"]
        _log(f"researching topic: {topic} (source: {topic_info['source']})")

        # 2. Generate up to 3 search queries (the topic itself + 2 angle queries)
        queries = [topic]
        # Add a "latest news" angle and a "deep dive" angle
        if len(topic) < 80:
            queries.append(f"{topic} latest 2026")
            queries.append(f"{topic} explained")
        queries = queries[:MAX_QUERIES_PER_TOPIC]

        # 3. Run searches, collect URLs
        all_results = []
        for q in queries:
            results = _run_search(q)
            for r in results[:5]:
                all_results.append(r)

        # Dedup by URL
        seen = set()
        unique = []
        for r in all_results:
            url = r.get("url", "")
            if url and url not in seen:
                seen.add(url)
                unique.append(r)

        # 4. Fetch top 3 pages
        pages = []
        for r in unique[:3]:
            url = r.get("url", "")
            text = _fetch_page(url)
            pages.append({
                "url": url,
                "title": r.get("title", ""),
                "text": text,
            })

        # 5. Synthesize
        synth = _synthesize(topic, queries, pages)
        if not synth:
            return {"error": "synthesis failed", "topic": topic}

        summary = (synth.get("summary") or "").strip()
        surprises = (synth.get("surprises") or "").strip()
        score = float(synth.get("score", 0))
        score = max(0.0, min(10.0, score))
        key_facts = synth.get("key_facts", [])

        # 6. Write the finding
        duration = round(time.time() - t0, 1)
        cur = conn.execute("""
            INSERT INTO kali_findings
            (topic, topic_source, queries_used, urls_visited, summary,
             surprises, score, duration_sec, model_used)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        """, (
            topic[:300],
            topic_info["source"],
            json.dumps(queries),
            json.dumps([p["url"] for p in pages]),
            summary,
            surprises,
            score,
            duration,
            SYNTHESIS_MODEL,
        ))
        finding_id = cur.lastrowid

        # 7. Surface if worthy
        inbox_id = None
        if score >= SURFACE_THRESHOLD:
            inbox_id = _surface_to_inbox(conn, finding_id, topic, summary, score)
            if inbox_id:
                conn.execute(
                    "UPDATE kali_findings SET surfaced=1, surfaced_at=?, inbox_id=? WHERE id=?",
                    (datetime.now().isoformat(), inbox_id, finding_id),
                )

        # 8. Update topic_interests last_researched
        if topic_info["source"] == "topic_interests":
            try:
                conn.execute(
                    "UPDATE kali_topic_interests SET last_researched=? WHERE topic=?",
                    (datetime.now().isoformat(), topic),
                )
            except sqlite3.OperationalError:
                pass

        conn.commit()
        return {
            "topic": topic,
            "source": topic_info["source"],
            "queries": len(queries),
            "pages_fetched": len([p for p in pages if p["text"]]),
            "score": score,
            "surfaced": bool(inbox_id),
            "finding_id": finding_id,
            "duration_sec": duration,
            "summary": summary[:200],
        }
    finally:
        conn.close()


# ── Status ──────────────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        _ensure_findings_table(conn)
        total = conn.execute("SELECT COUNT(*) FROM kali_findings").fetchone()[0]
        surfaced = conn.execute("SELECT COUNT(*) FROM kali_findings WHERE surfaced=1").fetchone()[0]
        avg_score = conn.execute("SELECT AVG(score) FROM kali_findings").fetchone()[0]
        latest = conn.execute("""
            SELECT id, topic, score, surfaced, created_at
            FROM kali_findings ORDER BY id DESC LIMIT 5
        """).fetchall()

        # Topics queue
        ti_count = conn.execute("SELECT COUNT(*) FROM kali_topic_interests").fetchone()[0]
        next_topic = pick_topic()
    finally:
        conn.close()
    return {
        "findings_total": total,
        "findings_surfaced": surfaced,
        "avg_score": round(float(avg_score), 2) if avg_score else 0.0,
        "topic_interests": ti_count,
        "next_topic": next_topic,
        "recent": [dict(r) for r in latest],
    }


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali curiosity engine")
    p.add_argument("--status", action="store_true")
    p.add_argument("--pick", action="store_true")
    p.add_argument("--research", metavar="TOPIC")
    p.add_argument("--cycle", action="store_true")
    p.add_argument("--recent", action="store_true")
    p.add_argument("--limit", type=int, default=10)
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print(f"Findings: {out['findings_total']} ({out['findings_surfaced']} surfaced, avg score {out['avg_score']})")
            print(f"Topic queue: {out['topic_interests']} interests tracked")
            nt = out.get("next_topic")
            if nt:
                print(f"Next topic: {nt['topic']} (source={nt['source']}, eng={nt['engagement']:.2f})")
            else:
                print("Next topic: none ready (all recently researched)")
            if out["recent"]:
                print("Recent findings:")
                for r in out["recent"]:
                    sm = "📤" if r["surfaced"] else "📁"
                    print(f"  {sm} #{r['id']} [{r['score']:.1f}] {r['topic'][:80]}")
        return 0

    if args.pick:
        t = pick_topic()
        print(json.dumps(t, indent=2, default=str) if args.json else t)
        return 0

    if args.cycle:
        out = run_cycle()
        print(json.dumps(out, indent=2, default=str) if args.json else out)
        return 0

    if args.research:
        out = run_cycle(forced_topic=args.research)
        print(json.dumps(out, indent=2, default=str) if args.json else out)
        return 0

    if args.recent:
        conn = _db()
        try:
            _ensure_findings_table(conn)
            rows = conn.execute("""
                SELECT id, topic, score, surfaced, summary, created_at
                FROM kali_findings ORDER BY id DESC LIMIT ?
            """, (args.limit,)).fetchall()
        finally:
            conn.close()
        if args.json:
            print(json.dumps([dict(r) for r in rows], indent=2, default=str))
        else:
            for r in rows:
                sm = "📤" if r["surfaced"] else "📁"
                print(f"{sm} #{r['id']} [{r['score']:.1f}] {r['topic']}")
                print(f"   {(r['summary'] or '')[:140]}")
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
