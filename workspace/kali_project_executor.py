#!/usr/bin/env python3
"""
kali_project_executor.py — Multi-day project tracker (Wave 4.2)

Lets Kali carry projects across days/weeks. A project = a multi-step
intent that can't finish in one session. Examples:
  - "Build a recon script for blueprint.am"
  - "Research and summarize the top 5 OSINT tools"
  - "Audit the home network and write a report"

Each project has:
  - title, goal, current step, blockers
  - a checkpoint log (one row per work session)
  - a status: planning / active / blocked / paused / completed / archived

Pipeline:
  1. PROPOSE — every cycle, look for new projects from:
       a. kali_user_goals (status=active, advance_count >= 2 — graduated to project)
       b. enhancement_proposals where source_evidence='dream' and tier='research'
       c. ns_threads still open after 24h (recurring concern → project candidate)
  2. ADVANCE — for each active project, propose the *next concrete step*
       given the latest checkpoint. LLM picks one step and a tool call.
  3. CHECKPOINT — write a row whenever progress is made (even one search,
     one note, one finding). Each checkpoint logs: step description,
     evidence found, blockers, next step.
  4. SURFACE — if step needs Master input (decision, credentials, choice),
     drop a message in kali_proactive_inbox.
  5. ARCHIVE — projects with no progress in 14 days go paused;
     paused for 30 days go archived.

Tables touched
--------------
- kali_projects (new)
- kali_project_checkpoints (new)
- kali_user_goals (read; graduates goals)
- kali_proactive_inbox (write; surfaces blockers)
- enhancement_proposals (read; from dream actions)

CLI
---
  python3 kali_project_executor.py --status
  python3 kali_project_executor.py --list
  python3 kali_project_executor.py --propose
  python3 kali_project_executor.py --advance [project_id]
  python3 kali_project_executor.py --advance-all
  python3 kali_project_executor.py --checkpoint <project_id> --note "..."
  python3 kali_project_executor.py --pause <project_id>
  python3 kali_project_executor.py --complete <project_id>

Wave 4.2 — May 16, 2026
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
LOG_FILE = WORKSPACE / "kali_project_executor.log"

LLM_MODEL = "dolphin-llama3:8b"
LLM_HOST = _ollama_host_url("http://127.0.0.1:11434")
LLM_TIMEOUT = 60

GOAL_GRADUATION_THRESHOLD = 2  # advance_count >= 2 → graduate to project
PAUSE_AFTER_DAYS = 14
ARCHIVE_AFTER_PAUSED_DAYS = 30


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
        CREATE TABLE IF NOT EXISTS kali_projects (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            goal TEXT,
            origin_type TEXT,           -- goal | proposal | thread | manual
            origin_id INTEGER,
            status TEXT DEFAULT 'planning',  -- planning|active|blocked|paused|completed|archived
            current_step TEXT,
            blockers TEXT,
            priority INTEGER DEFAULT 5,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_advanced_at DATETIME,
            paused_at DATETIME,
            completed_at DATETIME,
            archived_at DATETIME,
            checkpoint_count INTEGER DEFAULT 0
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_projects_status ON kali_projects(status)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_projects_advanced ON kali_projects(last_advanced_at)")

    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_project_checkpoints (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            project_id INTEGER NOT NULL,
            step_number INTEGER,
            step_description TEXT,
            action_taken TEXT,
            outcome TEXT,
            evidence TEXT,
            blockers TEXT,
            next_step TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (project_id) REFERENCES kali_projects(id)
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_checkpoints_project ON kali_project_checkpoints(project_id)")
    conn.commit()


def _call_llm(prompt: str, format_json: bool = True) -> str | None:
    payload = {
        "model": LLM_MODEL,
        "prompt": prompt,
        "stream": False,
        "options": {"temperature": 0.5, "num_ctx": 8192},
    }
    if format_json:
        payload["format"] = "json"
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(LLM_TIMEOUT),
             f"{LLM_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=LLM_TIMEOUT + 5,
        )
        if result.returncode != 0:
            return None
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        return (data.get("response") or "").strip()
    except Exception as e:
        _log(f"llm error: {e}", "WARN")
        return None


# ── PROPOSE: find new project candidates ───────────────────────────────
def propose_projects() -> list[int]:
    """Look at user goals, dream proposals, and stale threads. Create projects."""
    conn = _db()
    new_ids = []
    try:
        _ensure_tables(conn)

        # 1. Graduate user goals — either advance_count >= threshold OR
        #    mentions >= 3 (recurring concern, even if not yet advanced)
        rows = conn.execute("""
            SELECT g.id, g.title, g.full_text, g.advance_count, g.mentions
            FROM kali_user_goals g
            WHERE g.status = 'active'
              AND (g.advance_count >= ? OR g.mentions >= 3)
              AND NOT EXISTS (
                SELECT 1 FROM kali_projects p
                WHERE p.origin_type='goal' AND p.origin_id=g.id
              )
        """, (GOAL_GRADUATION_THRESHOLD,)).fetchall()

        for r in rows:
            cur = conn.execute("""
                INSERT INTO kali_projects (title, goal, origin_type, origin_id, status, priority)
                VALUES (?, ?, 'goal', ?, 'planning', 7)
            """, (r["title"][:120], (r["full_text"] or r["title"])[:1000], r["id"]))
            new_ids.append(cur.lastrowid)
            _log(f"new project from goal#{r['id']}: {r['title'][:60]}")

        # 2. From research-tier dream proposals
        try:
            rows = conn.execute("""
                SELECT id, title, description
                FROM enhancement_proposals
                WHERE source_evidence='dream'
                  AND status IN ('pending','accepted')
                  AND length(description) > 50
                  AND NOT EXISTS (
                    SELECT 1 FROM kali_projects p
                    WHERE p.origin_type='proposal' AND p.origin_id=enhancement_proposals.id
                  )
                LIMIT 5
            """).fetchall()
            for r in rows:
                cur = conn.execute("""
                    INSERT INTO kali_projects (title, goal, origin_type, origin_id, status, priority)
                    VALUES (?, ?, 'proposal', ?, 'planning', 5)
                """, ((r["title"] or "Untitled proposal")[:120],
                      (r["description"] or "")[:1000], r["id"]))
                new_ids.append(cur.lastrowid)
                _log(f"new project from proposal#{r['id']}: {(r['title'] or '')[:60]}")
        except sqlite3.OperationalError:
            pass  # enhancement_proposals may not exist yet

        # 3. From open ns_threads >24h old
        try:
            rows = conn.execute("""
                SELECT id, title, description
                FROM kali_ns_threads
                WHERE status='open'
                  AND created_at < datetime('now', '-24 hours')
                  AND NOT EXISTS (
                    SELECT 1 FROM kali_projects p
                    WHERE p.origin_type='thread' AND p.origin_id=kali_ns_threads.id
                  )
                LIMIT 3
            """).fetchall()
            for r in rows:
                cur = conn.execute("""
                    INSERT INTO kali_projects (title, goal, origin_type, origin_id, status, priority)
                    VALUES (?, ?, 'thread', ?, 'planning', 4)
                """, ((r["title"] or "Open thread")[:120],
                      (r["description"] or r["title"] or "")[:1000], r["id"]))
                new_ids.append(cur.lastrowid)
                _log(f"new project from thread#{r['id']}: {(r['title'] or '')[:60]}")
        except sqlite3.OperationalError:
            pass

        conn.commit()
    finally:
        conn.close()
    return new_ids


# ── ADVANCE: generate next-step plan for one project ───────────────────
ADVANCE_PROMPT = """You are advancing one of Kali's multi-day projects.

PROJECT TITLE: {title}
GOAL: {goal}
CURRENT STATUS: {status}
PRIOR CHECKPOINTS: {checkpoints}

Decide the NEXT concrete step. Choose ONE category:
  - research: kick off a search/scrape (output a single SearXNG query or URL)
  - draft: write/edit a file (output the path and intent)
  - notify: surface a question/blocker to Master via inbox
  - delegate: hand off to another sub-agent or tool
  - mark_blocked: set status to blocked because external dep is missing
  - mark_complete: project is done

Output ONLY valid JSON:
{{
  "category": "research|draft|notify|delegate|mark_blocked|mark_complete",
  "step_description": "<one sentence describing this step>",
  "action": "<concrete CLI command, query, or message text>",
  "expected_outcome": "<what success looks like>",
  "blocker": "<if blocked, what's missing; otherwise empty string>",
  "next_step": "<what should follow this step>"
}}"""


def advance_project(project_id: int) -> dict:
    """Generate and log the next step for a project."""
    conn = _db()
    try:
        _ensure_tables(conn)
        proj = conn.execute(
            "SELECT * FROM kali_projects WHERE id = ?", (project_id,)
        ).fetchone()
        if not proj:
            return {"error": f"project {project_id} not found"}
        if proj["status"] in ("completed", "archived"):
            return {"error": f"project {project_id} is {proj['status']}"}

        # Get last 3 checkpoints
        cps = conn.execute("""
            SELECT step_description, outcome, blockers, next_step
            FROM kali_project_checkpoints
            WHERE project_id = ?
            ORDER BY id DESC LIMIT 3
        """, (project_id,)).fetchall()
        cp_summary = " | ".join([
            f"step: {c['step_description'][:80]} → {c['outcome'][:80] if c['outcome'] else '(no outcome)'}"
            for c in reversed(cps)
        ]) or "(none yet)"

        prompt = ADVANCE_PROMPT.format(
            title=proj["title"],
            goal=(proj["goal"] or "")[:500],
            status=proj["status"],
            checkpoints=cp_summary,
        )
        raw = _call_llm(prompt, format_json=True)
        if not raw:
            return {"error": "llm call failed"}

        try:
            plan = json.loads(raw)
        except json.JSONDecodeError as e:
            return {"error": f"invalid json from llm: {e}", "raw": raw[:200]}

        category = plan.get("category", "")
        step_desc = (plan.get("step_description") or "")[:300]
        action = (plan.get("action") or "")[:1000]
        expected = (plan.get("expected_outcome") or "")[:300]
        blocker = (plan.get("blocker") or "").strip()
        next_step = (plan.get("next_step") or "")[:300]

        # Status updates
        new_status = proj["status"]
        if category == "mark_complete":
            new_status = "completed"
            conn.execute(
                "UPDATE kali_projects SET status='completed', completed_at=CURRENT_TIMESTAMP WHERE id = ?",
                (project_id,),
            )
        elif category == "mark_blocked" or blocker:
            new_status = "blocked"
            conn.execute(
                "UPDATE kali_projects SET status='blocked', blockers=? WHERE id = ?",
                (blocker[:500], project_id),
            )
        elif proj["status"] == "planning":
            conn.execute(
                "UPDATE kali_projects SET status='active' WHERE id = ?",
                (project_id,),
            )
            new_status = "active"

        # Surface to inbox if notify or blocker
        if category == "notify" or (category == "mark_blocked" and blocker):
            msg = f"Project '{proj['title'][:60]}' needs your input: {action[:200]}"
            try:
                conn.execute("""
                    INSERT INTO kali_proactive_inbox (message, source, source_id, target_session)
                    VALUES (?, 'project_executor', ?, NULL)
                """, (msg, str(project_id)))
            except sqlite3.OperationalError:
                pass

        # Log checkpoint
        cur = conn.execute("""
            INSERT INTO kali_project_checkpoints
            (project_id, step_number, step_description, action_taken,
             outcome, blockers, next_step)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        """, (
            project_id,
            (proj["checkpoint_count"] or 0) + 1,
            step_desc,
            action,
            expected,
            blocker,
            next_step,
        ))
        conn.execute("""
            UPDATE kali_projects
            SET checkpoint_count = checkpoint_count + 1,
                last_advanced_at = CURRENT_TIMESTAMP,
                current_step = ?
            WHERE id = ?
        """, (step_desc, project_id))
        conn.commit()

        return {
            "project_id": project_id,
            "title": proj["title"],
            "category": category,
            "step": step_desc,
            "action": action,
            "blocker": blocker,
            "next_step": next_step,
            "new_status": new_status,
            "checkpoint_id": cur.lastrowid,
        }
    finally:
        conn.close()


def advance_all() -> dict:
    """Advance every active project once."""
    conn = _db()
    try:
        _ensure_tables(conn)
        # Auto-pause stale active projects
        conn.execute(f"""
            UPDATE kali_projects
            SET status='paused', paused_at=CURRENT_TIMESTAMP
            WHERE status IN ('active','planning')
              AND last_advanced_at IS NOT NULL
              AND last_advanced_at < datetime('now', '-{PAUSE_AFTER_DAYS} days')
        """)
        # Auto-archive long-paused
        conn.execute(f"""
            UPDATE kali_projects
            SET status='archived', archived_at=CURRENT_TIMESTAMP
            WHERE status='paused'
              AND paused_at < datetime('now', '-{ARCHIVE_AFTER_PAUSED_DAYS} days')
        """)
        conn.commit()

        rows = conn.execute("""
            SELECT id FROM kali_projects
            WHERE status IN ('planning','active','blocked')
            ORDER BY priority DESC, last_advanced_at ASC NULLS FIRST
            LIMIT 5
        """).fetchall()
    finally:
        conn.close()

    results = []
    for r in rows:
        out = advance_project(r["id"])
        results.append(out)
    return {"advanced": len(results), "results": results}


# ── Manual ops ─────────────────────────────────────────────────────────
def add_checkpoint(project_id: int, note: str) -> int:
    conn = _db()
    try:
        _ensure_tables(conn)
        cur = conn.execute("""
            INSERT INTO kali_project_checkpoints
            (project_id, step_description, outcome)
            VALUES (?, 'manual_note', ?)
        """, (project_id, note[:1000]))
        conn.execute("""
            UPDATE kali_projects
            SET checkpoint_count = checkpoint_count + 1,
                last_advanced_at = CURRENT_TIMESTAMP
            WHERE id = ?
        """, (project_id,))
        conn.commit()
        return cur.lastrowid
    finally:
        conn.close()


def set_status(project_id: int, new_status: str) -> bool:
    conn = _db()
    try:
        _ensure_tables(conn)
        col = {"completed": "completed_at", "paused": "paused_at",
               "archived": "archived_at"}.get(new_status)
        if col:
            conn.execute(
                f"UPDATE kali_projects SET status=?, {col}=CURRENT_TIMESTAMP WHERE id=?",
                (new_status, project_id),
            )
        else:
            conn.execute(
                "UPDATE kali_projects SET status=? WHERE id=?",
                (new_status, project_id),
            )
        conn.commit()
        return True
    finally:
        conn.close()


# ── Status / List ──────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        _ensure_tables(conn)
        counts = dict(conn.execute("""
            SELECT status, COUNT(*) AS n FROM kali_projects GROUP BY status
        """).fetchall())
        # row_factory makes counts a list of Rows; convert
        counts = {r[0]: r[1] for r in conn.execute(
            "SELECT status, COUNT(*) FROM kali_projects GROUP BY status"
        )}
        total_cps = conn.execute("SELECT COUNT(*) FROM kali_project_checkpoints").fetchone()[0]
        recent = conn.execute("""
            SELECT id, title, status, checkpoint_count, last_advanced_at
            FROM kali_projects
            WHERE status NOT IN ('archived')
            ORDER BY last_advanced_at DESC NULLS LAST
            LIMIT 8
        """).fetchall()
    finally:
        conn.close()
    return {
        "by_status": counts,
        "total_checkpoints": total_cps,
        "recent": [dict(r) for r in recent],
    }


def list_projects(include_archived: bool = False) -> list[dict]:
    conn = _db()
    try:
        _ensure_tables(conn)
        q = "SELECT * FROM kali_projects"
        if not include_archived:
            q += " WHERE status != 'archived'"
        q += " ORDER BY status, priority DESC, id"
        rows = conn.execute(q).fetchall()
    finally:
        conn.close()
    return [dict(r) for r in rows]


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali project executor — multi-day project tracker")
    p.add_argument("--status", action="store_true")
    p.add_argument("--list", action="store_true")
    p.add_argument("--include-archived", action="store_true")
    p.add_argument("--propose", action="store_true")
    p.add_argument("--advance", type=int, metavar="PROJECT_ID")
    p.add_argument("--advance-all", action="store_true")
    p.add_argument("--checkpoint", type=int, metavar="PROJECT_ID")
    p.add_argument("--note", type=str, default="")
    p.add_argument("--pause", type=int, metavar="PROJECT_ID")
    p.add_argument("--complete", type=int, metavar="PROJECT_ID")
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print("Project status:")
            for s, n in (out["by_status"] or {}).items():
                print(f"  {s:12s} {n}")
            print(f"  total checkpoints: {out['total_checkpoints']}")
            if out["recent"]:
                print("\nRecent (non-archived):")
                for r in out["recent"]:
                    print(f"  #{r['id']:3d} [{r['status']:9s}] cps={r['checkpoint_count']:3d}  {r['title'][:60]}")
        return 0

    if args.list:
        out = list_projects(include_archived=args.include_archived)
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            for r in out:
                print(f"  #{r['id']:3d} [{r['status']:9s}] cps={r['checkpoint_count']:3d}  {r['title'][:60]}")
        return 0

    if args.propose:
        ids = propose_projects()
        print(f"Created {len(ids)} new projects: {ids}")
        return 0

    if args.advance is not None:
        out = advance_project(args.advance)
        print(json.dumps(out, indent=2, default=str))
        return 0 if "error" not in out else 1

    if args.advance_all:
        out = advance_all()
        print(json.dumps(out, indent=2, default=str))
        return 0

    if args.checkpoint is not None:
        if not args.note:
            print("--note required")
            return 1
        cid = add_checkpoint(args.checkpoint, args.note)
        print(f"Checkpoint #{cid} added to project {args.checkpoint}")
        return 0

    if args.pause is not None:
        set_status(args.pause, "paused")
        print(f"Project {args.pause} → paused")
        return 0

    if args.complete is not None:
        set_status(args.complete, "completed")
        print(f"Project {args.complete} → completed")
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
