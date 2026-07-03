#!/usr/bin/env python3
"""
kali_dream_actions.py — Dream → Action pipeline (Wave 2.3)

Kali generates ~one dream per night during quiet hours. Today they sit in
kali_dreams as journal entries. This module scores each dream for
*actionability* — does the dream contain a concrete, doable improvement?
Score-7+ dreams become enhancement_proposals that the evolution engine
can pick up and execute.

Scoring rubric (LLM-graded 0-10):
  0-3  pure reflection / emotional / abstract
  4-6  insight or pattern but no clear action
  7-8  concrete, specific improvement Kali could implement
  9-10 ready-to-execute task (a command, a file change, a config tweak)

Score >= 7 → write to kali_enhancement_proposals with status='proposed'
and source_evidence='dream'. The auto-execute path (Wave 2.4) will
handle the safe class.

Tables touched
--------------
- kali_dreams  (read; write: actionability_score, scored_at, proposal_id, action_summary)
- kali_enhancement_proposals  (insert when score >= 7)

CLI
---
  python3 kali_dream_actions.py --status
  python3 kali_dream_actions.py --score-pending [--limit 20]
  python3 kali_dream_actions.py --backfill                # score all unscored
  python3 kali_dream_actions.py --rescore <dream_id>      # force-rescore

Wave 2.3 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import os
import sqlite3
import subprocess
import sys
from datetime import datetime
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
LOG_FILE = WORKSPACE / "kali_dream_actions.log"

ACTION_THRESHOLD = 7.0  # dreams scoring >= this become proposals
SCORING_MODEL = "dolphin-llama3:8b"
SCORING_HOST = _ollama_host_url("http://127.0.0.1:11434")
SCORING_TIMEOUT = 30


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


# ── Scoring prompt ──────────────────────────────────────────────────────
SCORING_PROMPT = """You are scoring one of Kali's dreams for ACTIONABILITY.

A dream is a free-form reflection she generated during quiet hours. Some are
pure emotional processing. Others contain concrete, doable ideas — a tool to
build, a config to change, a file to create, a routine to add.

Score the dream 0-10 on actionability:
  0-3  Pure reflection, emotion, or abstract thought. No action.
  4-6  Has an insight or pattern, but no specific actionable task.
  7-8  Concrete and specific. Names a file, command, or config to change.
  9-10 Ready to execute. A complete shell command, file path, or SQL.

Output ONLY valid JSON. No prose. Schema:
{
  "score": 0-10,
  "action_summary": "<one sentence describing the actionable change, or empty if score < 7>",
  "category": "code_change" | "config_change" | "research" | "self_improvement" | "reflection",
  "reasoning": "<one short sentence why you scored it that way>"
}

Dream type: {dream_type}
Dream content:
{content}

Score:
"""


def _call_scorer(prompt: str) -> dict | None:
    """Call the local model via Ollama with format=json. Returns parsed dict or None."""
    payload = {
        "model": SCORING_MODEL,
        "prompt": prompt,
        "stream": False,
        "format": "json",
        "options": {"temperature": 0.1, "num_ctx": 4096},
    }
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(SCORING_TIMEOUT),
             f"{SCORING_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=SCORING_TIMEOUT + 5,
        )
        if result.returncode != 0:
            _log(f"scorer curl exit={result.returncode}", "WARN")
            return None
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        text = (data.get("response") or "").strip()
        if not text:
            return None
        # The model returned JSON via format=json — parse it
        return json.loads(text)
    except subprocess.TimeoutExpired:
        _log("scorer timeout", "WARN")
        return None
    except json.JSONDecodeError as e:
        _log(f"scorer JSON parse failed: {e}", "WARN")
        return None
    except Exception as e:
        _log(f"scorer error: {e}", "WARN")
        return None


# ── Scoring + proposal creation ─────────────────────────────────────────
def score_dream(dream_id: int, force: bool = False) -> dict:
    """Score one dream. If score >= ACTION_THRESHOLD, create an enhancement_proposal."""
    conn = _db()
    try:
        row = conn.execute(
            "SELECT id, dream_type, content, actionability_score, proposal_id FROM kali_dreams WHERE id = ?",
            (dream_id,),
        ).fetchone()
        if not row:
            return {"error": f"dream {dream_id} not found"}
        if row["actionability_score"] is not None and not force:
            return {
                "dream_id": dream_id,
                "skipped": "already_scored",
                "score": row["actionability_score"],
            }

        prompt = SCORING_PROMPT.replace("{dream_type}", row["dream_type"] or "unknown") \
                               .replace("{content}", (row["content"] or "")[:3000])
        result = _call_scorer(prompt)
        if not result:
            return {"dream_id": dream_id, "error": "scorer failed"}

        score = float(result.get("score", 0))
        score = max(0.0, min(10.0, score))
        action = (result.get("action_summary") or "").strip()
        category = (result.get("category") or "reflection").strip()
        reasoning = (result.get("reasoning") or "").strip()
        now = datetime.now().isoformat()

        # Record the score on the dream
        conn.execute(
            "UPDATE kali_dreams SET actionability_score = ?, scored_at = ?, action_summary = ? WHERE id = ?",
            (score, now, action[:500] if score >= ACTION_THRESHOLD else None, dream_id),
        )

        proposal_id = None
        if score >= ACTION_THRESHOLD and action:
            # Create the proposal — this is the dream → action bridge
            steps = [
                f"Origin: dream #{dream_id} ({row['dream_type']}). {reasoning}",
                f"Proposed action: {action}",
                f"Category: {category}",
            ]
            evidence = json.dumps({
                "source": "dream",
                "dream_id": dream_id,
                "score": score,
                "category": category,
                "reasoning": reasoning,
            })

            cur = conn.execute(
                """
                INSERT INTO kali_enhancement_proposals
                (gap_description, proposed_steps, expected_outcome, estimated_effort,
                 risk_assessment, requires_approval, status, source_domain, source_evidence)
                VALUES (?, ?, ?, ?, ?, 1, 'proposed', 'dream', ?)
                """,
                (
                    f"Dream-derived action: {action}",
                    json.dumps(steps),
                    f"Implements: {action}",
                    "low" if category in ("config_change", "research") else "medium",
                    "Dream-sourced; requires Master review before execution.",
                    evidence,
                ),
            )
            proposal_id = cur.lastrowid
            conn.execute(
                "UPDATE kali_dreams SET proposal_id = ? WHERE id = ?",
                (proposal_id, dream_id),
            )
            _log(f"dream {dream_id} score={score:.1f} → proposal #{proposal_id}: {action[:80]}")

        conn.commit()
        return {
            "dream_id": dream_id,
            "score": score,
            "category": category,
            "action": action,
            "proposal_id": proposal_id,
            "reasoning": reasoning,
        }
    finally:
        conn.close()


def score_pending(limit: int = 20) -> dict:
    """Score all unscored dreams up to `limit`, oldest first."""
    conn = _db()
    try:
        rows = conn.execute(
            """
            SELECT id FROM kali_dreams
            WHERE actionability_score IS NULL
            ORDER BY id ASC LIMIT ?
            """,
            (limit,),
        ).fetchall()
    finally:
        conn.close()

    if not rows:
        return {"processed": 0, "actionable": 0, "proposals_created": 0}

    processed = 0
    actionable = 0
    proposals = 0
    for r in rows:
        result = score_dream(r["id"])
        processed += 1
        if "error" in result:
            continue
        if result.get("score", 0) >= ACTION_THRESHOLD:
            actionable += 1
        if result.get("proposal_id"):
            proposals += 1

    return {
        "processed": processed,
        "actionable": actionable,
        "proposals_created": proposals,
    }


def backfill(batch_size: int = 20) -> dict:
    """Score all unscored dreams in batches."""
    total = {"processed": 0, "actionable": 0, "proposals_created": 0}
    iterations = 0
    while True:
        result = score_pending(limit=batch_size)
        if result["processed"] == 0:
            break
        total["processed"] += result["processed"]
        total["actionable"] += result["actionable"]
        total["proposals_created"] += result["proposals_created"]
        iterations += 1
        _log(f"backfill iter={iterations} batch={result}")
    return {"iterations": iterations, **total}


def status() -> dict:
    conn = _db()
    try:
        total = conn.execute("SELECT COUNT(*) FROM kali_dreams").fetchone()[0]
        scored = conn.execute("SELECT COUNT(*) FROM kali_dreams WHERE actionability_score IS NOT NULL").fetchone()[0]
        actionable = conn.execute(
            f"SELECT COUNT(*) FROM kali_dreams WHERE actionability_score >= {ACTION_THRESHOLD}"
        ).fetchone()[0]
        proposals = conn.execute(
            "SELECT COUNT(*) FROM kali_dreams WHERE proposal_id IS NOT NULL"
        ).fetchone()[0]
        avg = conn.execute(
            "SELECT AVG(actionability_score) FROM kali_dreams WHERE actionability_score IS NOT NULL"
        ).fetchone()[0]
        latest = conn.execute(
            """SELECT id, actionability_score, action_summary FROM kali_dreams
               WHERE actionability_score IS NOT NULL ORDER BY scored_at DESC LIMIT 5"""
        ).fetchall()
    finally:
        conn.close()
    return {
        "total_dreams": total,
        "scored": scored,
        "pending": total - scored,
        "actionable": actionable,
        "proposals_created": proposals,
        "avg_score": round(float(avg), 2) if avg is not None else 0.0,
        "threshold": ACTION_THRESHOLD,
        "recent_scored": [dict(r) for r in latest],
    }


def main() -> int:
    p = argparse.ArgumentParser(description="Kali dream-action pipeline")
    p.add_argument("--status", action="store_true")
    p.add_argument("--score-pending", action="store_true")
    p.add_argument("--backfill", action="store_true")
    p.add_argument("--rescore", type=int, metavar="DREAM_ID")
    p.add_argument("--limit", type=int, default=20)
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print(f"Total dreams:    {out['total_dreams']}")
            print(f"Scored:          {out['scored']}  (pending: {out['pending']})")
            print(f"Actionable:      {out['actionable']}  (>= {out['threshold']})")
            print(f"Proposals made:  {out['proposals_created']}")
            print(f"Average score:   {out['avg_score']}")
            if out["recent_scored"]:
                print("Recent scored:")
                for r in out["recent_scored"]:
                    a = (r.get("action_summary") or "").replace("\n", " ")[:80]
                    print(f"  #{r['id']}  score={r['actionability_score']}  {a}")
        return 0

    if args.rescore:
        out = score_dream(args.rescore, force=True)
        print(json.dumps(out, indent=2, default=str) if args.json else out)
        return 0

    if args.score_pending:
        out = score_pending(limit=args.limit)
        print(json.dumps(out, indent=2) if args.json else out)
        return 0

    if args.backfill:
        out = backfill()
        print(json.dumps(out, indent=2) if args.json else out)
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
