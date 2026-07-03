#!/usr/bin/env python3
"""
KALI TOOL GATEWAY — Transparent execution layer
Every action Kali takes goes through here so the dashboard can see it in real-time.
This is Kali's equivalent of Kiro's tool-use protocol.

Usage:
    from kali_tool_gateway import ToolGateway
    gw = ToolGateway()
    result = gw.run_command("ls -la")
    gw.write_file("/path/to/file.py", code_content)
    gw.read_file("/path/to/file.py")
    gw.edit_file("/path/to/file.py", old_str, new_str)
"""

import json
import time
import os
import subprocess
import hashlib
import difflib
from pathlib import Path
from datetime import datetime
from typing import Optional

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
ACTION_LOG = WORKSPACE / 'kali_action_stream.jsonl'
ACTION_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'
MAX_LOG_SIZE = 5 * 1024 * 1024  # 5MB, then rotate


class ToolGateway:
    """Transparent tool-use layer for Kali. Every action is broadcast."""

    def __init__(self, source: str = 'kali'):
        self.source = source
        self._action_id = 0
        self._ensure_db_table()

    def _next_id(self) -> str:
        self._action_id += 1
        return f"{self.source}-{int(time.time())}-{self._action_id}"

    def _broadcast(self, action: dict):
        """Write action to the stream file (JSONL) and DB for the dashboard to pick up."""
        action['id'] = self._next_id()
        action['timestamp'] = datetime.now().isoformat()
        action['source'] = self.source

        # Write to JSONL stream (fast, append-only)
        try:
            self._rotate_log()
            with open(ACTION_LOG, 'a') as f:
                f.write(json.dumps(action) + '\n')
        except Exception as e:
            pass  # Never let logging break execution

        # Write to SQLite for persistence
        try:
            self._write_db(action)
        except Exception:
            pass

    def _rotate_log(self):
        """Keep the JSONL file from growing forever."""
        try:
            if ACTION_LOG.exists() and ACTION_LOG.stat().st_size > MAX_LOG_SIZE:
                lines = ACTION_LOG.read_text().strip().split('\n')
                # Keep last 500 entries
                ACTION_LOG.write_text('\n'.join(lines[-500:]) + '\n')
        except Exception:
            pass

    def _ensure_db_table(self):
        """Create the action_stream table if it doesn't exist."""
        try:
            import sqlite3
            db = sqlite3.connect(str(ACTION_DB))
            db.execute('''CREATE TABLE IF NOT EXISTS kali_action_stream (
                id TEXT PRIMARY KEY,
                timestamp TEXT NOT NULL,
                source TEXT NOT NULL,
                action_type TEXT NOT NULL,
                description TEXT,
                command TEXT,
                file_path TEXT,
                content TEXT,
                output TEXT,
                status TEXT DEFAULT 'running',
                duration_ms INTEGER,
                metadata TEXT
            )''')
            db.execute('''CREATE INDEX IF NOT EXISTS idx_action_stream_ts 
                ON kali_action_stream(timestamp DESC)''')
            db.commit()
            db.close()
        except Exception:
            pass

    def _write_db(self, action: dict):
        """Persist action to SQLite."""
        import sqlite3
        db = sqlite3.connect(str(ACTION_DB))
        db.execute(
            '''INSERT OR REPLACE INTO kali_action_stream 
               (id, timestamp, source, action_type, description, command, file_path, content, output, status, duration_ms, metadata)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)''',
            (
                action.get('id'), action.get('timestamp'), action.get('source'),
                action.get('type'), action.get('description'),
                action.get('command'), action.get('file_path'),
                action.get('content', '')[:50000],  # Cap content at 50KB
                action.get('output', '')[:50000],
                action.get('status', 'done'),
                action.get('duration_ms'),
                json.dumps(action.get('metadata', {}))
            )
        )
        db.commit()
        db.close()

    # ─── TOOL: Run Command ───────────────────────────────────────

    def run_command(self, command: str, timeout: int = 60, cwd: str = None,
                    description: str = None) -> dict:
        """Execute a shell command transparently."""
        action = {
            'type': 'command',
            'status': 'running',
            'command': command,
            'description': description or f'Running: {command[:80]}',
        }
        self._broadcast(action)

        start = time.time()
        try:
            result = subprocess.run(
                command, shell=True, capture_output=True, text=True,
                timeout=timeout, cwd=cwd or str(WORKSPACE)
            )
            duration_ms = int((time.time() - start) * 1000)
            output = result.stdout if result.returncode == 0 else result.stderr
            if len(output) > 50000:
                output = output[:50000] + '\n[...truncated at 50KB...]'

            action.update({
                'status': 'done' if result.returncode == 0 else 'error',
                'output': output,
                'exit_code': result.returncode,
                'duration_ms': duration_ms,
            })
            self._broadcast(action)
            return action

        except subprocess.TimeoutExpired:
            action.update({'status': 'timeout', 'output': f'Command timed out after {timeout}s',
                           'duration_ms': timeout * 1000})
            self._broadcast(action)
            return action
        except Exception as e:
            action.update({'status': 'error', 'output': str(e),
                           'duration_ms': int((time.time() - start) * 1000)})
            self._broadcast(action)
            return action

    # ─── TOOL: Write File ────────────────────────────────────────

    def write_file(self, file_path: str, content: str, description: str = None) -> dict:
        """Write content to a file, broadcasting the action."""
        path = Path(file_path)
        existed = path.exists()
        old_content = path.read_text() if existed else None

        action = {
            'type': 'file_write',
            'status': 'running',
            'file_path': str(path),
            'description': description or f'{"Updating" if existed else "Creating"}: {path.name}',
            'content': content[:50000],
            'metadata': {
                'is_new': not existed,
                'language': self._detect_language(path.name),
                'size_bytes': len(content.encode('utf-8')),
            }
        }

        if existed and old_content is not None:
            diff = self._make_diff(old_content, content, str(path))
            action['metadata']['diff'] = diff

        self._broadcast(action)

        start = time.time()
        try:
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(content)
            action.update({
                'status': 'done',
                'duration_ms': int((time.time() - start) * 1000),
            })
            self._broadcast(action)
            return action
        except Exception as e:
            action.update({'status': 'error', 'output': str(e),
                           'duration_ms': int((time.time() - start) * 1000)})
            self._broadcast(action)
            return action

    # ─── TOOL: Read File ─────────────────────────────────────────

    def read_file(self, file_path: str, description: str = None) -> dict:
        """Read a file, broadcasting the action."""
        path = Path(file_path)
        action = {
            'type': 'file_read',
            'status': 'running',
            'file_path': str(path),
            'description': description or f'Reading: {path.name}',
        }
        self._broadcast(action)

        start = time.time()
        try:
            content = path.read_text()
            if len(content) > 50000:
                content = content[:50000] + '\n[...truncated at 50KB...]'
            action.update({
                'status': 'done',
                'content': content,
                'duration_ms': int((time.time() - start) * 1000),
                'metadata': {
                    'language': self._detect_language(path.name),
                    'size_bytes': path.stat().st_size,
                    'lines': content.count('\n') + 1,
                }
            })
            self._broadcast(action)
            return action
        except Exception as e:
            action.update({'status': 'error', 'output': str(e),
                           'duration_ms': int((time.time() - start) * 1000)})
            self._broadcast(action)
            return action

    # ─── TOOL: Edit File (string replace) ────────────────────────

    def edit_file(self, file_path: str, old_str: str, new_str: str,
                  description: str = None) -> dict:
        """Edit a file by replacing a string, broadcasting the diff."""
        path = Path(file_path)
        action = {
            'type': 'file_edit',
            'status': 'running',
            'file_path': str(path),
            'description': description or f'Editing: {path.name}',
        }
        self._broadcast(action)

        start = time.time()
        try:
            content = path.read_text()
            if old_str not in content:
                action.update({'status': 'error', 'output': 'String not found in file'})
                self._broadcast(action)
                return action

            new_content = content.replace(old_str, new_str, 1)
            diff = self._make_diff(content, new_content, str(path))

            path.write_text(new_content)
            action.update({
                'status': 'done',
                'content': new_content[:50000],
                'duration_ms': int((time.time() - start) * 1000),
                'metadata': {
                    'diff': diff,
                    'language': self._detect_language(path.name),
                    'old_str': old_str[:500],
                    'new_str': new_str[:500],
                }
            })
            self._broadcast(action)
            return action
        except Exception as e:
            action.update({'status': 'error', 'output': str(e),
                           'duration_ms': int((time.time() - start) * 1000)})
            self._broadcast(action)
            return action

    # ─── TOOL: Delete File ───────────────────────────────────────

    def delete_file(self, file_path: str, description: str = None) -> dict:
        """Delete a file, broadcasting the action."""
        path = Path(file_path)
        action = {
            'type': 'file_delete',
            'status': 'running',
            'file_path': str(path),
            'description': description or f'Deleting: {path.name}',
        }
        self._broadcast(action)

        start = time.time()
        try:
            if path.exists():
                path.unlink()
            action.update({'status': 'done', 'duration_ms': int((time.time() - start) * 1000)})
            self._broadcast(action)
            return action
        except Exception as e:
            action.update({'status': 'error', 'output': str(e)})
            self._broadcast(action)
            return action

    # ─── TOOL: Think / Plan ──────────────────────────────────────

    def think(self, thought: str, category: str = 'planning') -> dict:
        """Broadcast a thinking/planning step (no execution)."""
        action = {
            'type': 'think',
            'status': 'done',
            'description': thought,
            'metadata': {'category': category},
        }
        self._broadcast(action)
        return action

    # ─── TOOL: Log / Status ──────────────────────────────────────

    def log(self, message: str, level: str = 'info') -> dict:
        """Broadcast a status/log message."""
        action = {
            'type': 'log',
            'status': 'done',
            'description': message,
            'metadata': {'level': level},
        }
        self._broadcast(action)
        return action

    # ─── Helpers ─────────────────────────────────────────────────

    def _detect_language(self, filename: str) -> str:
        ext_map = {
            '.py': 'python', '.js': 'javascript', '.ts': 'typescript',
            '.php': 'php', '.html': 'html', '.css': 'css', '.json': 'json',
            '.sh': 'bash', '.bash': 'bash', '.sql': 'sql', '.md': 'markdown',
            '.yaml': 'yaml', '.yml': 'yaml', '.xml': 'xml', '.rb': 'ruby',
            '.go': 'go', '.rs': 'rust', '.java': 'java', '.c': 'c',
            '.cpp': 'cpp', '.h': 'c', '.hpp': 'cpp', '.txt': 'text',
            '.conf': 'ini', '.ini': 'ini', '.toml': 'toml',
        }
        ext = Path(filename).suffix.lower()
        return ext_map.get(ext, 'text')

    def _make_diff(self, old: str, new: str, filename: str) -> str:
        old_lines = old.splitlines(keepends=True)
        new_lines = new.splitlines(keepends=True)
        diff = difflib.unified_diff(old_lines, new_lines,
                                     fromfile=f'a/{filename}', tofile=f'b/{filename}')
        return ''.join(list(diff)[:200])  # Cap diff at 200 lines
