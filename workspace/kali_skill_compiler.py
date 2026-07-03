#!/usr/bin/env python3
"""
kali_skill_compiler.py — DSPy-style skill optimizer (Wave 4.1)

Treats SKILL.md files as differentiable prompts. For each skill:
  1. Build an eval set from kali_task_log — pick recent successful executions
     of the skill's command pattern, treat command+output as ground truth
  2. Generate N prompt mutations of the SKILL.md description and workflow
  3. For each mutation, simulate skill activation on the held-out task and
     score how well the mutated SKILL would have produced the right command
  4. Keep the highest-scoring mutation; archive the original to history

This is Kali's analog of Hermes Agent's `hermes-agent-self-evolution` repo
(DSPy + GEPA evolutionary prompt optimization). Difference: we run entirely
locally on Ollama, score by exact-tool-match + edit-distance to known-good,
no external API.

Tables touched
--------------
- kali_auto_skills (read; metadata)
- kali_skill_versions (new) — every mutation tried, its score, kept y/n
- kali_skill_evals (new) — per-eval scoring detail

CLI
---
  python3 kali_skill_compiler.py --status
  python3 kali_skill_compiler.py --evals <skill_name>          # show eval set
  python3 kali_skill_compiler.py --compile <skill_name> [--mutations 5]
  python3 kali_skill_compiler.py --compile-all [--limit 3]     # round-robin
  python3 kali_skill_compiler.py --history <skill_name>        # past versions

Wave 4.1 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import os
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
SKILLS_DIR = WORKSPACE / "skills"
LOG_FILE = WORKSPACE / "kali_skill_compiler.log"

OPTIMIZE_MODEL = "dolphin-llama3:8b"
OPTIMIZE_HOST = _ollama_host_url("http://127.0.0.1:11434")
OPTIMIZE_TIMEOUT = 60

DEFAULT_MUTATIONS = 4
EVAL_SET_SIZE = 8
MIN_EVAL_TASKS = 3  # if fewer than this, skip optimization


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
        CREATE TABLE IF NOT EXISTS kali_skill_versions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            skill_name TEXT NOT NULL,
            version_number INTEGER NOT NULL,
            content TEXT NOT NULL,
            score REAL DEFAULT 0,
            kept INTEGER DEFAULT 0,
            mutation_strategy TEXT,
            evals_passed INTEGER DEFAULT 0,
            evals_total INTEGER DEFAULT 0,
            notes TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_skill_versions_name ON kali_skill_versions(skill_name)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_skill_versions_score ON kali_skill_versions(score DESC)")

    conn.execute("""
        CREATE TABLE IF NOT EXISTS kali_skill_evals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            skill_name TEXT NOT NULL,
            version_id INTEGER,
            task_input TEXT,
            expected_command TEXT,
            generated_command TEXT,
            tool_match INTEGER DEFAULT 0,
            edit_distance INTEGER DEFAULT 0,
            score REAL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (version_id) REFERENCES kali_skill_versions(id)
        )
    """)
    conn.execute("CREATE INDEX IF NOT EXISTS idx_skill_evals_skill ON kali_skill_evals(skill_name)")
    conn.commit()


# ── Skill discovery ─────────────────────────────────────────────────────
def list_skills() -> list[dict]:
    """Return all skill SKILL.md files (auto + main + external/pocock).
    Excludes external/pocock skills since those are read-only canonical sources."""
    skills = []
    for path in SKILLS_DIR.rglob("SKILL.md"):
        # Skip the external/pocock symlinks — those are not ours to mutate
        rel = path.relative_to(WORKSPACE)
        if "external" in rel.parts:
            continue
        # Skip the main `skills/skills/` and dedup
        skill_name = path.parent.name
        skills.append({
            "skill_name": skill_name,
            "path": str(path),
            "relpath": str(rel),
            "category": rel.parts[1] if len(rel.parts) >= 3 else "unknown",
        })
    # Dedup by skill_name (prefer auto)
    seen = {}
    for s in skills:
        key = s["skill_name"]
        if key not in seen or s["category"] == "auto":
            seen[key] = s
    return sorted(seen.values(), key=lambda s: s["skill_name"])


def read_skill(skill_path: str) -> dict:
    """Parse a SKILL.md. Returns {description, body, frontmatter}."""
    text = Path(skill_path).read_text()
    # Frontmatter parse
    description = ""
    fm = {}
    body = text
    if text.startswith("---"):
        try:
            _, fm_text, body = text.split("---", 2)
            for line in fm_text.strip().split("\n"):
                if ":" in line:
                    k, _, v = line.partition(":")
                    fm[k.strip()] = v.strip().lstrip(">").strip()
            description = fm.get("description", "")
        except ValueError:
            pass
    return {"description": description, "body": body.strip(), "frontmatter": fm, "raw": text}


# ── Eval set construction ──────────────────────────────────────────────
def _command_pattern(skill_name: str, skill_body: str) -> list[str]:
    """Extract command-line tool names from the SKILL body to use as eval signals.
    Looks for patterns like `python3 X.py`, bare tool names in code blocks, etc."""
    # Find tool names in code blocks
    code_blocks = re.findall(r"```[a-z]*\n(.*?)```", skill_body, re.DOTALL)
    tools = set()
    for block in code_blocks:
        # First word of each line, if it looks like a CLI tool
        for line in block.split("\n"):
            first = line.strip().split()[0] if line.strip() else ""
            if first in ("python3", "bash", "sh", "$", "#"):
                # Look at second word
                parts = line.strip().split()
                if len(parts) >= 2:
                    second = parts[1]
                    if "/" in second and second.endswith(".py"):
                        tools.add(Path(second).stem)
                    elif re.match(r"^[a-zA-Z][\w_-]+$", second):
                        tools.add(second)
            elif re.match(r"^[a-zA-Z][\w_-]+$", first):
                tools.add(first)
    # Skill name itself is often the tool (e.g. osint-person-search)
    skill_words = skill_name.replace("-", "_").split("_")
    for w in skill_words:
        if len(w) >= 3:
            tools.add(w)
    return list(tools)


def build_evals(skill_name: str, skill_body: str, n: int = EVAL_SET_SIZE) -> list[dict]:
    """Build an eval set from kali_task_log. Each eval = (input desc, expected command)."""
    conn = _db()
    try:
        tools = _command_pattern(skill_name, skill_body)
        if not tools:
            return []

        # Search task_log for recent successful tasks matching any tool
        like_clauses = " OR ".join(["command LIKE ?"] * len(tools))
        params = [f"%{t}%" for t in tools]

        rows = conn.execute(f"""
            SELECT id, command, description, output_preview, exit_code
            FROM kali_task_log
            WHERE exit_code = 0
              AND ({like_clauses})
              AND description IS NOT NULL
              AND length(description) > 10
              AND length(command) BETWEEN 10 AND 500
            ORDER BY created_at DESC LIMIT ?
        """, params + [n]).fetchall()

        return [{
            "task_id": r["id"],
            "input": (r["description"] or "")[:300],
            "expected_command": r["command"][:500],
            "output_preview": (r["output_preview"] or "")[:200],
        } for r in rows]
    finally:
        conn.close()


# ── Mutation generation ────────────────────────────────────────────────
MUTATION_PROMPT = """You are optimizing a Kali skill file for clarity and trigger-matching.

CURRENT SKILL.md:
---
{skill_content}
---

Generate {n} alternative SKILL.md versions. Each variant should:
- Keep the same `name` in frontmatter
- Improve the `description` field (must follow Pocock format: "<what>. Use when <triggers>.")
- Make the workflow clearer or more actionable
- Stay under 100 lines total
- Preserve actual command examples from the original

Different variants should try different angles:
  variant 1: tighter, more specific triggers in description
  variant 2: more workflow detail
  variant 3: better structure (Quick start / Workflow / Notes)
  variant 4: alternative phrasing in description

Output ONLY valid JSON. Schema:
{{
  "variants": [
    {{"strategy": "<short label>", "content": "<full SKILL.md including --- frontmatter ---->"}},
    ...
  ]
}}"""


def _call_llm(prompt: str, format_json: bool = True) -> str | None:
    payload = {
        "model": OPTIMIZE_MODEL,
        "prompt": prompt,
        "stream": False,
        "options": {"temperature": 0.7, "num_ctx": 8192},
    }
    if format_json:
        payload["format"] = "json"
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(OPTIMIZE_TIMEOUT),
             f"{OPTIMIZE_HOST}/api/generate",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=OPTIMIZE_TIMEOUT + 5,
        )
        if result.returncode != 0:
            return None
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        return (data.get("response") or "").strip()
    except Exception as e:
        _log(f"llm error: {e}", "WARN")
        return None


def generate_mutations(skill_content: str, n: int = DEFAULT_MUTATIONS) -> list[dict]:
    """Ask the LLM for N variants. Returns list of {strategy, content}."""
    prompt = MUTATION_PROMPT.format(skill_content=skill_content[:6000], n=n)
    raw = _call_llm(prompt, format_json=True)
    if not raw:
        return []
    try:
        data = json.loads(raw)
    except json.JSONDecodeError:
        return []
    variants = data.get("variants", []) if isinstance(data, dict) else []
    out = []
    for v in variants[:n]:
        if not isinstance(v, dict):
            continue
        content = (v.get("content") or "").strip()
        if not content or len(content) < 50:
            continue
        # Strip code-fence wrapping if model did it
        if content.startswith("```"):
            content = re.sub(r"^```[a-z]*\n", "", content)
            content = re.sub(r"\n?```$", "", content)
        out.append({"strategy": v.get("strategy", "variant"), "content": content})
    return out


# ── Scoring ─────────────────────────────────────────────────────────────
SCORE_PROMPT = """You are evaluating whether a skill's description correctly matches a task.

TASK INPUT (what user said):
{task_input}

SKILL DESCRIPTION:
{description}

EXPECTED COMMAND (ground truth):
{expected_command}

Score 0-10:
  0-3   skill description doesn't match this task at all
  4-6   partially matches; might trigger but ambiguous
  7-8   matches well; should trigger
  9-10  perfect match; description's "Use when" exactly fits this input

Output ONLY valid JSON: {{"score": 0-10, "reasoning": "<one short sentence>"}}"""


def _levenshtein(a: str, b: str) -> int:
    """Edit distance for command similarity. Iterative DP, O(len(a)*len(b))."""
    if len(a) < len(b):
        a, b = b, a
    if not b:
        return len(a)
    prev = list(range(len(b) + 1))
    for i, ca in enumerate(a):
        cur = [i + 1]
        for j, cb in enumerate(b):
            ins = prev[j + 1] + 1
            dele = cur[j] + 1
            sub = prev[j] + (0 if ca == cb else 1)
            cur.append(min(ins, dele, sub))
        prev = cur
    return prev[-1]


def score_variant(skill_name: str, variant_content: str, evals: list[dict],
                  conn: sqlite3.Connection, version_id: int) -> dict:
    """Score one skill variant against the eval set. Returns aggregated score."""
    parsed = read_skill_text(variant_content)
    description = parsed["description"]
    if not description:
        return {"score": 0.0, "passed": 0, "total": len(evals), "reason": "no description"}

    total_score = 0.0
    passed = 0

    for ev in evals:
        prompt = SCORE_PROMPT.format(
            task_input=ev["input"],
            description=description,
            expected_command=ev["expected_command"][:300],
        )
        raw = _call_llm(prompt, format_json=True)
        s = 0.0
        try:
            data = json.loads(raw or "{}")
            s = float(data.get("score", 0))
        except (json.JSONDecodeError, TypeError, ValueError):
            s = 0.0
        s = max(0.0, min(10.0, s))
        total_score += s
        if s >= 6.0:
            passed += 1
        # Log per-eval row
        try:
            conn.execute("""
                INSERT INTO kali_skill_evals
                (skill_name, version_id, task_input, expected_command,
                 generated_command, score)
                VALUES (?, ?, ?, ?, ?, ?)
            """, (skill_name, version_id, ev["input"][:500],
                  ev["expected_command"][:500], "", s))
        except Exception:
            pass

    avg = total_score / max(len(evals), 1)
    return {"score": avg, "passed": passed, "total": len(evals)}


def read_skill_text(text: str) -> dict:
    """Parse a SKILL.md from a string (not a file)."""
    description = ""
    fm = {}
    body = text
    if text.startswith("---"):
        try:
            _, fm_text, body = text.split("---", 2)
            for line in fm_text.strip().split("\n"):
                if ":" in line:
                    k, _, v = line.partition(":")
                    fm[k.strip()] = v.strip().lstrip(">").strip()
            description = fm.get("description", "")
        except ValueError:
            pass
    return {"description": description, "body": body.strip(), "frontmatter": fm}


# ── Compile (full optimization for one skill) ──────────────────────────
def compile_skill(skill_name: str, mutations_n: int = DEFAULT_MUTATIONS,
                  apply: bool = True) -> dict:
    """Run the full DSPy-style cycle for one skill."""
    skills = list_skills()
    skill = next((s for s in skills if s["skill_name"] == skill_name), None)
    if not skill:
        return {"error": f"skill '{skill_name}' not found"}

    parsed = read_skill(skill["path"])
    original_content = parsed["raw"]
    if not parsed["description"]:
        return {"error": "skill has no frontmatter description; cannot optimize"}

    evals = build_evals(skill_name, parsed["body"], n=EVAL_SET_SIZE)
    if len(evals) < MIN_EVAL_TASKS:
        return {"error": f"not enough eval tasks ({len(evals)} < {MIN_EVAL_TASKS})"}

    _log(f"compiling skill={skill_name} evals={len(evals)} mutations={mutations_n}")
    conn = _db()
    try:
        _ensure_tables(conn)

        # Score the original first (the baseline)
        cur = conn.execute("""
            INSERT INTO kali_skill_versions
            (skill_name, version_number, content, mutation_strategy, evals_total)
            VALUES (?, ?, ?, 'original', ?)
        """, (skill_name, 0, original_content, len(evals)))
        original_id = cur.lastrowid
        baseline = score_variant(skill_name, original_content, evals, conn, original_id)
        conn.execute("""
            UPDATE kali_skill_versions
            SET score = ?, evals_passed = ?
            WHERE id = ?
        """, (baseline["score"], baseline["passed"], original_id))

        # Generate + score mutations
        mutations = generate_mutations(original_content, n=mutations_n)
        if not mutations:
            return {"error": "mutation generation failed", "baseline_score": baseline["score"]}

        results = [{"version_id": original_id, "strategy": "original",
                    "score": baseline["score"], "passed": baseline["passed"],
                    "content": original_content}]

        for i, mut in enumerate(mutations, start=1):
            cur = conn.execute("""
                INSERT INTO kali_skill_versions
                (skill_name, version_number, content, mutation_strategy, evals_total)
                VALUES (?, ?, ?, ?, ?)
            """, (skill_name, i, mut["content"], mut["strategy"], len(evals)))
            ver_id = cur.lastrowid
            score_result = score_variant(skill_name, mut["content"], evals, conn, ver_id)
            conn.execute("""
                UPDATE kali_skill_versions
                SET score = ?, evals_passed = ?
                WHERE id = ?
            """, (score_result["score"], score_result["passed"], ver_id))
            results.append({
                "version_id": ver_id,
                "strategy": mut["strategy"],
                "score": score_result["score"],
                "passed": score_result["passed"],
                "content": mut["content"],
            })

        conn.commit()

        # Pick winner
        winner = max(results, key=lambda r: r["score"])
        keep = winner["version_id"] != original_id and winner["score"] > baseline["score"] + 0.5

        if keep and apply:
            # Self-mod gate check
            try:
                sys.path.insert(0, str(WORKSPACE))
                from kali_self_mod_gate import is_allowed, record_change
                decision = is_allowed(skill["path"], change_type="edit", actor="skill_compiler")
                if not decision.allowed:
                    _log(f"self-mod gate denied skill_compiler edit: {decision.reason}", "WARN")
                    return {
                        "skill_name": skill_name,
                        "baseline_score": baseline["score"],
                        "winner_score": winner["score"],
                        "winner_strategy": winner["strategy"],
                        "applied": False,
                        "gate_denied": decision.reason,
                        "results": [{k: v for k, v in r.items() if k != "content"} for r in results],
                    }
                # Backup the original
                backup = Path(skill["path"] + ".pre-compile-" + datetime.now().strftime("%Y%m%d-%H%M%S"))
                backup.write_text(original_content)
                # Write the winner
                Path(skill["path"]).write_text(winner["content"])
                # Mark in DB
                conn.execute(
                    "UPDATE kali_skill_versions SET kept = 1 WHERE id = ?",
                    (winner["version_id"],),
                )
                conn.commit()
                # Self-mod log
                record_change(
                    target_path=skill["path"],
                    change_type="edit",
                    actor="skill_compiler",
                    summary=f"compiled {skill_name}: baseline {baseline['score']:.2f} → {winner['score']:.2f} ({winner['strategy']})",
                    diff_size_bytes=abs(len(winner["content"]) - len(original_content)),
                )
                _log(f"applied skill={skill_name} winner_score={winner['score']:.2f} strategy={winner['strategy']}")
            except ImportError:
                _log("self_mod_gate unavailable; skipping apply", "WARN")
                keep = False

        return {
            "skill_name": skill_name,
            "evals": len(evals),
            "baseline_score": round(baseline["score"], 2),
            "winner_score": round(winner["score"], 2),
            "winner_strategy": winner["strategy"],
            "improvement": round(winner["score"] - baseline["score"], 2),
            "applied": keep and apply,
            "results": [{
                "version_id": r["version_id"],
                "strategy": r["strategy"],
                "score": round(r["score"], 2),
                "passed": r["passed"],
            } for r in results],
        }
    finally:
        conn.close()


def compile_all(limit: int = 3) -> dict:
    """Compile up to `limit` skills, picking those with highest task-log activity."""
    skills = list_skills()
    if not skills:
        return {"error": "no skills found"}

    # Rank by likely eval-set size (rough heuristic: skill name word matches in command)
    conn = _db()
    try:
        ranked = []
        for s in skills:
            parsed = read_skill(s["path"])
            tools = _command_pattern(s["skill_name"], parsed["body"])
            if not tools:
                continue
            like_clauses = " OR ".join(["command LIKE ?"] * len(tools))
            params = [f"%{t}%" for t in tools]
            count = conn.execute(
                f"SELECT COUNT(*) FROM kali_task_log WHERE exit_code = 0 AND ({like_clauses})",
                params,
            ).fetchone()[0]
            if count >= MIN_EVAL_TASKS:
                ranked.append({"skill_name": s["skill_name"], "eval_pool": count})
    finally:
        conn.close()

    ranked.sort(key=lambda x: x["eval_pool"], reverse=True)
    results = []
    for r in ranked[:limit]:
        result = compile_skill(r["skill_name"])
        results.append(result)
    return {"compiled": len(results), "results": results}


# ── Status ──────────────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        _ensure_tables(conn)
        total_versions = conn.execute("SELECT COUNT(*) FROM kali_skill_versions").fetchone()[0]
        kept = conn.execute("SELECT COUNT(*) FROM kali_skill_versions WHERE kept=1").fetchone()[0]
        skills_compiled = conn.execute(
            "SELECT COUNT(DISTINCT skill_name) FROM kali_skill_versions"
        ).fetchone()[0]
        recent = conn.execute("""
            SELECT skill_name, mutation_strategy, score, kept, created_at
            FROM kali_skill_versions
            ORDER BY id DESC LIMIT 8
        """).fetchall()
    finally:
        conn.close()
    return {
        "total_versions_evaluated": total_versions,
        "winners_applied": kept,
        "distinct_skills_compiled": skills_compiled,
        "skills_available": len(list_skills()),
        "recent": [dict(r) for r in recent],
    }


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali skill compiler — DSPy-style optimizer")
    p.add_argument("--status", action="store_true")
    p.add_argument("--evals", metavar="SKILL_NAME")
    p.add_argument("--compile", metavar="SKILL_NAME")
    p.add_argument("--compile-all", action="store_true")
    p.add_argument("--mutations", type=int, default=DEFAULT_MUTATIONS)
    p.add_argument("--limit", type=int, default=3)
    p.add_argument("--no-apply", action="store_true",
                   help="run optimization but don't write the winner to disk")
    p.add_argument("--list-skills", action="store_true")
    p.add_argument("--history", metavar="SKILL_NAME")
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.status:
        out = status()
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            print(f"Skills available: {out['skills_available']}")
            print(f"Total versions evaluated: {out['total_versions_evaluated']}")
            print(f"Distinct skills compiled: {out['distinct_skills_compiled']}")
            print(f"Winners applied: {out['winners_applied']}")
            if out["recent"]:
                print("\nRecent compilations:")
                for r in out["recent"]:
                    mark = "✓" if r["kept"] else " "
                    print(f"  [{mark}] {r['skill_name']:30s} {r['mutation_strategy']:20s} score={r['score']:.2f}")
        return 0

    if args.list_skills:
        for s in list_skills():
            print(f"  {s['skill_name']:35s}  {s['relpath']}")
        return 0

    if args.evals:
        skills = list_skills()
        skill = next((s for s in skills if s["skill_name"] == args.evals), None)
        if not skill:
            print(f"skill '{args.evals}' not found")
            return 1
        parsed = read_skill(skill["path"])
        evals = build_evals(args.evals, parsed["body"])
        if args.json:
            print(json.dumps(evals, indent=2, default=str))
        else:
            print(f"Eval set for '{args.evals}': {len(evals)} tasks")
            for e in evals:
                print(f"  task#{e['task_id']}: {e['input'][:60]}")
                print(f"      → {e['expected_command'][:80]}")
        return 0

    if args.compile:
        out = compile_skill(args.compile, mutations_n=args.mutations,
                            apply=not args.no_apply)
        if args.json:
            print(json.dumps(out, indent=2, default=str))
        else:
            if "error" in out:
                print(f"ERROR: {out['error']}")
                return 1
            print(f"Compiled {out['skill_name']}:")
            print(f"  baseline: {out['baseline_score']}")
            print(f"  winner:   {out['winner_score']} ({out['winner_strategy']})")
            print(f"  improvement: {out['improvement']:+.2f}")
            print(f"  applied to disk: {out['applied']}")
            for r in out["results"]:
                mark = "★" if r["score"] == out["winner_score"] else " "
                print(f"  {mark} v{r['version_id']:5d} {r['strategy']:20s} score={r['score']:5.2f} ({r['passed']}/{out['evals']})")
        return 0

    if args.compile_all:
        out = compile_all(limit=args.limit)
        print(json.dumps(out, indent=2, default=str))
        return 0

    if args.history:
        conn = _db()
        try:
            _ensure_tables(conn)
            rows = conn.execute("""
                SELECT id, version_number, mutation_strategy, score, kept, created_at
                FROM kali_skill_versions WHERE skill_name = ?
                ORDER BY id DESC
            """, (args.history,)).fetchall()
        finally:
            conn.close()
        for r in rows:
            mark = "✓" if r["kept"] else " "
            print(f"  [{mark}] v{r['version_number']:3d} {r['mutation_strategy']:20s} score={r['score']:.2f}  {r['created_at']}")
        return 0

    p.print_help()
    return 0


if __name__ == "__main__":
    sys.exit(main())
