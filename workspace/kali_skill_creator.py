#!/usr/bin/env python3
"""
KALI SKILL CREATOR — Build Skills From Experience
===================================================
Automatically creates reusable SKILL.md files from successful task
executions. Skills are stored in skills/auto/ and can be promoted
to main skills by Master.

Part of Phase 4: Self-Improvement System.

Usage:
    python3 kali_skill_creator.py --evaluate <task_id>
    python3 kali_skill_creator.py --create <task_id>
    python3 kali_skill_creator.py --list-auto
    python3 kali_skill_creator.py --promote <skill_name>
    python3 kali_skill_creator.py --delete <skill_name>
    python3 kali_skill_creator.py --stats

    # Python API
    from kali_skill_creator import SkillCreator
    sc = SkillCreator()
    sc.evaluate_for_skill(task_id=42)
    sc.create_skill(task_id=42)
"""

import json
import sqlite3
import re
import shutil
import argparse
from pathlib import Path
from datetime import datetime

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
SKILLS_DIR = WORKSPACE / 'skills'
AUTO_SKILLS_DIR = SKILLS_DIR / 'auto'


class SkillCreator:
    def __init__(self, db_path=None):
        self.db_path = db_path or MEMORY_DB
        self._conn = None
        self._ensure_tables()
        AUTO_SKILLS_DIR.mkdir(parents=True, exist_ok=True)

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
        self._db().executescript("""
            CREATE TABLE IF NOT EXISTS kali_auto_skills (
                id INTEGER PRIMARY KEY,
                skill_name TEXT NOT NULL UNIQUE,
                skill_path TEXT NOT NULL,
                description TEXT,
                source_tasks TEXT,
                commands_used TEXT,
                times_used INTEGER DEFAULT 0,
                times_updated INTEGER DEFAULT 0,
                confidence REAL DEFAULT 0.5,
                priority REAL DEFAULT 0.0,
                promoted INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_used DATETIME,
                last_updated DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_auto_skills_confidence
            ON kali_auto_skills(confidence, promoted);
        """)
        self._db().commit()

    def _get_task(self, task_id):
        return self._db().execute(
            "SELECT * FROM kali_task_log WHERE id = ?", (task_id,)
        ).fetchone()

    # ── Evaluation ───────────────────────────────────────────────────

    def evaluate_for_skill(self, task_id):
        """Check if a task should become an auto-skill. Returns True if created."""
        task = self._get_task(task_id)
        if not task:
            return False
        if task['exit_code'] != 0 and not task['had_recovery']:
            return False

        qualifies = False
        if task['commands_count'] >= 3:
            qualifies = True
        elif task['had_errors'] and task['had_recovery']:
            qualifies = True
        elif task['user_correction']:
            qualifies = True

        if not qualifies:
            return False

        similar = self.find_similar_skill(task['command'], task['description'] if task['description'] else '')
        if similar:
            self.patch_skill(similar['skill_name'], task)
            return True

        return self.create_skill(task_id)

    # ── Skill Creation ───────────────────────────────────────────────

    def create_skill(self, task_id, reason=''):
        """Generate a SKILL.md from a task via LLM and write to disk.

        Validates the generated content against Pocock format rules
        (frontmatter with name+description, 'Use when' trigger phrase,
        100-line ceiling). Non-conformant skills are still written but
        logged with their issues for the next nightly skill audit.
        """
        task = self._get_task(task_id)
        if not task:
            return False

        skill_name = self._generate_skill_name(task['command'], task['description'] if task['description'] else '')
        if self._db().execute("SELECT id FROM kali_auto_skills WHERE skill_name = ?", (skill_name,)).fetchone():
            skill_name = f"{skill_name}-{task_id}"

        prompt = self._build_creation_prompt(task, skill_name)
        content = self._call_llm(prompt)
        if not content:
            return False

        # Validate + clean the LLM output before writing to disk
        validation = self._validate_skill_md(content)
        content = validation['fixed']  # Pocock-format cleaned (no fences, etc.)
        if not validation['valid']:
            # Surface issues so we can audit later, but still write the
            # skill — Master can manually fix or the patch_skill cycle
            # can improve it on next use.
            issue_str = '; '.join(validation['issues'])
            print(f"⚠️  {skill_name}: {issue_str}", flush=True)

        skill_dir = AUTO_SKILLS_DIR / skill_name
        skill_dir.mkdir(parents=True, exist_ok=True)
        (skill_dir / 'SKILL.md').write_text(content)

        rel_path = f"skills/auto/{skill_name}/SKILL.md"
        # Pull description out of frontmatter (Pocock format) when available;
        # fall back to first heading line for backwards compat.
        description = ''
        if content.startswith('---'):
            try:
                _, fm, _ = content.split('---', 2)
                for line in fm.strip().split('\n'):
                    if line.strip().lower().startswith('description:'):
                        description = line.split(':', 1)[1].strip().lstrip('>').strip()
                        break
            except ValueError:
                pass
        if not description:
            description = content.split('\n')[0].replace('#', '').strip()[:200]

        self._db().execute("""
            INSERT INTO kali_auto_skills
            (skill_name, skill_path, description, source_tasks, commands_used, confidence)
            VALUES (?, ?, ?, ?, ?, ?)
        """, (skill_name, rel_path, description[:1024],
              json.dumps([task_id]), json.dumps([task['command'][:500]]), 0.5))
        self._db().commit()
        return True

    def _generate_skill_name(self, command, description=''):
        text = description if description else command
        words = re.findall(r'[a-zA-Z]+', text.lower())
        stop = {'the', 'a', 'an', 'is', 'in', 'on', 'at', 'to', 'for', 'of',
                'and', 'or', 'but', 'with', 'from', 'by', 'as', 'it', 'this',
                'that', 'be', 'are', 'was', 'do', 'run', 'bash', 'sh', 'sudo',
                'python3', 'python', 'php', 'exec', 'cmd'}
        meaningful = [w for w in words if w not in stop and len(w) > 2][:4]
        if not meaningful:
            meaningful = ['task', str(int(datetime.now().timestamp()) % 10000)]
        return '-'.join(meaningful)

    def _build_creation_prompt(self, task, skill_name):
        desc = task['description'] if task['description'] else 'N/A'
        output = (task['output_preview'] if task['output_preview'] else 'N/A')[:500]
        date = datetime.now().strftime('%Y-%m-%d')
        return f"""You are Kali, creating a reusable skill from a task you completed.

Task description: {desc}
Commands executed: {task['command'][:1000]}
Exit code: {task['exit_code']}
Duration: {task['duration_seconds'] or 0:.1f}s
Had errors: {'Yes' if task['had_errors'] else 'No'}
Recovered: {'Yes' if task['had_recovery'] else 'No'}
Output preview: {output}

Write a SKILL.md following this exact format. The frontmatter description
is critical — it's the only thing my agent loop sees when deciding which
skill to load. Adopted from Matt Pocock's published skill format (May 16,
2026).

```
---
name: {skill_name}
description: <one sentence: what this skill does>. Use when <specific
triggers — keywords, contexts, file types, intent>.
---

# {skill_name}
**Auto-created: {date}**
**Source: Task #{task['id']}**

## When to use
(one short paragraph — concrete trigger conditions)

## Quick start
(one minimal working example — usually a single command)

## Workflow
(numbered steps with actual commands; checklists for complex tasks)

## Notes
(gotchas, timeouts, fallbacks, prerequisites)
```

Hard rules:
- Total length under 100 lines. Split detail into a separate REFERENCE.md
  later if needed; do NOT inline long detail here.
- Description max 1024 chars. First sentence: what it does (third person).
  Second sentence: "Use when <specific triggers>". Bad example:
  "Helps with files." Good example: "Searches and reads PDF files,
  extracts text and tables. Use when working with PDF files or when
  user mentions PDFs or document extraction."
- Do NOT include time-sensitive info (specific dates, version numbers,
  paths likely to change).
- Use consistent terminology — pick one word for each concept.
- Return only the SKILL.md content, starting with the `---` frontmatter
  delimiter. No preamble, no markdown fences around the whole file."""

    # ── Output validation (Pocock format conformance) ─────────────────

    def _validate_skill_md(self, content: str) -> dict:
        """Check generated SKILL.md against the required format.

        Returns {'valid': bool, 'issues': [str], 'fixed': str}.
        Adopted from Matt Pocock's write-a-skill checklist.
        """
        issues = []
        text = content.strip()

        # Strip accidental code fences from the LLM output
        if text.startswith('```'):
            lines = text.split('\n')
            if lines[0].startswith('```'):
                lines = lines[1:]
            if lines and lines[-1].strip() == '```':
                lines = lines[:-1]
            text = '\n'.join(lines).strip()

        # 1. Frontmatter present
        if not text.startswith('---'):
            issues.append('missing YAML frontmatter (must start with ---)')
            return {'valid': False, 'issues': issues, 'fixed': text}

        try:
            _, fm, body = text.split('---', 2)
        except ValueError:
            issues.append('frontmatter not properly closed with second ---')
            return {'valid': False, 'issues': issues, 'fixed': text}

        # 2. name + description present in frontmatter
        fm_lines = fm.strip().split('\n')
        fm_dict = {}
        current_key = None
        current_val = []
        for line in fm_lines:
            if ':' in line and not line.startswith(' '):
                if current_key:
                    fm_dict[current_key] = ' '.join(current_val).strip()
                k, _, v = line.partition(':')
                current_key = k.strip()
                current_val = [v.strip().lstrip('>').strip()]
            elif current_key:
                current_val.append(line.strip())
        if current_key:
            fm_dict[current_key] = ' '.join(current_val).strip()

        if not fm_dict.get('name'):
            issues.append('frontmatter missing `name`')
        if not fm_dict.get('description'):
            issues.append('frontmatter missing `description`')

        desc = fm_dict.get('description', '')
        # 3. Description must include "Use when" trigger phrase
        if desc and 'use when' not in desc.lower():
            issues.append('description missing "Use when ..." trigger phrase')
        # 4. Description length cap (Pocock's 1024 char limit)
        if len(desc) > 1024:
            issues.append(f'description too long ({len(desc)} chars, max 1024)')

        # 5. 100-line ceiling on the SKILL.md body
        line_count = text.count('\n') + 1
        if line_count > 100:
            issues.append(f'SKILL.md exceeds 100 lines ({line_count}) — split detail into REFERENCE.md')

        return {
            'valid': len(issues) == 0,
            'issues': issues,
            'fixed': text,  # cleaned of code fences
        }

    # ── Skill Patching ───────────────────────────────────────────────

    def patch_skill(self, skill_name, task):
        """Update an existing auto-skill with new experience."""
        row = self._db().execute(
            "SELECT * FROM kali_auto_skills WHERE skill_name = ?", (skill_name,)
        ).fetchone()
        if not row:
            return False

        skill_path = WORKSPACE / row['skill_path']
        if not skill_path.exists():
            return False

        current_content = skill_path.read_text()
        prompt = f"""You are Kali, updating an existing auto-skill based on new experience.

Current skill content:
{current_content[:2000]}

New task that used a similar workflow:
Task #{task['id']}: {task['command'][:500]}
Exit code: {task['exit_code']}
Output: {(task['output_preview'] or '')[:300]}

Update the skill with any improvements or corrections.
Return the COMPLETE updated SKILL.md content.
Only change what needs changing."""

        updated = self._call_llm(prompt)
        if not updated:
            return False

        skill_path.write_text(updated)

        source_tasks = json.loads(row['source_tasks'] or '[]')
        source_tasks.append(task['id'])
        commands = json.loads(row['commands_used'] or '[]')
        if task['command'][:500] not in commands:
            commands.append(task['command'][:500])

        self._db().execute("""
            UPDATE kali_auto_skills
            SET times_updated = times_updated + 1,
                source_tasks = ?, commands_used = ?,
                confidence = MIN(confidence + 0.05, 0.95),
                priority = MIN(confidence + 0.05, 0.95) * (times_used + 1),
                last_updated = CURRENT_TIMESTAMP
            WHERE skill_name = ?
        """, (json.dumps(source_tasks), json.dumps(commands), skill_name))
        self._db().commit()
        return True

    # ── Skill Lookup & Management ────────────────────────────────────

    def find_similar_skill(self, command, description=''):
        text = f"{command} {description}".lower()
        words = set(re.findall(r'[a-zA-Z]{3,}', text))
        rows = self._db().execute("SELECT * FROM kali_auto_skills WHERE promoted = 0").fetchall()
        best_match, best_score = None, 0
        for row in rows:
            skill_words = set(re.findall(r'[a-zA-Z]{3,}',
                f"{row['skill_name']} {row['description'] or ''} {row['commands_used'] or ''}".lower()))
            if not skill_words:
                continue
            score = len(words & skill_words) / max(len(words | skill_words), 1)
            if score > 0.4 and score > best_score:
                best_score, best_match = score, row
        return best_match

    def record_skill_usage(self, skill_name):
        self._db().execute("""
            UPDATE kali_auto_skills SET times_used = times_used + 1,
                last_used = CURRENT_TIMESTAMP,
                priority = confidence * (times_used + 1)
            WHERE skill_name = ?
        """, (skill_name,))
        self._db().commit()

    def promote_skill(self, skill_name):
        row = self._db().execute("SELECT * FROM kali_auto_skills WHERE skill_name = ?", (skill_name,)).fetchone()
        if not row:
            return False
        src, dst = AUTO_SKILLS_DIR / skill_name, SKILLS_DIR / skill_name
        if not src.exists():
            return False
        if dst.exists():
            shutil.rmtree(dst)
        shutil.copytree(src, dst)
        self._db().execute("""
            UPDATE kali_auto_skills SET promoted = 1, confidence = 0.9,
                skill_path = ?, last_updated = CURRENT_TIMESTAMP
            WHERE skill_name = ?
        """, (f"skills/{skill_name}/SKILL.md", skill_name))
        self._db().commit()
        return True

    def delete_skill(self, skill_name):
        skill_dir = AUTO_SKILLS_DIR / skill_name
        if skill_dir.exists():
            shutil.rmtree(skill_dir)
        self._db().execute("DELETE FROM kali_auto_skills WHERE skill_name = ?", (skill_name,))
        self._db().commit()
        return True

    # ── LLM ──────────────────────────────────────────────────────────

    def _call_llm(self, prompt):
        try:
            from kali_model_helper import get_model
            model, host = get_model(prefer_pinned=True)
        except ImportError:
            model, host = 'glm-5.2:cloud', 'http://127.0.0.1:11434'
        try:
            import requests
            resp = requests.post(f'{host}/api/chat', json={
                'model': model,
                'messages': [{'role': 'user', 'content': prompt}],
                'stream': False,
                'options': {'num_predict': 2048, 'temperature': 0.4}
            }, timeout=120)
            if resp.status_code == 200:
                return resp.json().get('message', {}).get('content', '')
        except Exception:
            pass
        return None

    # ── Stats & Display ──────────────────────────────────────────────

    def list_auto_skills(self):
        rows = self._db().execute("SELECT * FROM kali_auto_skills ORDER BY confidence DESC").fetchall()
        if not rows:
            print("No auto-skills created yet.")
            return
        print(f"=== Kali Auto-Skills ({len(rows)}) ===")
        for r in rows:
            status = "⭐" if r['promoted'] else "🤖"
            print(f"\n{status} {r['skill_name']} (confidence: {r['confidence']:.2f})")
            print(f"   {r['description'] or 'No description'}")
            print(f"   Used: {r['times_used']}x | Updated: {r['times_updated']}x")
            print(f"   Path: {r['skill_path']}")

    def get_stats(self):
        db = self._db()
        total = db.execute("SELECT COUNT(*) as c FROM kali_auto_skills").fetchone()['c']
        promoted = db.execute("SELECT COUNT(*) as c FROM kali_auto_skills WHERE promoted = 1").fetchone()['c']
        total_used = db.execute("SELECT COALESCE(SUM(times_used), 0) as c FROM kali_auto_skills").fetchone()['c']
        total_updated = db.execute("SELECT COALESCE(SUM(times_updated), 0) as c FROM kali_auto_skills").fetchone()['c']
        return {
            'total_auto_skills': total, 'promoted': promoted,
            'total_usages': total_used, 'total_patches': total_updated
        }


# ── CLI ──────────────────────────────────────────────────────────────

def main():
    parser = argparse.ArgumentParser(description='Kali Skill Creator')
    parser.add_argument('--evaluate', type=int, metavar='TASK_ID', help='Evaluate task for skill creation')
    parser.add_argument('--create', type=int, metavar='TASK_ID', help='Force create skill from task')
    parser.add_argument('--list-auto', action='store_true', help='List auto-created skills')
    parser.add_argument('--promote', metavar='NAME', help='Promote auto-skill to main skills')
    parser.add_argument('--delete', metavar='NAME', help='Delete an auto-skill')
    parser.add_argument('--stats', action='store_true', help='Auto-skill statistics')
    args = parser.parse_args()

    sc = SkillCreator()
    try:
        if args.evaluate:
            result = sc.evaluate_for_skill(args.evaluate)
            print(f"Skill {'created/patched' if result else 'not needed'} for task #{args.evaluate}")
        elif args.create:
            result = sc.create_skill(args.create)
            print(f"Skill {'created' if result else 'creation failed'} for task #{args.create}")
        elif args.list_auto:
            sc.list_auto_skills()
        elif args.promote:
            result = sc.promote_skill(args.promote)
            print(f"Skill '{args.promote}' {'promoted' if result else 'not found'}")
        elif args.delete:
            result = sc.delete_skill(args.delete)
            print(f"Skill '{args.delete}' {'deleted' if result else 'not found'}")
        elif args.stats:
            print(json.dumps(sc.get_stats(), indent=2))
        else:
            parser.print_help()
    finally:
        sc.close()


if __name__ == '__main__':
    main()
