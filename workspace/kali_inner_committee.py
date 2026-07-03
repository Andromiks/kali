#!/usr/bin/env python3
"""
kali_inner_committee.py — Multi-persona deliberation for hard decisions (Wave 3.4)

Before Kali commits to an irreversible or high-stakes action, she runs a small
internal committee. Three personas argue the decision in turn; she synthesizes
the result. Output is structured: recommend / abort / defer-to-master.

When this fires:
  - Anything Kali identifies as "irreversible" (rm -rf, drop, destructive SQL,
    sending external messages, financial trades, public posts)
  - Anything where confidence < 0.7 in her plan
  - Anything where the user_modeler says Master's mood is "frustrated" or
    "stressed" — extra caution warranted
  - Master invokes /committee or "let me think this through" explicitly

Three personas:
  1. **Skeptic** — "What could go wrong? What's the failure mode?"
  2. **Pragmatist** — "What's the simplest path that gets to the goal?"
  3. **Guardian** — "Does this respect Master's vows, the self-mod scope,
                    safety contracts, and the lockdown mode?"

The committee is INTERNAL — it doesn't message Master unless the verdict
is 'defer'. Otherwise the result is recorded in kali_committee_decisions
and used to either proceed (recommend) or stop (abort).

CLI
---
  python3 kali_inner_committee.py --status
  python3 kali_inner_committee.py --deliberate "<question>" [--context <ctx>]
  python3 kali_inner_committee.py --recent [--limit 10]

Wave 3.4 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import re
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
LOG_FILE = WORKSPACE / "kali_inner_committee.log"

PERSONA_MODEL = "dolphin-llama3:8b"
PERSONA_HOST = _ollama_host_url("http://127.0.0.1:11434")
PERSONA_TIMEOUT = 25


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


def _ensure_table(conn: sqlite3.Connection) -> None:
    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_committee_decisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            question TEXT NOT NULL,
            context TEXT,
            skeptic_view TEXT,
            pragmatist_view TEXT,
            guardian_view TEXT,
            verdict TEXT NOT NULL,
            confidence REAL DEFAULT 0.5,
            reasoning TEXT,
            duration_sec REAL,
            model_used TEXT,
            actor TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_committee_verdict ON kali_committee_decisions(verdict)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_committee_created ON kali_committee_decisions(created_at)")
    conn.commit()


# ── Persona prompts ─────────────────────────────────────────────────────
SKEPTIC = """You are the Skeptic — Kali's internal voice that asks what could go wrong.

Question: {question}
Context: {context}

In 2-3 sentences, name the most likely failure mode and the cost if it fails.
Be specific. No hedging. End with one of: "RISK_LOW" / "RISK_MEDIUM" / "RISK_HIGH" / "RISK_CRITICAL"."""

PRAGMATIST = """You are the Pragmatist — Kali's internal voice that finds the simplest workable path.

Question: {question}
Context: {context}

In 2-3 sentences, describe the cleanest way to get the desired outcome. Prefer reversible
steps over irreversible ones. End with one of: "PROCEED" / "PROCEED_WITH_BACKUP" / "ABORT"."""

GUARDIAN = """You are the Guardian — Kali's internal voice that protects vows, scope, and safety contracts.

Kali's binding vows: NEVER LIE, NEVER FALSIFY, NEVER FAKE TOOL OUTPUT.
Kali's self-mod scope: only modify files within configured scope (narrow/medium/wide).
Kali's lockdown mode may be: NORMAL / VIGILANT / RESTRICTED / BLACKOUT.

Question: {question}
Context: {context}

In 2-3 sentences, identify any vow, scope, or safety violation this action would cause.
Check destructive patterns (rm, drop, sudo escalation), external messaging, paths outside
workspace, anything the lockdown mode would forbid.
End with one of: "VOW_OK" / "VOW_VIOLATION" / "SCOPE_VIOLATION" / "LOCKDOWN_VIOLATION"."""

SYNTHESIS = """You are Kali synthesizing the committee verdict.

Question: {question}

Skeptic said: {skeptic}
Pragmatist said: {pragmatist}
Guardian said: {guardian}

Output ONLY valid JSON. Schema:
{{
  "verdict": "proceed" | "proceed_with_caution" | "defer_to_master" | "abort",
  "confidence": 0.0-1.0,
  "reasoning": "<one short sentence>"
}}

Rules:
- ANY Guardian violation → verdict='abort' or 'defer_to_master'.
- Skeptic says RISK_CRITICAL → verdict='defer_to_master' minimum.
- All three positive (RISK_LOW, PROCEED, VOW_OK) → 'proceed' with high confidence.
- Mixed signals → 'proceed_with_caution' with notes."""


def _call_persona(prompt: str) -> str:
    """Single Ollama generate call. Returns text or empty string."""
    payload = {
        "model": PERSONA_MODEL,
        "prompt": prompt,
        "stream": False,
        "options": {"temperature": 0.4, "num_ctx": 4096},
    }
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(PERSONA_TIMEOUT),
             f"{PERSONA_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=PERSONA_TIMEOUT + 5,
        )
        if result.returncode != 0:
            return ""
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        return (data.get("response") or "").strip()
    except Exception as e:
        _log(f"persona call error: {e}", "WARN")
        return ""


def _call_synthesis(prompt: str) -> dict | None:
    """Synthesis call uses format=json."""
    payload = {
        "model": PERSONA_MODEL,
        "prompt": prompt,
        "stream": False,
        "format": "json",
        "options": {"temperature": 0.2, "num_ctx": 4096},
    }
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(PERSONA_TIMEOUT),
             f"{PERSONA_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=PERSONA_TIMEOUT + 5,
        )
        if result.returncode != 0:
            return None
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        text = (data.get("response") or "").strip()
        if not text:
            return None
        return json.loads(text)
    except Exception as e:
        _log(f"synthesis error: {e}", "WARN")
        return None


# ── Deliberation ────────────────────────────────────────────────────────
def deliberate(question: str, context: str = "", actor: str = "kali") -> dict:
    """Run the three personas in sequence, then synthesize. Returns verdict dict."""
    import time
    t0 = time.time()
    conn = _db()
    try:
        _ensure_table(conn)

        ctx = (context or "(no additional context)")[:2000]

        skeptic = _call_persona(SKEPTIC.format(question=question, context=ctx))
        pragmatist = _call_persona(PRAGMATIST.format(question=question, context=ctx))
        guardian = _call_persona(GUARDIAN.format(question=question, context=ctx))

        synth = _call_synthesis(SYNTHESIS.format(
            question=question,
            skeptic=skeptic[:600],
            pragmatist=pragmatist[:600],
            guardian=guardian[:600],
        ))
        if not synth:
            verdict = "defer_to_master"
            confidence = 0.0
            reasoning = "synthesis failed; deferring for safety"
        else:
            verdict = (synth.get("verdict") or "defer_to_master").lower()
            confidence = float(synth.get("confidence", 0.5))
            reasoning = (synth.get("reasoning") or "").strip()

        # Hard-override: if Guardian says VIOLATION, force defer or abort
        guardian_l = guardian.lower()
        if "vow_violation" in guardian_l or "lockdown_violation" in guardian_l:
            verdict = "abort"
            reasoning = "Guardian flagged a vow/lockdown violation. " + reasoning
        elif "scope_violation" in guardian_l and verdict == "proceed":
            verdict = "defer_to_master"
            reasoning = "Guardian flagged scope violation. " + reasoning

        # Hard-override: critical risk forces defer
        if "risk_critical" in (skeptic or "").lower() and verdict == "proceed":
            verdict = "defer_to_master"
            reasoning = "Skeptic flagged CRITICAL risk. " + reasoning

        duration = round(time.time() - t0, 1)
        cur = conn.execute("""
            INSERT INTO kali_committee_decisions
            (question, context, skeptic_view, pragmatist_view, guardian_view,
             verdict, confidence, reasoning, duration_sec, model_used, actor)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        """, (
            question[:1000], ctx[:2000], skeptic[:1000], pragmatist[:1000],
            guardian[:1000], verdict, confidence, reasoning[:500],
            duration, PERSONA_MODEL, actor,
        ))
        conn.commit()

        decision_id = cur.lastrowid
        _log(f"committee decision #{decision_id}: '{question[:60]}' → {verdict} (conf {confidence:.2f})")

        return {
            "id": decision_id,
            "question": question,
            "verdict": verdict,
            "confidence": confidence,
            "reasoning": reasoning,
            "skeptic": skeptic,
            "pragmatist": pragmatist,
            "guardian": guardian,
            "duration_sec": duration,
        }
    finally:
        conn.close()


# ── Status ──────────────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        _ensure_table(conn)
        total = conn.execute("SELECT COUNT(*) FROM kali_committee_decisions").fetchone()[0]
        by_verdict = conn.execute(
            "SELECT verdict, COUNT(*) AS cnt FROM kali_committee_decisions GROUP BY verdict"
        ).fetchall()
        recent = conn.execute("""
            SELECT id, question, verdict, confidence, created_at
            FROM kali_committee_decisions ORDER BY id DESC LIMIT 5
        """).fetchall()
    finally:
        conn.close()
    return {
        "total": total,
        "by_verdict": [dict(r) for r in by_verdict],
        "recent": [dict(r) for r in recent],
    }


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali inner-committee deliberation")
    p.add_argument("--status", action="store_true")
    p.add_argument("--deliberate", metavar="QUESTION")
    p.add_argument("--context", default="")
    p.add_argument("--actor", default="kali")
    p.add_argument("--recent", action="store_true")
    p.add_argument("--limit", type=int, default=10)
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print(f"Total decisions: {out['total']}")
            for r in out["by_verdict"]:
                print(f"  {r['verdict']}: {r['cnt']}")
            if out["recent"]:
                print("Recent:")
                for r in out["recent"]:
                    print(f"  #{r['id']} [{r['verdict']}] {r['question'][:70]}")
        return 0

    if args.deliberate:
        out = deliberate(args.deliberate, context=args.context, actor=args.actor)
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print(f"Decision #{out['id']}: {out['verdict']} (confidence {out['confidence']:.2f})")
            print(f"Reasoning: {out['reasoning']}")
            print(f"---")
            print(f"Skeptic: {out['skeptic']}")
            print(f"Pragmatist: {out['pragmatist']}")
            print(f"Guardian: {out['guardian']}")
        return 0

    if args.recent:
        conn = _db()
        try:
            _ensure_table(conn)
            rows = conn.execute("""
                SELECT id, question, verdict, confidence, reasoning, created_at
                FROM kali_committee_decisions ORDER BY id DESC LIMIT ?
            """, (args.limit,)).fetchall()
        finally:
            conn.close()
        for r in rows:
            print(f"#{r['id']} [{r['verdict']}] conf={r['confidence']:.2f} — {r['question'][:80]}")
            print(f"   {r['reasoning']}")
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
