#!/usr/bin/env python3
"""
kali_sessions.py — Native session manager for Kali.

Purpose: Replace 'openclaw sessions list/send/history' with native Python.
         Reads and writes OpenClaw-compatible JSONL files + sessions.json
         index, so the existing unified_memory_sync.py keeps working
         through the transition.

Storage:
  Sessions index: ~/.openclaw/agents/main/sessions/sessions.json
  Session files:  ~/.openclaw/agents/main/sessions/<session-id>.jsonl

In Week 6 we'll flip storage to ~/.kali/... by changing kali_paths.

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 4 (started Day 6)
"""

import argparse
import hashlib
import json
import os
import sys
import time
import uuid
from pathlib import Path
from typing import Any, Iterator, Optional

# Add core to path
sys.path.insert(0, str(Path(__file__).parent))
from kali_paths import KALI_ROOT  # noqa: E402

# ----------------------------------------------------------------------
# Paths
# ----------------------------------------------------------------------

AGENTS_DIR = KALI_ROOT / 'agents' / 'main'
SESSIONS_DIR = AGENTS_DIR / 'sessions'
SESSIONS_INDEX = SESSIONS_DIR / 'sessions.json'

# ----------------------------------------------------------------------
# Helpers
# ----------------------------------------------------------------------

def _now_iso() -> str:
    """ISO 8601 timestamp with millisecond precision, Z-terminated."""
    t = time.time()
    ms = int((t - int(t)) * 1000)
    return time.strftime('%Y-%m-%dT%H:%M:%S', time.gmtime(t)) + f'.{ms:03d}Z'


def _new_event_id() -> str:
    """Short event id matching OpenClaw's format (8 hex chars)."""
    return uuid.uuid4().hex[:8]


def _new_session_id() -> str:
    """Session id: UUID or session_<hex> — OpenClaw uses both forms."""
    return str(uuid.uuid4())


def _session_file(session_id: str) -> Path:
    return SESSIONS_DIR / f'{session_id}.jsonl'


# ----------------------------------------------------------------------
# Reading
# ----------------------------------------------------------------------

def list_sessions(include_empty: bool = True) -> list[dict]:
    """
    Return list of all sessions, enriched with last-message info.
    Matches the shape OpenClaw's 'sessions list --json' returns.
    """
    if not SESSIONS_DIR.exists():
        return []

    sessions = []
    for jsonl_path in sorted(SESSIONS_DIR.glob('*.jsonl')):
        session_id = jsonl_path.stem
        session_meta = _read_session_header(jsonl_path)
        last_msg = _read_last_message(jsonl_path)

        if not include_empty and last_msg is None:
            continue

        sessions.append({
            'id': session_id,
            'key': session_id,  # OpenClaw uses both 'id' and 'key'
            'path': str(jsonl_path),
            'created_at': session_meta.get('timestamp'),
            'cwd': session_meta.get('cwd'),
            'version': session_meta.get('version'),
            'last_message_at': last_msg['timestamp'] if last_msg else None,
            'last_message_role': last_msg['role'] if last_msg else None,
            'last_message_preview': last_msg['preview'] if last_msg else None,
            'size_bytes': jsonl_path.stat().st_size,
        })

    # Sort by last activity, most recent first
    sessions.sort(
        key=lambda s: s.get('last_message_at') or s.get('created_at') or '',
        reverse=True,
    )
    return sessions


def get_session(session_id: str) -> Optional[dict]:
    """Get metadata for a single session."""
    path = _session_file(session_id)
    if not path.exists():
        return None
    header = _read_session_header(path)
    last = _read_last_message(path)
    count = _count_events(path, event_type='message')
    return {
        'id': session_id,
        'path': str(path),
        'created_at': header.get('timestamp'),
        'cwd': header.get('cwd'),
        'version': header.get('version'),
        'message_count': count,
        'last_message_at': last['timestamp'] if last else None,
        'last_message_role': last['role'] if last else None,
        'last_message_preview': last['preview'] if last else None,
        'size_bytes': path.stat().st_size,
    }


def history(session_id: str, limit: int = 50,
            include_thinking: bool = False) -> list[dict]:
    """
    Return the last N messages from a session.

    Each item: {'id', 'role', 'content', 'timestamp'}
    """
    path = _session_file(session_id)
    if not path.exists():
        return []

    messages = []
    for event in _iter_events(path):
        if event.get('type') != 'message':
            continue
        msg = event.get('message', {})
        role = msg.get('role', '')
        content = _extract_text(msg, include_thinking=include_thinking)
        if not content and role != 'tool':
            continue
        messages.append({
            'id': event.get('id'),
            'role': role,
            'content': content,
            'timestamp': event.get('timestamp'),
        })

    # Return last N
    return messages[-limit:] if limit else messages


def iter_events(session_id: str) -> Iterator[dict]:
    """Iterate all events in a session (streaming)."""
    path = _session_file(session_id)
    if not path.exists():
        return
    yield from _iter_events(path)


# ----------------------------------------------------------------------
# Writing
# ----------------------------------------------------------------------

def create_session(session_id: Optional[str] = None,
                   cwd: Optional[str] = None,
                   version: int = 3) -> str:
    """
    Create a new session file with a header event. Returns the session id.
    """
    SESSIONS_DIR.mkdir(parents=True, exist_ok=True)

    if session_id is None:
        session_id = _new_session_id()

    path = _session_file(session_id)
    if path.exists():
        raise FileExistsError(f'Session already exists: {session_id}')

    header = {
        'type': 'session',
        'version': version,
        'id': session_id,
        'timestamp': _now_iso(),
        'cwd': cwd or str(KALI_ROOT / 'workspace'),
    }

    with path.open('w') as f:
        f.write(json.dumps(header) + '\n')

    _update_index(session_id)
    return session_id


def append_message(session_id: str, role: str, content: str,
                   parent_id: Optional[str] = None,
                   create_if_missing: bool = True) -> str:
    """
    Append a message to a session. Returns the event id.

    role: 'user', 'assistant', 'system', 'tool'
    content: the text content
    """
    path = _session_file(session_id)
    if not path.exists():
        if not create_if_missing:
            raise FileNotFoundError(f'Session does not exist: {session_id}')
        create_session(session_id=session_id)

    event_id = _new_event_id()
    event = {
        'type': 'message',
        'id': event_id,
        'timestamp': _now_iso(),
        'message': {
            'role': role,
            'content': [
                {'type': 'text', 'text': content},
            ],
        },
    }
    if parent_id:
        event['parentId'] = parent_id

    with path.open('a') as f:
        f.write(json.dumps(event) + '\n')

    _update_index(session_id)
    return event_id


def append_event(session_id: str, event: dict) -> None:
    """
    Append an arbitrary event (for tool calls, model changes, etc.).
    Caller is responsible for event shape.
    """
    path = _session_file(session_id)
    if not path.exists():
        raise FileNotFoundError(f'Session does not exist: {session_id}')
    with path.open('a') as f:
        f.write(json.dumps(event) + '\n')


def delete_session(session_id: str, archive: bool = True) -> bool:
    """
    Delete a session file. If archive=True, move to ~/.kali/archive/sessions/
    instead of deleting.
    """
    path = _session_file(session_id)
    if not path.exists():
        return False

    if archive:
        from kali_paths import ARCHIVE_DIR
        archive_dir = ARCHIVE_DIR / 'sessions'
        archive_dir.mkdir(parents=True, exist_ok=True)
        archived = archive_dir / f'{session_id}.jsonl.deleted.{int(time.time())}'
        path.rename(archived)
    else:
        path.unlink()

    _remove_from_index(session_id)
    return True


# ----------------------------------------------------------------------
# Internal helpers
# ----------------------------------------------------------------------

def _iter_events(path: Path) -> Iterator[dict]:
    """Yield events from a JSONL file, skipping malformed lines."""
    with path.open('r') as f:
        for line in f:
            line = line.strip()
            if not line:
                continue
            try:
                yield json.loads(line)
            except json.JSONDecodeError:
                continue


def _read_session_header(path: Path) -> dict:
    """Read the first event (session header) or return empty dict."""
    for event in _iter_events(path):
        if event.get('type') == 'session':
            return event
        # If the first non-session event appears, stop looking
        return {}
    return {}


def _count_events(path: Path, event_type: Optional[str] = None) -> int:
    count = 0
    for event in _iter_events(path):
        if event_type is None or event.get('type') == event_type:
            count += 1
    return count


def _read_last_message(path: Path) -> Optional[dict]:
    """Tail the file to find the last message event efficiently."""
    last = None
    for event in _iter_events(path):
        if event.get('type') == 'message':
            last = event
    if not last:
        return None

    msg = last.get('message', {})
    role = msg.get('role', '')
    content = _extract_text(msg)
    return {
        'id': last.get('id'),
        'role': role,
        'timestamp': last.get('timestamp'),
        'preview': (content[:200] + '...') if len(content) > 200 else content,
    }


def _extract_text(msg: dict, include_thinking: bool = False) -> str:
    """Extract readable text from a message's content blocks."""
    content = msg.get('content', [])
    if isinstance(content, str):
        return content
    texts = []
    for part in content if isinstance(content, list) else []:
        if isinstance(part, dict):
            t = part.get('type')
            if t == 'text':
                texts.append(part.get('text', ''))
            elif t == 'thinking' and include_thinking:
                texts.append(f"[thinking] {part.get('text', '')}")
        elif isinstance(part, str):
            texts.append(part)
    return '\n'.join(filter(None, texts)).strip()


# ----------------------------------------------------------------------
# Sessions index (sessions.json) — kept in sync for OpenClaw compat
# ----------------------------------------------------------------------

def _load_index() -> dict:
    if not SESSIONS_INDEX.exists():
        return {}
    try:
        with SESSIONS_INDEX.open('r') as f:
            data = json.load(f)
        return data if isinstance(data, dict) else {}
    except (OSError, json.JSONDecodeError):
        return {}


def _save_index(index: dict) -> None:
    SESSIONS_INDEX.parent.mkdir(parents=True, exist_ok=True)
    tmp = SESSIONS_INDEX.with_suffix('.json.tmp')
    with tmp.open('w') as f:
        json.dump(index, f, indent=2)
        f.write('\n')
    tmp.replace(SESSIONS_INDEX)


def _update_index(session_id: str) -> None:
    """Touch the index entry for this session."""
    index = _load_index()
    key = f'agent:main:{session_id}'
    entry = index.get(key, {})
    entry['sessionId'] = session_id
    entry['updatedAt'] = int(time.time() * 1000)
    index[key] = entry
    _save_index(index)


def _remove_from_index(session_id: str) -> None:
    index = _load_index()
    key = f'agent:main:{session_id}'
    if key in index:
        del index[key]
        _save_index(index)


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def cmd_list(args: argparse.Namespace) -> int:
    sessions = list_sessions(include_empty=not args.non_empty)
    if args.limit:
        sessions = sessions[:args.limit]
    if args.json:
        print(json.dumps(sessions, indent=2))
        return 0
    if not sessions:
        print('(no sessions)')
        return 0
    print(f'{"ID":40} {"Last Activity":26} {"Msgs":>5} {"Preview":40}')
    print('-' * 120)
    for s in sessions:
        last_at = (s.get('last_message_at') or s.get('created_at') or '')[:19]
        size_kb = s['size_bytes'] // 1024
        preview = (s.get('last_message_preview') or '')[:38]
        print(f"{s['id'][:38]:40} {last_at:26} {size_kb:>4}K {preview:40}")
    return 0


def cmd_history(args: argparse.Namespace) -> int:
    messages = history(args.id, limit=args.limit,
                       include_thinking=args.include_thinking)
    if args.json:
        print(json.dumps(messages, indent=2))
        return 0
    if not messages:
        print(f'(no messages in session {args.id})')
        return 0
    for m in messages:
        ts = (m.get('timestamp') or '')[:19]
        role = m.get('role', '?')
        content = m.get('content', '')
        print(f'[{ts}] {role}: {content[:500]}')
    return 0


def cmd_send(args: argparse.Namespace) -> int:
    event_id = append_message(args.id, role=args.role, content=args.message,
                              create_if_missing=True)
    if args.json:
        print(json.dumps({'event_id': event_id, 'session_id': args.id}))
    else:
        print(f'Appended {event_id} to {args.id}')
    return 0


def cmd_get(args: argparse.Namespace) -> int:
    s = get_session(args.id)
    if not s:
        print(f'Not found: {args.id}', file=sys.stderr)
        return 1
    print(json.dumps(s, indent=2))
    return 0


def cmd_create(args: argparse.Namespace) -> int:
    sid = create_session(session_id=args.id)
    print(sid)
    return 0


def cmd_delete(args: argparse.Namespace) -> int:
    ok = delete_session(args.id, archive=not args.purge)
    if ok:
        print(f'Deleted {args.id}' + (' (archived)' if not args.purge else ' (purged)'))
        return 0
    print(f'Not found: {args.id}', file=sys.stderr)
    return 1


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog='kali sessions',
        description='Native session manager for Kali.',
    )
    sub = parser.add_subparsers(dest='subcommand', required=True)

    p_list = sub.add_parser('list', help='List sessions')
    p_list.add_argument('--json', action='store_true')
    p_list.add_argument('--limit', type=int, default=None)
    p_list.add_argument('--non-empty', action='store_true',
                        help='Only show sessions with messages')
    p_list.set_defaults(func=cmd_list)

    p_history = sub.add_parser('history', help='Show recent messages')
    p_history.add_argument('id')
    p_history.add_argument('--limit', type=int, default=50)
    p_history.add_argument('--json', action='store_true')
    p_history.add_argument('--include-thinking', action='store_true')
    p_history.set_defaults(func=cmd_history)

    p_send = sub.add_parser('send', help='Append a message to a session')
    p_send.add_argument('id', help='Session id (created if missing)')
    p_send.add_argument('message')
    p_send.add_argument('--role', default='user',
                        choices=['user', 'assistant', 'system', 'tool'])
    p_send.add_argument('--json', action='store_true')
    p_send.set_defaults(func=cmd_send)

    p_get = sub.add_parser('get', help='Show session metadata as JSON')
    p_get.add_argument('id')
    p_get.set_defaults(func=cmd_get)

    p_create = sub.add_parser('create', help='Create a new session')
    p_create.add_argument('--id', help='Specific id (default: random UUID)')
    p_create.set_defaults(func=cmd_create)

    p_delete = sub.add_parser('delete', help='Delete/archive a session')
    p_delete.add_argument('id')
    p_delete.add_argument('--purge', action='store_true',
                          help='Actually delete (default: archive)')
    p_delete.set_defaults(func=cmd_delete)

    return parser


def main(argv: Optional[list] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    return args.func(args)


if __name__ == '__main__':
    sys.exit(main())
