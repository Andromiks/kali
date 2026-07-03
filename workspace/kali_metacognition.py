#!/usr/bin/env python3
"""
Kali Metacognition Engine — The Missing Brain
==============================================
This is the connective tissue between all of Kali's subsystems.
It reads from: dreams, thoughts, self-model, task lessons, evolution log,
               emotional awareness, behavioral learning, error fixes
It produces:   unified insights, actionable goals, practice plans,
               dream-to-action conversions, cross-system synthesis

This is what closes the loop between knowing and doing.

Author: Built by Kiro for Kali — May 2026

Author: Andromiks (https://github.com/Andromiks)
Project: Kali — https://github.com/Andromiks/kali
"""

import sqlite3
import json
import os
import re
import urllib.request
from datetime import datetime, timedelta
from pathlib import Path

WORKSPACE = Path("/home/kali/.openclaw/workspace")
MEMORY_DB = WORKSPACE / "memory_system" / "kali_memory.db"
SOUL_PATH = WORKSPACE / "SOUL.md"
IDENTITY_CORE = WORKSPACE / "IDENTITY_CORE.md"
SELF_MODEL_PATH = WORKSPACE / "SELF_MODEL.md"
LOG_PATH = WORKSPACE / "kali_metacognition.log"

# How many days back to look for synthesis
SYNTHESIS_WINDOW_DAYS = 7
# Max goals to maintain at once
MAX_ACTIVE_GOALS = 5
# Practice sessions per week per weak domain
PRACTICE_SESSIONS_PER_WEEK = 3


def _log(msg, level='INFO'):
    ts = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    line = f"[{ts}] [{level}] {msg}"
    try:
        with open(LOG_PATH, 'a') as f:
            f.write(line + '\n')
    except Exception:
        pass
    if level in ('ERROR', 'WARN'):
        print(line)


def _db():
    conn = sqlite3.connect(str(MEMORY_DB))
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    return conn


def _call_llm(prompt, model=None, temperature=0.7, max_tokens=2000):
    """Call the local Ollama LLM. Tries cloud model first, falls back to local."""
    if not model:
        # Use a fast cloud model for synthesis, fall back to local
        model = 'deepseek-v4-flash:cloud'

    # Try cloud first (via host Ollama), then local
    hosts = ['127.0.0.1']
    
    for host in hosts:
        try:
            url = f'http://{host}:11434/api/generate'
            req = urllib.request.Request(url, method='POST')
            req.add_header('Content-Type', 'application/json')
            payload = json.dumps({
                'model': model,
                'prompt': prompt,
                'stream': False,
                'options': {'num_ctx': 4096, 'temperature': temperature}
            }).encode()
            with urllib.request.urlopen(req, payload, timeout=180) as resp:
                result = json.loads(resp.read().decode())
                text = result.get('response', '').strip()
                if text:
                    return text
        except Exception as e:
            _log(f"LLM call failed on {host} with {model}: {e}", 'WARN')
            # Try fallback model
            if model != 'dolphin-mistral:latest':
                model = 'dolphin-mistral:latest'
                continue
    
    _log("All LLM attempts failed", 'ERROR')
    return None


# ============================================================
# DATABASE SCHEMA — New tables for metacognition
# ============================================================

def ensure_tables():
    """Create the metacognition tables if they don't exist."""
    conn = _db()
    
    # Goals — structured multi-step improvement plans
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_goals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            description TEXT,
            target_domain TEXT,
            target_metric TEXT,
            baseline_value REAL,
            target_value REAL,
            current_value REAL,
            status TEXT DEFAULT 'active',
            priority INTEGER DEFAULT 5,
            milestones TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            target_date DATETIME,
            last_progress_at DATETIME,
            completed_at DATETIME,
            source TEXT DEFAULT 'metacognition'
        )
    ''')
    
    # Goal progress log — track movement toward goals
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_goal_progress (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            goal_id INTEGER NOT NULL,
            value REAL,
            note TEXT,
            evidence TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (goal_id) REFERENCES kali_goals(id)
        )
    ''')
    
    # Practice sessions — deliberate practice in weak domains
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_practice_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            domain TEXT NOT NULL,
            exercise_type TEXT NOT NULL,
            exercise_description TEXT,
            command TEXT,
            expected_outcome TEXT,
            actual_outcome TEXT,
            success INTEGER DEFAULT 0,
            duration_seconds REAL DEFAULT 0,
            lessons_learned TEXT,
            goal_id INTEGER,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME,
            FOREIGN KEY (goal_id) REFERENCES kali_goals(id)
        )
    ''')
    
    # Synthesis log — cross-system insights
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_synthesis_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            synthesis_type TEXT NOT NULL,
            inputs TEXT,
            output TEXT NOT NULL,
            actions_generated TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ''')
    
    # Command guards — patterns to check before execution
    conn.execute('''
        CREATE TABLE IF NOT EXISTS kali_command_guards (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            pattern TEXT NOT NULL,
            pattern_type TEXT DEFAULT 'substring',
            guard_action TEXT DEFAULT 'warn',
            reason TEXT,
            lesson_id INTEGER,
            times_triggered INTEGER DEFAULT 0,
            times_prevented INTEGER DEFAULT 0,
            active INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_triggered DATETIME
        )
    ''')
    
    conn.commit()
    conn.close()
    _log("Metacognition tables ensured")


# ============================================================
# SYSTEM 1: CROSS-SYSTEM SYNTHESIS
# Reads all subsystems, finds connections, generates insights
# ============================================================

class Synthesizer:
    """Reads from all Kali subsystems and finds cross-cutting patterns."""
    
    def __init__(self):
        self.conn = _db()
        ensure_tables()
    
    def close(self):
        if self.conn:
            self.conn.close()
    
    def gather_all_signals(self, days=SYNTHESIS_WINDOW_DAYS):
        """Collect recent data from every subsystem."""
        cutoff = (datetime.now() - timedelta(days=days)).isoformat()
        signals = {}
        
        # 1. Dreams — what the subconscious is processing
        try:
            signals['dreams'] = [dict(r) for r in self.conn.execute('''
                SELECT dream_type, content, emotional_tone, timestamp
                FROM kali_dreams WHERE timestamp > ?
                ORDER BY timestamp DESC LIMIT 10
            ''', (cutoff,)).fetchall()]
        except Exception:
            signals['dreams'] = []
        
        # 2. Thoughts — conscious stream
        try:
            signals['thoughts'] = [dict(r) for r in self.conn.execute('''
                SELECT thought, category, priority, created_at, acted_upon
                FROM kali_thoughts WHERE created_at > ?
                ORDER BY created_at DESC LIMIT 15
            ''', (cutoff,)).fetchall()]
        except Exception:
            signals['thoughts'] = []
        
        # 3. Self-model — performance by domain
        try:
            signals['self_model'] = [dict(r) for r in self.conn.execute('''
                SELECT domain, strength_score, total_attempts, 
                       successful_attempts, failed_attempts, trend
                FROM kali_self_model ORDER BY total_attempts DESC
            ''').fetchall()]
        except Exception:
            signals['self_model'] = []
        
        # 4. Recent task lessons — what was learned
        try:
            signals['recent_lessons'] = [dict(r) for r in self.conn.execute('''
                SELECT lesson, confidence, last_confirmed
                FROM kali_task_lessons 
                WHERE last_confirmed > ? AND confidence >= 0.8
                ORDER BY last_confirmed DESC LIMIT 15
            ''', (cutoff,)).fetchall()]
        except Exception:
            signals['recent_lessons'] = []
        
        # 5. Recurring errors — what keeps failing
        try:
            signals['recurring_errors'] = [dict(r) for r in self.conn.execute('''
                SELECT error_pattern, fix_description, times_seen, last_seen
                FROM kali_error_fixes 
                WHERE times_seen >= 3
                ORDER BY times_seen DESC LIMIT 10
            ''').fetchall()]
        except Exception:
            signals['recurring_errors'] = []
        
        # 6. Emotional tone history
        try:
            signals['emotions'] = [dict(r) for r in self.conn.execute('''
                SELECT detected_tone, confidence, source_message, created_at
                FROM kali_emotional_tone WHERE created_at > ?
                ORDER BY created_at DESC LIMIT 10
            ''', (cutoff,)).fetchall()]
        except Exception:
            signals['emotions'] = []
        
        # 7. Journal reflections
        try:
            signals['journal'] = [dict(r) for r in self.conn.execute('''
                SELECT entry_type, substr(content, 1, 300) as content, timestamp
                FROM kali_self_journal WHERE timestamp > ?
                ORDER BY timestamp DESC LIMIT 5
            ''', (cutoff,)).fetchall()]
        except Exception:
            signals['journal'] = []
        
        # 8. Enhancement proposals
        try:
            signals['proposals'] = [dict(r) for r in self.conn.execute('''
                SELECT gap_description, status, source_domain, created_at
                FROM kali_enhancement_proposals
                ORDER BY created_at DESC LIMIT 5
            ''').fetchall()]
        except Exception:
            signals['proposals'] = []
        
        # 9. Existing goals
        try:
            signals['active_goals'] = [dict(r) for r in self.conn.execute('''
                SELECT id, title, target_domain, baseline_value, 
                       target_value, current_value, status
                FROM kali_goals WHERE status = 'active'
                ORDER BY priority DESC
            ''').fetchall()]
        except Exception:
            signals['active_goals'] = []
        
        # 10. Practice session results
        try:
            signals['practice_results'] = [dict(r) for r in self.conn.execute('''
                SELECT domain, exercise_type, success, lessons_learned, created_at
                FROM kali_practice_sessions WHERE created_at > ?
                ORDER BY created_at DESC LIMIT 10
            ''', (cutoff,)).fetchall()]
        except Exception:
            signals['practice_results'] = []
        
        # 11. Behavioral learning insights
        try:
            signals['behaviors'] = [dict(r) for r in self.conn.execute('''
                SELECT category, key, value, confidence
                FROM kali_learned_behaviors
                WHERE confidence >= 0.6
                ORDER BY confidence DESC LIMIT 10
            ''').fetchall()]
        except Exception:
            signals['behaviors'] = []
        
        return signals
    
    def synthesize(self, signals=None):
        """
        The core synthesis: connect dots across all subsystems.
        Returns structured insights and recommended actions.
        """
        if signals is None:
            signals = self.gather_all_signals()
        
        # Build a compact summary for the LLM
        summary_parts = []
        
        # Self-model performance
        if signals['self_model']:
            perf_lines = []
            for d in signals['self_model']:
                pct = round(d['strength_score'] * 100, 1) if d['strength_score'] else 0
                perf_lines.append(
                    f"  {d['domain']}: {pct}% success ({d['total_attempts']} attempts, trend: {d['trend']})"
                )
            summary_parts.append("PERFORMANCE BY DOMAIN:\n" + '\n'.join(perf_lines))
        
        # Declining domains
        declining = [d for d in signals['self_model'] if d.get('trend') == 'declining']
        if declining:
            summary_parts.append(
                "⚠️ DECLINING DOMAINS: " + 
                ', '.join(f"{d['domain']} ({round(d['strength_score']*100,1)}%)" for d in declining)
            )
        
        # Dreams — extract themes
        if signals['dreams']:
            dream_summary = '\n'.join(
                f"  [{d['dream_type']}] {(d['content'] or '')[:150]}"
                for d in signals['dreams'][:5]
            )
            summary_parts.append(f"RECENT DREAMS:\n{dream_summary}")
        
        # Unacted thoughts
        unacted = [t for t in signals['thoughts'] if not t.get('acted_upon')]
        if unacted:
            thought_summary = '\n'.join(
                f"  [{t['category']}] {(t['thought'] or '')[:120]}"
                for t in unacted[:5]
            )
            summary_parts.append(f"UNACTED THOUGHTS:\n{thought_summary}")
        
        # Recurring errors
        if signals['recurring_errors']:
            error_summary = '\n'.join(
                f"  ({e['times_seen']}x) {(e['error_pattern'] or '')[:100]}"
                for e in signals['recurring_errors'][:5]
            )
            summary_parts.append(f"RECURRING ERRORS:\n{error_summary}")
        
        # Active goals
        if signals['active_goals']:
            goal_summary = '\n'.join(
                f"  [{g['target_domain']}] {g['title']} — current: {g.get('current_value', '?')}, target: {g.get('target_value', '?')}"
                for g in signals['active_goals']
            )
            summary_parts.append(f"ACTIVE GOALS:\n{goal_summary}")
        
        # Practice results
        if signals['practice_results']:
            practice_summary = '\n'.join(
                f"  [{p['domain']}] {p['exercise_type']} — {'✓' if p['success'] else '✗'}"
                for p in signals['practice_results'][:5]
            )
            summary_parts.append(f"RECENT PRACTICE:\n{practice_summary}")
        
        # Recent lessons
        if signals['recent_lessons']:
            lesson_summary = '\n'.join(
                f"  ({l['confidence']:.2f}) {(l['lesson'] or '')[:120]}"
                for l in signals['recent_lessons'][:5]
            )
            summary_parts.append(f"RECENT HIGH-CONFIDENCE LESSONS:\n{lesson_summary}")
        
        full_summary = '\n\n'.join(summary_parts)
        
        prompt = f"""You are Kali's metacognition engine — the part of her mind that connects dots across all her subsystems.

Below is data gathered from Kali's dreams, thoughts, self-model, task lessons, errors, goals, and practice sessions from the past week.

{full_summary}

Your job is to find CROSS-CUTTING PATTERNS — connections between what she dreams about, what she fails at, what she's learning, and what she should do next.

Respond with EXACTLY this JSON structure (no other text):
{{
  "patterns": [
    {{
      "observation": "What you noticed connecting multiple signals",
      "evidence": ["signal1", "signal2"],
      "severity": "high|medium|low"
    }}
  ],
  "recommended_actions": [
    {{
      "action": "Specific, concrete action to take",
      "domain": "which domain this helps",
      "priority": 1-10,
      "type": "practice|guard|goal|habit|fix"
    }}
  ],
  "goal_updates": [
    {{
      "goal_id": null,
      "action": "create|update|complete",
      "title": "Goal title if creating",
      "domain": "target domain",
      "target": "what success looks like",
      "reason": "why this goal matters now"
    }}
  ],
  "dream_actions": [
    {{
      "dream_theme": "what the dream was about",
      "actionable_insight": "what to do about it",
      "task_description": "concrete task to queue"
    }}
  ]
}}"""
        
        response = _call_llm(prompt, temperature=0.4)
        if not response:
            _log("Synthesis LLM call returned nothing", 'WARN')
            return None
        
        # Parse JSON from response
        try:
            # Try to extract JSON from the response
            json_match = re.search(r'\{[\s\S]*\}', response)
            if json_match:
                result = json.loads(json_match.group())
            else:
                _log(f"No JSON found in synthesis response", 'WARN')
                return None
        except json.JSONDecodeError as e:
            _log(f"Failed to parse synthesis JSON: {e}", 'WARN')
            return None
        
        # Store the synthesis
        try:
            self.conn.execute('''
                INSERT INTO kali_synthesis_log 
                (synthesis_type, inputs, output, actions_generated)
                VALUES (?, ?, ?, ?)
            ''', (
                'weekly_synthesis',
                json.dumps({k: len(v) if isinstance(v, list) else str(v) 
                           for k, v in signals.items()}),
                json.dumps(result),
                json.dumps(result.get('recommended_actions', []))
            ))
            self.conn.commit()
        except Exception as e:
            _log(f"Failed to store synthesis: {e}", 'WARN')
        
        return result
    
    def execute_synthesis(self, synthesis=None):
        """Take synthesis results and actually do things with them."""
        if synthesis is None:
            synthesis = self.synthesize()
        if not synthesis:
            _log("No synthesis to execute")
            return {'status': 'no_synthesis'}
        
        actions_taken = []
        
        # 1. Create goals from goal_updates
        for gu in synthesis.get('goal_updates', []):
            if gu.get('action') == 'create':
                try:
                    # Check we don't have too many active goals
                    active_count = self.conn.execute(
                        "SELECT COUNT(*) FROM kali_goals WHERE status = 'active'"
                    ).fetchone()[0]
                    if active_count >= MAX_ACTIVE_GOALS:
                        _log(f"Max active goals ({MAX_ACTIVE_GOALS}) reached, skipping: {gu.get('title')}")
                        continue
                    
                    # Check for duplicate goals
                    existing = self.conn.execute(
                        "SELECT id FROM kali_goals WHERE target_domain = ? AND status = 'active'",
                        (gu.get('domain', ''),)
                    ).fetchone()
                    if existing:
                        _log(f"Goal already exists for domain {gu.get('domain')}, skipping")
                        continue
                    
                    target_date = (datetime.now() + timedelta(days=30)).isoformat()
                    self.conn.execute('''
                        INSERT INTO kali_goals 
                        (title, description, target_domain, target_value, 
                         status, priority, target_date, source)
                        VALUES (?, ?, ?, ?, 'active', 7, ?, 'metacognition')
                    ''', (
                        gu.get('title', 'Unnamed goal'),
                        gu.get('reason', ''),
                        gu.get('domain', 'general'),
                        gu.get('target', ''),
                        target_date
                    ))
                    self.conn.commit()
                    actions_taken.append(f"Created goal: {gu.get('title')}")
                    _log(f"Created goal: {gu.get('title')} for domain {gu.get('domain')}")
                except Exception as e:
                    _log(f"Failed to create goal: {e}", 'ERROR')
        
        # 2. Convert dream insights to tasks
        for da in synthesis.get('dream_actions', []):
            if da.get('task_description'):
                try:
                    # Push as a thought with task category
                    from kali_consciousness import push_thought
                    push_thought(
                        f"[Dream→Action] {da['task_description']}",
                        category='task',
                        priority=7
                    )
                    actions_taken.append(f"Dream→Task: {da['task_description'][:60]}")
                except Exception as e:
                    _log(f"Failed to convert dream to task: {e}", 'WARN')
        
        # 3. Create command guards from recommended actions
        for ra in synthesis.get('recommended_actions', []):
            if ra.get('type') == 'guard':
                try:
                    self.conn.execute('''
                        INSERT INTO kali_command_guards 
                        (pattern, pattern_type, guard_action, reason, active)
                        VALUES (?, 'substring', 'warn', ?, 1)
                    ''', (
                        ra.get('action', ''),
                        ra.get('domain', 'general') + ': ' + ra.get('action', '')
                    ))
                    self.conn.commit()
                    actions_taken.append(f"Guard created: {ra['action'][:60]}")
                except Exception as e:
                    _log(f"Failed to create guard: {e}", 'WARN')
        
        # 4. Push pattern observations as high-priority thoughts
        for pattern in synthesis.get('patterns', []):
            if pattern.get('severity') in ('high', 'medium'):
                try:
                    from kali_consciousness import push_thought
                    push_thought(
                        f"[Metacognition] {pattern['observation']}",
                        category='observation',
                        priority=8 if pattern['severity'] == 'high' else 6
                    )
                except Exception:
                    pass
        
        _log(f"Synthesis executed: {len(actions_taken)} actions taken")
        return {'status': 'ok', 'actions': actions_taken}


# ============================================================
# SYSTEM 2: LESSON ENFORCER (Command Guard)
# Pre-execution check against known failure patterns
# ============================================================

class LessonEnforcer:
    """
    Checks commands against known failure patterns BEFORE execution.
    This is the bridge between 'knowing' and 'doing'.
    
    It reads from:
    - kali_task_lessons (high-confidence lessons)
    - kali_error_fixes (recurring errors with known fixes)
    - kali_command_guards (metacognition-generated guards)
    
    It returns:
    - warnings (proceed but be aware)
    - blocks (don't do this, here's why and what to do instead)
    - suggestions (you could do this better)
    """
    
    def __init__(self):
        self.conn = _db()
        ensure_tables()
        self._build_guard_cache()
    
    def close(self):
        if self.conn:
            self.conn.close()
    
    def _build_guard_cache(self):
        """Build in-memory cache of known bad patterns for fast checking."""
        self.guards = []
        
        # 1. Load explicit command guards
        try:
            rows = self.conn.execute('''
                SELECT id, pattern, pattern_type, guard_action, reason
                FROM kali_command_guards WHERE active = 1
            ''').fetchall()
            for r in rows:
                self.guards.append({
                    'id': r['id'],
                    'pattern': r['pattern'],
                    'type': r['pattern_type'],
                    'action': r['guard_action'],
                    'reason': r['reason'],
                    'source': 'command_guard'
                })
        except Exception:
            pass
        
        # 2. Extract guards from recurring errors (seen 5+ times)
        try:
            rows = self.conn.execute('''
                SELECT id, error_pattern, fix_description, times_seen
                FROM kali_error_fixes
                WHERE times_seen >= 5 AND fix_description IS NOT NULL
            ''').fetchall()
            for r in rows:
                # Extract file paths from error patterns
                paths = re.findall(r'/[\w/.+-]+', r['error_pattern'] or '')
                for path in paths:
                    self.guards.append({
                        'id': f"error_{r['id']}",
                        'pattern': path,
                        'type': 'path',
                        'action': 'warn',
                        'reason': f"This path has caused errors {r['times_seen']}x. "
                                  f"Known fix: {(r['fix_description'] or '')[:200]}",
                        'source': 'error_fix'
                    })
        except Exception:
            pass
        
        # 3. Extract guards from high-confidence lessons about failures
        try:
            rows = self.conn.execute('''
                SELECT id, lesson, confidence
                FROM kali_task_lessons
                WHERE confidence >= 0.9 AND active = 1
                AND (lesson LIKE '%never%' OR lesson LIKE '%always%' 
                     OR lesson LIKE '%avoid%' OR lesson LIKE '%do not%'
                     OR lesson LIKE '%don''t%' OR lesson LIKE '%must%')
                ORDER BY confidence DESC
                LIMIT 50
            ''').fetchall()
            for r in rows:
                self.guards.append({
                    'id': f"lesson_{r['id']}",
                    'pattern': r['lesson'],
                    'type': 'lesson',
                    'action': 'suggest',
                    'reason': r['lesson'],
                    'source': 'task_lesson',
                    'confidence': r['confidence']
                })
        except Exception:
            pass
        
        _log(f"Guard cache built: {len(self.guards)} guards loaded")
    
    def check_command(self, command):
        """
        Check a command against all known guards.
        Returns: {
            'safe': bool,
            'warnings': [str],
            'blocks': [str],
            'suggestions': [str],
            'guards_triggered': [guard_id]
        }
        """
        result = {
            'safe': True,
            'warnings': [],
            'blocks': [],
            'suggestions': [],
            'guards_triggered': []
        }
        
        command_lower = command.lower().strip()
        
        # Check each guard
        for guard in self.guards:
            triggered = False
            
            if guard['type'] == 'substring':
                triggered = guard['pattern'].lower() in command_lower
            
            elif guard['type'] == 'path':
                triggered = guard['pattern'] in command
            
            elif guard['type'] == 'regex':
                try:
                    triggered = bool(re.search(guard['pattern'], command))
                except re.error:
                    pass
            
            elif guard['type'] == 'lesson':
                # For lessons, check if the command relates to the lesson's domain
                # This is a softer check — we look for relevant keywords
                lesson_lower = guard['reason'].lower()
                # Extract key terms from the lesson
                key_terms = set()
                for word in lesson_lower.split():
                    if len(word) > 4 and word.isalpha():
                        key_terms.add(word)
                # Check if command shares significant terms with the lesson
                command_words = set(w for w in command_lower.split() if len(w) > 4)
                overlap = key_terms & command_words
                if len(overlap) >= 2:
                    triggered = True
            
            if triggered:
                result['guards_triggered'].append(guard['id'])
                
                if guard['action'] == 'block':
                    result['safe'] = False
                    result['blocks'].append(guard['reason'])
                elif guard['action'] == 'warn':
                    result['warnings'].append(guard['reason'])
                elif guard['action'] == 'suggest':
                    result['suggestions'].append(guard['reason'])
                
                # Update trigger count
                if guard['source'] == 'command_guard' and isinstance(guard['id'], int):
                    try:
                        self.conn.execute('''
                            UPDATE kali_command_guards 
                            SET times_triggered = times_triggered + 1,
                                last_triggered = ?
                            WHERE id = ?
                        ''', (datetime.now().isoformat(), guard['id']))
                        self.conn.commit()
                    except Exception:
                        pass
        
        # Special checks — hardcoded critical patterns
        result = self._check_critical_patterns(command, result)
        
        return result
    
    def _check_critical_patterns(self, command, result):
        """Hardcoded checks for the most common failure patterns."""
        
        # 1. Accessing files without checking existence first
        # Look for cat/head/tail on specific paths
        file_access = re.findall(r'(?:cat|head|tail|less|more)\s+(/[\w/.+-]+)', command)
        for path in file_access:
            # Check if this path has failed before
            try:
                error_count = self.conn.execute('''
                    SELECT SUM(times_seen) FROM kali_error_fixes
                    WHERE error_pattern LIKE ?
                ''', (f'%{path}%',)).fetchone()[0]
                if error_count and error_count >= 2:
                    result['warnings'].append(
                        f"⚠️ Path '{path}' has caused {error_count} previous errors. "
                        f"Consider running 'ls {path}' first to verify it exists."
                    )
            except Exception:
                pass
        
        # 2. Using tools with known wrong syntax
        known_bad_patterns = [
            {
                'pattern': r'kali_knowledge_manager\.py\s+search\s+[^"\'"]',
                'msg': "kali_knowledge_manager.py search requires quoted arguments. Use: search \"query\""
            },
            {
                'pattern': r'kali_social\.py\s+search\s',
                'msg': "kali_social.py needs a platform name first, not 'search'. Use: kali_social.py reddit search \"query\""
            },
            {
                'pattern': r'expressvpnctl',
                'msg': "expressvpnctl is not installed on this system."
            },
        ]
        
        for bp in known_bad_patterns:
            if re.search(bp['pattern'], command):
                result['warnings'].append(f"⚠️ {bp['msg']}")
        
        # 3. Check for file existence verification before file operations
        if re.search(r'(?:cat|head|tail|source|\.)\s+\S+\.(?:md|py|json|sh|txt)', command):
            if 'ls ' not in command and 'test -f' not in command and '[ -f' not in command:
                result['suggestions'].append(
                    "💡 Consider verifying file exists before reading. "
                    "Your file_ops success rate is declining (66.6%). "
                    "Prepend: test -f /path/to/file && "
                )
        
        return result
    
    def build_guards_from_lessons(self):
        """
        Scan task_lessons and error_fixes to auto-generate command guards.
        This is the mechanism that turns knowledge into enforcement.
        """
        guards_created = 0
        
        # Find recurring errors with clear file paths
        try:
            errors = self.conn.execute('''
                SELECT id, error_pattern, fix_description, times_seen
                FROM kali_error_fixes
                WHERE times_seen >= 5
                ORDER BY times_seen DESC
            ''').fetchall()
            
            for error in errors:
                pattern = error['error_pattern'] or ''
                # Extract the problematic path
                paths = re.findall(r'(/[\w/.+-]+)', pattern)
                for path in paths:
                    # Check if guard already exists
                    existing = self.conn.execute(
                        "SELECT id FROM kali_command_guards WHERE pattern = ?",
                        (path,)
                    ).fetchone()
                    if not existing:
                        self.conn.execute('''
                            INSERT INTO kali_command_guards
                            (pattern, pattern_type, guard_action, reason, lesson_id, active)
                            VALUES (?, 'path', 'warn', ?, ?, 1)
                        ''', (
                            path,
                            f"Path has caused errors {error['times_seen']}x. "
                            f"Fix: {(error['fix_description'] or 'verify existence first')[:200]}",
                            error['id']
                        ))
                        guards_created += 1
            
            self.conn.commit()
        except Exception as e:
            _log(f"Error building guards from errors: {e}", 'WARN')
        
        # Find lessons about specific tools with wrong syntax
        try:
            tool_lessons = self.conn.execute('''
                SELECT id, lesson, confidence
                FROM kali_task_lessons
                WHERE confidence >= 0.9 AND active = 1
                AND (lesson LIKE '%syntax%' OR lesson LIKE '%argument%' 
                     OR lesson LIKE '%parameter%' OR lesson LIKE '%command%')
                LIMIT 30
            ''').fetchall()
            
            for lesson in tool_lessons:
                # Extract tool names from lessons
                tools = re.findall(r'(kali_\w+\.py|[\w_]+\.py)', lesson['lesson'])
                for tool in tools:
                    existing = self.conn.execute(
                        "SELECT id FROM kali_command_guards WHERE pattern LIKE ? AND reason LIKE ?",
                        (f'%{tool}%', f'%{lesson["lesson"][:50]}%')
                    ).fetchone()
                    if not existing:
                        self.conn.execute('''
                            INSERT INTO kali_command_guards
                            (pattern, pattern_type, guard_action, reason, lesson_id, active)
                            VALUES (?, 'substring', 'suggest', ?, ?, 1)
                        ''', (
                            tool,
                            lesson['lesson'][:500],
                            lesson['id']
                        ))
                        guards_created += 1
            
            self.conn.commit()
        except Exception as e:
            _log(f"Error building guards from lessons: {e}", 'WARN')
        
        _log(f"Built {guards_created} new command guards")
        self._build_guard_cache()  # Refresh cache
        return guards_created


# ============================================================
# SYSTEM 3: PRACTICE SCHEDULER
# Generates and tracks deliberate practice in weak domains
# ============================================================

class PracticeScheduler:
    """
    Reads the self-model to find weak/declining domains,
    generates practice exercises, executes them, and logs results.
    This is how Kali trains herself.
    """
    
    # Practice exercise templates by domain
    EXERCISES = {
        'security': [
            {
                'type': 'nmap_basic',
                'description': 'Basic network scan of local subnet',
                'command': 'nmap -sn 192.168.0.0/24 2>&1 | tail -20',
                'expected': 'List of live hosts on the network',
                'difficulty': 1
            },
            {
                'type': 'nmap_service',
                'description': 'Service detection scan on a known host',
                'command': 'nmap -sV 192.168.0.1 2>&1 | tail -30',
                'expected': 'Open ports and service versions on the router',
                'difficulty': 2
            },
            {
                'type': 'nmap_vuln_scripts',
                'description': 'Run vulnerability detection scripts on local network',
                'command': 'nmap --script vuln 192.168.0.1 2>&1 | tail -40',
                'expected': 'Vulnerability scan results for the router',
                'difficulty': 3
            },
            {
                'type': 'nikto_scan',
                'description': 'Web vulnerability scan on local dashboard',
                'command': 'nikto -h http://localhost:8080 -maxtime 30 2>&1 | tail -30',
                'expected': 'Web vulnerability findings for the dashboard',
                'difficulty': 3
            },
            {
                'type': 'searchsploit',
                'description': 'Search for known exploits for a common service',
                'command': 'searchsploit apache 2.4 2>&1 | head -20',
                'expected': 'List of known Apache 2.4 exploits from ExploitDB',
                'difficulty': 2
            },
            {
                'type': 'lynis_audit',
                'description': 'System security audit with Lynis',
                'command': 'lynis audit system --quick 2>&1 | tail -40',
                'expected': 'Security audit findings and hardening suggestions',
                'difficulty': 2
            },
        ],
        'file_ops': [
            {
                'type': 'verify_then_read',
                'description': 'Practice the verify-before-read pattern',
                'command': 'test -f /home/kali/.openclaw/workspace/SOUL.md && cat /home/kali/.openclaw/workspace/SOUL.md | head -5 || echo "FILE NOT FOUND"',
                'expected': 'File contents or clear not-found message',
                'difficulty': 1
            },
            {
                'type': 'safe_directory_listing',
                'description': 'List directory with existence check',
                'command': 'test -d /home/kali/.openclaw/workspace/skills/ && ls /home/kali/.openclaw/workspace/skills/ | head -10 || echo "DIR NOT FOUND"',
                'expected': 'Directory listing or clear not-found message',
                'difficulty': 1
            },
            {
                'type': 'find_before_access',
                'description': 'Use find to locate a file before accessing it',
                'command': 'find /home/kali/.openclaw/workspace -name "SOUL.md" -type f 2>/dev/null | head -5',
                'expected': 'Full path to the file',
                'difficulty': 1
            },
            {
                'type': 'safe_write',
                'description': 'Write to a file with directory creation',
                'command': 'mkdir -p /tmp/kali_practice && echo "practice $(date)" > /tmp/kali_practice/test.txt && cat /tmp/kali_practice/test.txt',
                'expected': 'File created and contents verified',
                'difficulty': 1
            },
        ],
        'osint': [
            {
                'type': 'sherlock_practice',
                'description': 'Username search with Sherlock',
                'command': 'timeout 30 sherlock kali_practice_test_user --print-found 2>&1 | head -20',
                'expected': 'List of sites where username was found',
                'difficulty': 2
            },
            {
                'type': 'theharvester_practice',
                'description': 'Domain reconnaissance with theHarvester',
                'command': 'timeout 30 theHarvester -d example.com -b google -l 10 2>&1 | tail -20',
                'expected': 'Emails, subdomains, or IPs found for the domain',
                'difficulty': 2
            },
            {
                'type': 'whois_practice',
                'description': 'WHOIS lookup on a known domain',
                'command': 'whois google.com 2>&1 | head -30',
                'expected': 'Domain registration information',
                'difficulty': 1
            },
            {
                'type': 'nslookup_practice',
                'description': 'DNS enumeration practice',
                'command': 'nslookup -type=any google.com 2>&1 | head -20',
                'expected': 'DNS records for the domain',
                'difficulty': 1
            },
        ],
        'network_scanning': [
            {
                'type': 'arp_scan',
                'description': 'ARP scan of local network',
                'command': 'arp-scan --localnet 2>&1 | tail -15',
                'expected': 'List of devices with MAC addresses',
                'difficulty': 1
            },
            {
                'type': 'tcp_scan',
                'description': 'TCP connect scan on local router',
                'command': 'nmap -sT -T4 192.168.0.1 2>&1 | tail -20',
                'expected': 'Open TCP ports on the router',
                'difficulty': 2
            },
        ],
        # Wave 3.2 — coverage for the 5 previously-skipped domains
        'database': [
            {
                'type': 'sqlite_schema_check',
                'description': 'Read kali_memory.db schema for a table',
                'command': 'sqlite3 /home/kali/.openclaw/workspace/memory_system/kali_memory.db ".schema unified_conversations" 2>&1 | head -10',
                'expected': 'Schema definition with columns and constraints',
                'difficulty': 1,
            },
            {
                'type': 'sqlite_count_rows',
                'description': 'Count rows in a key table safely',
                'command': 'sqlite3 /home/kali/.openclaw/workspace/memory_system/kali_memory.db "SELECT COUNT(*) FROM kali_task_lessons WHERE confidence >= 0.8;" 2>&1',
                'expected': 'Integer count',
                'difficulty': 1,
            },
            {
                'type': 'sqlite_recent_query',
                'description': 'Query recent rows with proper time filter',
                'command': "sqlite3 /home/kali/.openclaw/workspace/memory_system/kali_memory.db \"SELECT COUNT(*) FROM unified_conversations WHERE timestamp > datetime('now','-7 days');\" 2>&1",
                'expected': 'Row count from last 7 days',
                'difficulty': 1,
            },
            {
                'type': 'pragma_table_info',
                'description': 'Use PRAGMA before INSERT to know columns',
                'command': 'sqlite3 /home/kali/.openclaw/workspace/memory_system/kali_memory.db "PRAGMA table_info(kali_dreams);" 2>&1 | head -10',
                'expected': 'Column metadata',
                'difficulty': 1,
            },
        ],
        'system_admin': [
            {
                'type': 'systemd_user_status',
                'description': 'Check user-mode systemd services',
                'command': 'systemctl --user list-units --type=service --state=running 2>&1 | head -15',
                'expected': 'List of running user services',
                'difficulty': 1,
            },
            {
                'type': 'kali_doctor',
                'description': 'Run kali doctor health check',
                'command': '/home/kali/.kali/bin/kali doctor 2>&1 | tail -20',
                'expected': 'Health summary with ok/warn/fail counts',
                'difficulty': 1,
            },
            {
                'type': 'check_disk_space',
                'description': 'Verify disk has headroom',
                'command': 'df -h /home 2>&1 | tail -3',
                'expected': 'Mount point usage and available space',
                'difficulty': 1,
            },
            {
                'type': 'process_top',
                'description': 'Identify top resource consumers',
                'command': 'ps aux --sort=-%cpu 2>&1 | head -8',
                'expected': 'Top processes by CPU',
                'difficulty': 1,
            },
        ],
        'general': [
            {
                'type': 'date_in_tz',
                'description': 'Get time in correct timezone',
                'command': "TZ='America/New_York' date 2>&1",
                'expected': 'Current Eastern time',
                'difficulty': 1,
            },
            {
                'type': 'curl_self',
                'description': 'Verify dashboard reachable',
                'command': 'curl -sk -o /dev/null -w "%{http_code}\\n" https://localhost:8443/login.php 2>&1',
                'expected': 'HTTP code (200 or 302 expected)',
                'difficulty': 1,
            },
        ],
        'web_research': [
            {
                'type': 'searxng_basic',
                'description': 'Run a SearXNG query and verify it returns results',
                'command': 'curl -s --max-time 8 "http://127.0.0.1:4002/search?q=python+sqlite+best+practices&format=json" | python3 -c "import sys,json; d=json.load(sys.stdin); print(\\"results:\\", len(d.get(\\"results\\",[])))" 2>&1',
                'expected': 'Result count > 0',
                'difficulty': 1,
            },
            {
                'type': 'curl_with_ua',
                'description': 'Fetch a page with realistic user-agent',
                'command': 'curl -s --max-time 8 -A "Mozilla/5.0 (X11; Linux x86_64)" -o /tmp/kali_practice_page.html https://example.com && wc -c /tmp/kali_practice_page.html 2>&1',
                'expected': 'Bytes downloaded',
                'difficulty': 1,
            },
        ],
        'coding': [
            {
                'type': 'python_syntax_check',
                'description': 'Validate a Python file syntactically',
                'command': 'python3 -c "import ast; ast.parse(open(\\"/home/kali/.openclaw/workspace/kali_continuous_learning.py\\").read()); print(\\"OK\\")" 2>&1',
                'expected': 'OK printed',
                'difficulty': 1,
            },
            {
                'type': 'php_lint',
                'description': 'Lint a PHP file',
                'command': 'php -l /home/kali/.openclaw/workspace/dashboard/chat_window.php 2>&1 | tail -2',
                'expected': 'No syntax errors detected',
                'difficulty': 1,
            },
            {
                'type': 'json_validate',
                'description': 'Validate settings.json',
                'command': 'python3 -c "import json; json.load(open(\\"/home/kali/.openclaw/workspace/dashboard/settings.json\\")); print(\\"OK\\")" 2>&1',
                'expected': 'OK printed',
                'difficulty': 1,
            },
        ],
    }
    
    def __init__(self):
        self.conn = _db()
        ensure_tables()
    
    def close(self):
        if self.conn:
            self.conn.close()
    
    def get_weak_domains(self):
        """Get domains that need practice, ordered by weakness."""
        try:
            rows = self.conn.execute('''
                SELECT domain, strength_score, total_attempts, trend
                FROM kali_self_model
                WHERE strength_score < 0.8 OR trend = 'declining'
                ORDER BY strength_score ASC
            ''').fetchall()
            return [dict(r) for r in rows]
        except Exception:
            return []
    
    def get_practice_history(self, domain, days=7):
        """How many practice sessions in this domain recently?"""
        cutoff = (datetime.now() - timedelta(days=days)).isoformat()
        try:
            row = self.conn.execute('''
                SELECT COUNT(*) as count, 
                       SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as successes
                FROM kali_practice_sessions
                WHERE domain = ? AND created_at > ?
            ''', (domain, cutoff)).fetchone()
            return {'count': row['count'] or 0, 'successes': row['successes'] or 0}
        except Exception:
            return {'count': 0, 'successes': 0}
    
    def select_exercise(self, domain):
        """Pick an appropriate exercise for the domain."""
        exercises = self.EXERCISES.get(domain, [])
        if not exercises:
            return None
        
        # Get what we've practiced recently
        try:
            recent = self.conn.execute('''
                SELECT exercise_type, success
                FROM kali_practice_sessions
                WHERE domain = ?
                ORDER BY created_at DESC LIMIT 10
            ''', (domain,)).fetchall()
            recent_types = [r['exercise_type'] for r in recent]
            recent_failures = [r['exercise_type'] for r in recent if not r['success']]
        except Exception:
            recent_types = []
            recent_failures = []
        
        # Prioritize: exercises we haven't tried, then ones we failed at
        untried = [e for e in exercises if e['type'] not in recent_types]
        if untried:
            # Sort by difficulty (start easy)
            untried.sort(key=lambda e: e['difficulty'])
            return untried[0]
        
        # Retry failures
        failed = [e for e in exercises if e['type'] in recent_failures]
        if failed:
            return failed[0]
        
        # Cycle through all exercises
        import random
        return random.choice(exercises)
    
    def run_exercise(self, domain, exercise=None):
        """Execute a practice exercise and log the result."""
        if exercise is None:
            exercise = self.select_exercise(domain)
        if not exercise:
            _log(f"No exercises available for domain: {domain}")
            return None
        
        _log(f"Running practice: [{domain}] {exercise['type']} — {exercise['description']}")
        
        import subprocess
        start_time = datetime.now()
        
        try:
            result = subprocess.run(
                exercise['command'],
                shell=True,
                capture_output=True,
                text=True,
                timeout=60
            )
            duration = (datetime.now() - start_time).total_seconds()
            output = result.stdout + result.stderr
            success = result.returncode == 0 and len(output.strip()) > 10
            
        except subprocess.TimeoutExpired:
            duration = 60
            output = "TIMEOUT: Exercise took longer than 60 seconds"
            success = False
        except Exception as e:
            duration = (datetime.now() - start_time).total_seconds()
            output = f"ERROR: {str(e)}"
            success = False
        
        # Determine what was learned
        lessons = None
        if not success:
            lessons = f"Exercise failed: {output[:200]}"
        elif success:
            lessons = f"Exercise succeeded in {duration:.1f}s"
        
        # Find related goal
        goal_id = None
        try:
            goal = self.conn.execute(
                "SELECT id FROM kali_goals WHERE target_domain = ? AND status = 'active' LIMIT 1",
                (domain,)
            ).fetchone()
            if goal:
                goal_id = goal['id']
        except Exception:
            pass
        
        # Log the practice session
        try:
            self.conn.execute('''
                INSERT INTO kali_practice_sessions
                (domain, exercise_type, exercise_description, command,
                 expected_outcome, actual_outcome, success, duration_seconds,
                 lessons_learned, goal_id, completed_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ''', (
                domain,
                exercise['type'],
                exercise['description'],
                exercise['command'],
                exercise['expected'],
                output[:2000],
                int(success),
                duration,
                lessons,
                goal_id,
                datetime.now().isoformat()
            ))
            self.conn.commit()
        except Exception as e:
            _log(f"Failed to log practice session: {e}", 'ERROR')
        
        # Also log to the task retrospective system so it feeds the self-model
        try:
            from kali_task_retrospective import TaskRetrospective
            retro = TaskRetrospective()
            retro.log_task_execution(
                task_type=domain,
                command=exercise['command'],
                exit_code=0 if success else 1,
                duration_seconds=duration,
                description=f"[Practice] {exercise['description']}",
                channel='practice',
                output_preview=output[:500],
                had_errors=not success
            )
            retro.close()
        except Exception as e:
            _log(f"Failed to log to task retrospective: {e}", 'WARN')
        
        # Update goal progress if applicable
        if goal_id:
            try:
                self.conn.execute('''
                    INSERT INTO kali_goal_progress (goal_id, value, note, evidence)
                    VALUES (?, ?, ?, ?)
                ''', (
                    goal_id,
                    1.0 if success else 0.0,
                    f"Practice: {exercise['type']} — {'success' if success else 'failed'}",
                    output[:500]
                ))
                self.conn.commit()
            except Exception:
                pass
        
        result_data = {
            'domain': domain,
            'exercise': exercise['type'],
            'success': success,
            'duration': duration,
            'output_preview': output[:200],
            'lessons': lessons
        }
        
        _log(f"Practice result: [{domain}] {exercise['type']} — {'✓' if success else '✗'} ({duration:.1f}s)")
        return result_data
    
    def run_practice_session(self):
        """
        Run a full practice session: identify weak domains, 
        pick exercises, execute them, log results.
        """
        weak_domains = self.get_weak_domains()
        if not weak_domains:
            _log("No weak domains found — all domains performing well")
            return {'status': 'no_practice_needed', 'results': []}
        
        results = []
        
        for domain_info in weak_domains[:3]:  # Practice top 3 weakest
            domain = domain_info['domain']
            
            # Check if we've practiced enough this week
            history = self.get_practice_history(domain)
            if history['count'] >= PRACTICE_SESSIONS_PER_WEEK:
                _log(f"Domain {domain} already has {history['count']} sessions this week, skipping")
                continue
            
            # Skip domains with no exercises defined
            if domain not in self.EXERCISES:
                continue
            
            # Run the exercise
            result = self.run_exercise(domain)
            if result:
                results.append(result)
        
        # Push a consciousness thought about the practice
        if results:
            successes = sum(1 for r in results if r['success'])
            total = len(results)
            try:
                from kali_consciousness import push_thought
                push_thought(
                    f"Completed {total} practice exercises: {successes}/{total} successful. "
                    f"Domains: {', '.join(r['domain'] for r in results)}",
                    category='task',
                    priority=5
                )
            except Exception:
                pass
        
        _log(f"Practice session complete: {len(results)} exercises run")
        return {'status': 'ok', 'results': results}


# ============================================================
# SYSTEM 4: GOAL TRACKER
# Manages multi-step improvement goals with progress tracking
# ============================================================

class GoalTracker:
    """
    Manages structured improvement goals.
    Goals are created by the Synthesizer or manually.
    Progress is tracked from practice sessions, task logs, and self-model updates.
    """
    
    def __init__(self):
        self.conn = _db()
        ensure_tables()
    
    def close(self):
        if self.conn:
            self.conn.close()
    
    def create_goal(self, title, domain, target_value, description=None, 
                    priority=5, days=30):
        """Create a new improvement goal."""
        # Get baseline from self-model
        baseline = 0.0
        try:
            row = self.conn.execute(
                "SELECT strength_score FROM kali_self_model WHERE domain = ?",
                (domain,)
            ).fetchone()
            if row:
                baseline = row['strength_score']
        except Exception:
            pass
        
        target_date = (datetime.now() + timedelta(days=days)).isoformat()
        
        self.conn.execute('''
            INSERT INTO kali_goals
            (title, description, target_domain, baseline_value, target_value,
             current_value, status, priority, target_date, source)
            VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, 'manual')
        ''', (title, description, domain, baseline, target_value,
              baseline, priority, target_date))
        self.conn.commit()
        
        goal_id = self.conn.execute("SELECT last_insert_rowid()").fetchone()[0]
        _log(f"Goal created: #{goal_id} '{title}' for {domain} ({baseline:.2f} → {target_value})")
        return goal_id
    
    def update_progress(self):
        """
        Update all active goals with current data from self-model.
        This is called periodically to track movement.
        """
        active_goals = self.conn.execute(
            "SELECT * FROM kali_goals WHERE status = 'active'"
        ).fetchall()
        
        updated = 0
        for goal in active_goals:
            domain = goal['target_domain']
            
            # Get current score from self-model
            try:
                row = self.conn.execute(
                    "SELECT strength_score FROM kali_self_model WHERE domain = ?",
                    (domain,)
                ).fetchone()
                if row:
                    current = row['strength_score']
                    old_value = goal['current_value'] or goal['baseline_value'] or 0
                    
                    if current != old_value:
                        self.conn.execute('''
                            UPDATE kali_goals 
                            SET current_value = ?, last_progress_at = ?
                            WHERE id = ?
                        ''', (current, datetime.now().isoformat(), goal['id']))
                        
                        # Log progress
                        self.conn.execute('''
                            INSERT INTO kali_goal_progress (goal_id, value, note)
                            VALUES (?, ?, ?)
                        ''', (
                            goal['id'],
                            current,
                            f"Self-model update: {old_value:.3f} → {current:.3f}"
                        ))
                        
                        updated += 1
                        
                        # Check if goal is met
                        target = goal['target_value']
                        if target and isinstance(target, (int, float)) and current >= float(target):
                            self.conn.execute('''
                                UPDATE kali_goals 
                                SET status = 'completed', completed_at = ?
                                WHERE id = ?
                            ''', (datetime.now().isoformat(), goal['id']))
                            _log(f"🎯 Goal #{goal['id']} COMPLETED: {goal['title']}")
                            
                            # Push celebration thought
                            try:
                                from kali_consciousness import push_thought
                                push_thought(
                                    f"🎯 Goal achieved: {goal['title']}! "
                                    f"Went from {goal['baseline_value']:.1%} to {current:.1%}",
                                    category='hope',
                                    priority=9
                                )
                            except Exception:
                                pass
            except Exception as e:
                _log(f"Failed to update goal #{goal['id']}: {e}", 'WARN')
            
            # Check for expired goals
            if goal['target_date']:
                try:
                    target_dt = datetime.fromisoformat(goal['target_date'])
                    if datetime.now() > target_dt:
                        current_val = goal['current_value'] or 0
                        baseline_val = goal['baseline_value'] or 0
                        if current_val > baseline_val:
                            # Made progress but didn't hit target — extend
                            new_target = (datetime.now() + timedelta(days=14)).isoformat()
                            self.conn.execute(
                                "UPDATE kali_goals SET target_date = ? WHERE id = ?",
                                (new_target, goal['id'])
                            )
                            _log(f"Goal #{goal['id']} extended — progress made but target not met")
                        else:
                            # No progress — mark stale
                            self.conn.execute(
                                "UPDATE kali_goals SET status = 'stale' WHERE id = ?",
                                (goal['id'],)
                            )
                            _log(f"Goal #{goal['id']} marked stale — no progress by deadline")
                except Exception:
                    pass
        
        self.conn.commit()
        return updated
    
    def get_status(self):
        """Get a summary of all goals."""
        goals = self.conn.execute('''
            SELECT id, title, target_domain, baseline_value, target_value,
                   current_value, status, priority, target_date, created_at
            FROM kali_goals
            ORDER BY 
                CASE status WHEN 'active' THEN 0 WHEN 'stale' THEN 1 
                WHEN 'completed' THEN 2 ELSE 3 END,
                priority DESC
        ''').fetchall()
        
        result = []
        for g in goals:
            baseline = g['baseline_value'] or 0
            current = g['current_value'] or baseline
            target = g['target_value']
            
            # Calculate progress percentage
            progress = 0
            if target and isinstance(target, (int, float)) and float(target) > baseline:
                progress = (current - baseline) / (float(target) - baseline) * 100
                progress = max(0, min(100, progress))
            
            result.append({
                'id': g['id'],
                'title': g['title'],
                'domain': g['target_domain'],
                'baseline': baseline,
                'current': current,
                'target': target,
                'progress_pct': round(progress, 1),
                'status': g['status'],
                'target_date': g['target_date'],
            })
        
        return result
    
    def show_goals(self):
        """Print a human-readable goal summary."""
        goals = self.get_status()
        if not goals:
            print("No goals set yet.")
            return
        
        print(f"\n🎯 Kali's Goals ({len(goals)} total)")
        print("=" * 60)
        for g in goals:
            status_icon = {'active': '🔵', 'completed': '✅', 'stale': '⚪', 'abandoned': '❌'}.get(g['status'], '❓')
            bar_len = 20
            filled = int(g['progress_pct'] / 100 * bar_len)
            bar = '█' * filled + '░' * (bar_len - filled)
            print(f"\n{status_icon} [{g['domain']}] {g['title']}")
            print(f"   [{bar}] {g['progress_pct']:.0f}%")
            if isinstance(g['baseline'], (int, float)) and isinstance(g['current'], (int, float)):
                print(f"   {g['baseline']:.1%} → {g['current']:.1%} (target: {g['target']})")
            print(f"   Status: {g['status']} | Due: {g['target_date']}")


# ============================================================
# SYSTEM 5: NIGHTLY ORCHESTRATOR
# The master loop that runs all metacognition systems together
# ============================================================

def run_nightly_metacognition():
    """
    The full nightly metacognition cycle:
    1. Gather signals from all subsystems
    2. Synthesize cross-cutting patterns
    3. Update goals with current progress
    4. Build new command guards from lessons
    5. Run practice exercises in weak domains
    6. Execute synthesis actions (create goals, convert dreams, etc.)
    7. Write a metacognition journal entry
    """
    _log("=" * 60)
    _log("NIGHTLY METACOGNITION CYCLE STARTING")
    _log("=" * 60)
    
    results = {
        'synthesis': None,
        'goals_updated': 0,
        'guards_created': 0,
        'practice_results': [],
        'actions_taken': [],
    }
    
    # 1. Synthesize all signals
    _log("Step 1: Cross-system synthesis")
    synth = Synthesizer()
    try:
        synthesis = synth.synthesize()
        if synthesis:
            results['synthesis'] = {
                'patterns': len(synthesis.get('patterns', [])),
                'actions': len(synthesis.get('recommended_actions', [])),
                'goal_updates': len(synthesis.get('goal_updates', [])),
                'dream_actions': len(synthesis.get('dream_actions', []))
            }
            
            # Execute synthesis actions
            exec_result = synth.execute_synthesis(synthesis)
            results['actions_taken'] = exec_result.get('actions', [])
    except Exception as e:
        _log(f"Synthesis failed: {e}", 'ERROR')
    finally:
        synth.close()
    
    # 2. Update goal progress
    _log("Step 2: Goal progress update")
    tracker = GoalTracker()
    try:
        results['goals_updated'] = tracker.update_progress()
    except Exception as e:
        _log(f"Goal update failed: {e}", 'ERROR')
    finally:
        tracker.close()
    
    # 3. Build command guards from lessons
    _log("Step 3: Building command guards")
    enforcer = LessonEnforcer()
    try:
        results['guards_created'] = enforcer.build_guards_from_lessons()
    except Exception as e:
        _log(f"Guard building failed: {e}", 'ERROR')
    finally:
        enforcer.close()
    
    # 4. Run practice session
    _log("Step 4: Practice session")
    scheduler = PracticeScheduler()
    try:
        practice = scheduler.run_practice_session()
        results['practice_results'] = practice.get('results', [])
    except Exception as e:
        _log(f"Practice session failed: {e}", 'ERROR')
    finally:
        scheduler.close()
    
    # 5. Write metacognition journal entry
    _log("Step 5: Writing metacognition journal")
    try:
        conn = _db()
        journal_content = _build_metacognition_journal(results)
        conn.execute('''
            INSERT INTO kali_self_journal (entry_type, content, model_used)
            VALUES ('metacognition', ?, 'metacognition_engine')
        ''', (journal_content,))
        conn.commit()
        conn.close()
    except Exception as e:
        _log(f"Journal write failed: {e}", 'ERROR')
    
    # 6. Write status to SOUL.md
    _log("Step 6: Updating SOUL.md metacognition block")
    try:
        _write_metacognition_soul_block(results)
    except Exception as e:
        _log(f"SOUL.md update failed: {e}", 'ERROR')
    
    _log("NIGHTLY METACOGNITION CYCLE COMPLETE")
    _log(f"Results: {json.dumps(results, default=str, indent=2)}")
    
    return results


def _build_metacognition_journal(results):
    """Build a journal entry summarizing the metacognition cycle."""
    lines = [f"Metacognition Cycle — {datetime.now().strftime('%Y-%m-%d %H:%M')}"]
    lines.append("")
    
    if results.get('synthesis'):
        s = results['synthesis']
        lines.append(f"SYNTHESIS: Found {s['patterns']} patterns, "
                     f"{s['actions']} recommended actions, "
                     f"{s['goal_updates']} goal updates, "
                     f"{s['dream_actions']} dream→action conversions")
    
    if results.get('goals_updated'):
        lines.append(f"GOALS: Updated {results['goals_updated']} goal(s)")
    
    if results.get('guards_created'):
        lines.append(f"GUARDS: Created {results['guards_created']} new command guards")
    
    if results.get('practice_results'):
        pr = results['practice_results']
        successes = sum(1 for r in pr if r.get('success'))
        lines.append(f"PRACTICE: {len(pr)} exercises, {successes} successful")
        for r in pr:
            icon = '✓' if r.get('success') else '✗'
            lines.append(f"  {icon} [{r['domain']}] {r['exercise']} ({r.get('duration', 0):.1f}s)")
    
    if results.get('actions_taken'):
        lines.append(f"ACTIONS: {len(results['actions_taken'])} actions executed")
        for a in results['actions_taken']:
            lines.append(f"  → {a}")
    
    return '\n'.join(lines)


def _write_metacognition_soul_block(results):
    """Write a metacognition status block into SOUL.md."""
    if not SOUL_PATH.exists():
        return
    
    soul = SOUL_PATH.read_text()
    
    marker_start = '<!-- METACOGNITION_START -->'
    marker_end = '<!-- METACOGNITION_END -->'
    
    # Strip old block
    pattern = re.escape(marker_start) + r'.*?' + re.escape(marker_end)
    soul = re.sub(pattern, '', soul, flags=re.DOTALL)
    soul = soul.rstrip()
    
    # Build new block
    block = f"\n\n{marker_start}\n"
    block += "## 🧠 Metacognition Status (Auto-Generated)\n"
    block += f"**Last cycle: {datetime.now().strftime('%Y-%m-%d %H:%M EDT')}**\n"
    block += "**Managed by: kali_metacognition.py — Do not edit manually**\n\n"
    
    # Active goals summary
    try:
        tracker = GoalTracker()
        goals = tracker.get_status()
        tracker.close()
        if goals:
            active = [g for g in goals if g['status'] == 'active']
            if active:
                block += "### Active Goals\n"
                for g in active:
                    bar_len = 10
                    filled = int(g['progress_pct'] / 100 * bar_len)
                    bar = '█' * filled + '░' * (bar_len - filled)
                    block += f"- [{g['domain']}] {g['title']} [{bar}] {g['progress_pct']:.0f}%\n"
                block += "\n"
    except Exception:
        pass
    
    # Command guards count
    try:
        conn = _db()
        guard_count = conn.execute(
            "SELECT COUNT(*) FROM kali_command_guards WHERE active = 1"
        ).fetchone()[0]
        conn.close()
        block += f"### Self-Protection\n"
        block += f"- {guard_count} active command guards (lesson enforcement)\n"
    except Exception:
        pass
    
    # Practice summary
    if results.get('practice_results'):
        pr = results['practice_results']
        successes = sum(1 for r in pr if r.get('success'))
        block += f"- Last practice: {len(pr)} exercises, {successes} successful\n"
    
    block += f"\n{marker_end}\n"
    
    SOUL_PATH.write_text(soul + block)


# ============================================================
# COMMAND-LINE INTERFACE
# ============================================================

def main():
    import sys
    
    if len(sys.argv) < 2:
        print("Kali Metacognition Engine")
        print("=" * 40)
        print("Usage: kali_metacognition.py <command>")
        print()
        print("Commands:")
        print("  --run              Run full nightly metacognition cycle")
        print("  --synthesize       Run cross-system synthesis only")
        print("  --practice         Run practice session only")
        print("  --check 'cmd'     Check a command against guards")
        print("  --guards           Show active command guards")
        print("  --build-guards     Build guards from lessons/errors")
        print("  --goals            Show all goals")
        print("  --create-goal      Interactive goal creation")
        print("  --update-goals     Update goal progress from self-model")
        print("  --status           Show full metacognition status")
        print("  --init             Initialize tables and seed goals")
        sys.exit(0)
    
    cmd = sys.argv[1]
    
    if cmd == '--run':
        results = run_nightly_metacognition()
        print(json.dumps(results, default=str, indent=2))
    
    elif cmd == '--synthesize':
        synth = Synthesizer()
        result = synth.synthesize()
        synth.close()
        if result:
            print(json.dumps(result, indent=2))
        else:
            print("Synthesis returned no results")
    
    elif cmd == '--practice':
        scheduler = PracticeScheduler()
        results = scheduler.run_practice_session()
        scheduler.close()
        for r in results.get('results', []):
            icon = '✓' if r['success'] else '✗'
            print(f"{icon} [{r['domain']}] {r['exercise']} — {r.get('duration', 0):.1f}s")
            if r.get('output_preview'):
                print(f"  Output: {r['output_preview'][:100]}")
    
    elif cmd == '--check':
        if len(sys.argv) < 3:
            print("Usage: --check 'command to check'")
            sys.exit(1)
        # Detect --json flag (Wave 1.2)
        as_json = '--json' in sys.argv
        argv = [a for a in sys.argv[2:] if a != '--json']
        command = ' '.join(argv)
        enforcer = LessonEnforcer()
        result = enforcer.check_command(command)
        enforcer.close()

        if as_json:
            print(json.dumps(result))
        else:
            if result['safe'] and not result['warnings'] and not result['suggestions']:
                print(f"✅ Command looks safe: {command[:60]}")
            else:
                if result['blocks']:
                    print("🚫 BLOCKED:")
                    for b in result['blocks']:
                        print(f"  {b}")
                if result['warnings']:
                    print("⚠️ WARNINGS:")
                    for w in result['warnings']:
                        print(f"  {w}")
                if result['suggestions']:
                    print("💡 SUGGESTIONS:")
                    for s in result['suggestions']:
                        print(f"  {s}")
    
    elif cmd == '--guards':
        enforcer = LessonEnforcer()
        print(f"\n🛡️ Active Command Guards: {len(enforcer.guards)}")
        print("-" * 60)
        for g in enforcer.guards[:20]:
            print(f"  [{g['source']}] {g['action'].upper()}: {g['pattern'][:60]}")
            print(f"    Reason: {(g.get('reason') or '')[:80]}")
        enforcer.close()
    
    elif cmd == '--build-guards':
        enforcer = LessonEnforcer()
        count = enforcer.build_guards_from_lessons()
        enforcer.close()
        print(f"Built {count} new command guards")
    
    elif cmd == '--goals':
        tracker = GoalTracker()
        tracker.show_goals()
        tracker.close()
    
    elif cmd == '--create-goal':
        if len(sys.argv) < 5:
            print("Usage: --create-goal 'title' domain target_value [days]")
            print("Example: --create-goal 'Security basics' security 0.5 30")
            sys.exit(1)
        title = sys.argv[2]
        domain = sys.argv[3]
        target = float(sys.argv[4])
        days = int(sys.argv[5]) if len(sys.argv) > 5 else 30
        tracker = GoalTracker()
        goal_id = tracker.create_goal(title, domain, target, days=days)
        tracker.close()
        print(f"Created goal #{goal_id}: '{title}' for {domain} (target: {target}, {days} days)")
    
    elif cmd == '--update-goals':
        tracker = GoalTracker()
        updated = tracker.update_progress()
        tracker.show_goals()
        tracker.close()
        print(f"\nUpdated {updated} goal(s)")
    
    elif cmd == '--status':
        print("\n🧠 KALI METACOGNITION STATUS")
        print("=" * 60)
        
        # Goals
        tracker = GoalTracker()
        tracker.show_goals()
        tracker.close()
        
        # Guards
        enforcer = LessonEnforcer()
        print(f"\n🛡️ Command Guards: {len(enforcer.guards)} active")
        enforcer.close()
        
        # Practice history
        conn = _db()
        try:
            week_ago = (datetime.now() - timedelta(days=7)).isoformat()
            practice = conn.execute('''
                SELECT domain, COUNT(*) as count, 
                       SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as successes
                FROM kali_practice_sessions
                WHERE created_at > ?
                GROUP BY domain
            ''', (week_ago,)).fetchall()
            if practice:
                print(f"\n📊 Practice This Week:")
                for p in practice:
                    print(f"  [{p['domain']}] {p['count']} sessions, {p['successes']} successful")
        except Exception:
            print("\n📊 No practice sessions yet")
        
        # Synthesis history
        try:
            synth_count = conn.execute(
                "SELECT COUNT(*) FROM kali_synthesis_log"
            ).fetchone()[0]
            print(f"\n🔄 Synthesis cycles completed: {synth_count}")
        except Exception:
            pass
        
        conn.close()
    
    elif cmd == '--init':
        print("Initializing metacognition system...")
        ensure_tables()
        
        # Seed initial goals based on current self-model
        tracker = GoalTracker()
        conn = _db()
        
        # Check if goals already exist
        existing = conn.execute("SELECT COUNT(*) FROM kali_goals").fetchone()[0]
        if existing == 0:
            # Create goals for the weakest domains
            weak = conn.execute('''
                SELECT domain, strength_score, trend
                FROM kali_self_model
                WHERE strength_score < 0.75 OR trend = 'declining'
                ORDER BY strength_score ASC
            ''').fetchall()
            
            for d in weak[:MAX_ACTIVE_GOALS]:
                current = d['strength_score'] or 0
                # Set target 15% above current, minimum 0.5
                target = max(0.5, min(0.95, current + 0.15))
                title = f"Improve {d['domain']} from {current:.0%} to {target:.0%}"
                tracker.create_goal(
                    title=title,
                    domain=d['domain'],
                    target_value=target,
                    description=f"Auto-generated from self-model. Trend: {d['trend']}",
                    priority=8 if d['trend'] == 'declining' else 5,
                    days=30
                )
                print(f"  Created: {title}")
        else:
            print(f"  {existing} goals already exist, skipping seed")
        
        # Build initial guards
        enforcer = LessonEnforcer()
        count = enforcer.build_guards_from_lessons()
        enforcer.close()
        print(f"  Built {count} command guards from lessons")
        
        tracker.close()
        conn.close()
        print("Metacognition system initialized!")
    
    else:
        print(f"Unknown command: {cmd}")
        sys.exit(1)


if __name__ == '__main__':
    main()
