#!/usr/bin/env python3
"""
KALI UNIFIED MEMORY SYNC
Watches ALL OpenClaw session JSONL files and syncs messages into SQLite.
This makes conversations portable across channels — Telegram, Dashboard, Email, etc.

Every message from every channel lands in one shared memory database.
Kali can then recall what was said on Telegram when chatting on Dashboard, and vice versa.

Usage:
    python3 unified_memory_sync.py              # Run once (sync new messages)
    python3 unified_memory_sync.py --daemon      # Run continuously (watch mode)
    python3 unified_memory_sync.py --backfill    # Sync ALL existing sessions
    python3 unified_memory_sync.py --status      # Show sync stats
"""

import json
import sqlite3
import sys
import os
import time
import re
import hashlib
from pathlib import Path
from datetime import datetime

SESSIONS_DIR = Path('/home/kali/.openclaw/agents/main/sessions')
MEMORY_DB = Path('/home/kali/.openclaw/workspace/memory_system/kali_memory.db')
STATE_FILE = Path('/home/kali/.openclaw/workspace/memory_system/.sync_state.json')
LOG_FILE = Path('/tmp/kali_memory_sync.log')
SESSIONS_META = SESSIONS_DIR / 'sessions.json'

# Memory extractor patterns (ported from PHP for cross-channel extraction)
PERSONAL_PATTERNS = [
    r'my (?:name is|name\'s) ([^.,!?\n]+)',
    r'i (?:am|\'m) (?:a |an )?([^.,!?\n]{3,50})',
    r'i (?:live|stay|reside) (?:in|at|near) ([^.,!?\n]+)',
    r'my (?:wife|husband|partner|girlfriend|boyfriend)(?:\'s name is| is) ([^.,!?\n]+)',
    r'i (?:work|working) (?:at|for|in) ([^.,!?\n]+)',
    r'my (?:favorite|favourite) ([^.,!?\n]+)',
    r'i (?:like|love|prefer|enjoy|hate|dislike) ([^.,!?\n]{3,80})',
    r'i (?:have|own|got) (?:a |an )?(\d+ [^.,!?\n]+|[^.,!?\n]{3,50})',
    r'my (?:car|vehicle|phone|laptop|computer|email|ip|address) (?:is|was) ([^.,!?\n]+)',
]

PREFERENCE_PATTERNS = [
    r'(?:i want|i need|i\'d like|please|always|never|don\'t|do not) ([^.!?\n]{5,100})',
    r'(?:from now on|going forward|remember to|make sure) ([^.!?\n]{5,100})',
    r'(?:call me|address me as|refer to me as) ([^.,!?\n]+)',
    r'(?:memorize|remember|store|save|note|don\'t forget) (?:that )?([^.!?\n]{5,200})',
]

# Pattern for explicit paths/locations mentioned by user
PATH_PATTERN = r'(?:/home/|~/|/mnt/|/var/|/etc/)\S{5,150}'

EMOTIONAL_PATTERN = r'(?:i\'m (?:proud|happy|upset|angry|disappointed|frustrated|sad)|you (?:did great|did well|failed|messed up)|good (?:job|work)|thank you|i love|i trust)'


def log(msg):
    line = f"{datetime.now().strftime('%Y-%m-%d %H:%M:%S')} | SYNC | {msg}\n"
    try:
        with open(LOG_FILE, 'a') as f:
            f.write(line)
    except:
        pass


def detect_channel(session_key, session_meta=None):
    """Detect which channel a session belongs to."""
    if session_meta and 'channel' in session_meta:
        return session_meta['channel']
    if 'dashboard' in session_key.lower():
        return 'dashboard'
    # Check first message in JSONL for channel hints
    return 'openclaw'  # default


def get_session_meta():
    """Load session metadata from sessions.json."""
    meta = {}
    if SESSIONS_META.exists():
        try:
            data = json.loads(SESSIONS_META.read_text())
            for key, val in data.items():
                if isinstance(val, dict) and 'channel' in val:
                    meta[key] = val
        except:
            pass
    return meta


def load_sync_state():
    """Load the sync state — tracks how far we've read each JSONL file."""
    if STATE_FILE.exists():
        try:
            return json.loads(STATE_FILE.read_text())
        except:
            pass
    return {'files': {}, 'last_run': None, 'total_synced': 0}


def save_sync_state(state):
    state['last_run'] = datetime.now().isoformat()
    STATE_FILE.write_text(json.dumps(state, indent=2))


def ensure_unified_tables(conn):
    """Create the unified conversation log table if needed."""
    conn.executescript('''
        CREATE TABLE IF NOT EXISTS unified_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_key TEXT NOT NULL,
            channel TEXT NOT NULL DEFAULT 'unknown',
            role TEXT NOT NULL CHECK(role IN ('user', 'assistant', 'system', 'tool')),
            content TEXT NOT NULL,
            timestamp DATETIME NOT NULL,
            message_hash TEXT UNIQUE,
            model TEXT,
            tokens_used INTEGER,
            metadata TEXT
        );

        CREATE INDEX IF NOT EXISTS idx_uc_session ON unified_conversations(session_key);
        CREATE INDEX IF NOT EXISTS idx_uc_channel ON unified_conversations(channel);
        CREATE INDEX IF NOT EXISTS idx_uc_timestamp ON unified_conversations(timestamp);
        CREATE INDEX IF NOT EXISTS idx_uc_role ON unified_conversations(role);

        CREATE VIRTUAL TABLE IF NOT EXISTS unified_conversations_fts USING fts5(
            content, channel, role,
            content=unified_conversations, content_rowid=id,
            tokenize='porter'
        );

        CREATE TRIGGER IF NOT EXISTS uc_fts_insert AFTER INSERT ON unified_conversations BEGIN
            INSERT INTO unified_conversations_fts(rowid, content, channel, role)
            VALUES (new.id, new.content, new.channel, new.role);
        END;

        CREATE TRIGGER IF NOT EXISTS uc_fts_delete AFTER DELETE ON unified_conversations BEGIN
            INSERT INTO unified_conversations_fts(unified_conversations_fts, rowid, content, channel, role)
            VALUES('delete', old.id, old.content, old.channel, old.role);
        END;
    ''')


def extract_text_content(message_data):
    """Extract readable text from an OpenClaw message entry."""
    msg = message_data.get('message', {})
    role = msg.get('role', '')
    content_parts = msg.get('content', [])

    if isinstance(content_parts, str):
        return role, content_parts

    texts = []
    for part in content_parts:
        if isinstance(part, dict):
            if part.get('type') == 'text':
                text = part.get('text', '')
                # Strip <final> tags if present
                text = re.sub(r'</?final>', '', text).strip()
                if text:
                    texts.append(text)
            elif part.get('type') == 'thinking':
                pass  # Skip thinking blocks
            elif part.get('type') == 'tool_use':
                pass  # Skip tool calls
        elif isinstance(part, str):
            texts.append(part)

    return role, '\n'.join(texts)


def detect_channel_from_content(content):
    """Detect channel from message content markers."""
    if re.search(r'\[Telegram\s', content):
        return 'telegram'
    if re.search(r'\[DASHBOARD_CHAT_CONTEXT', content):
        return 'dashboard'
    if re.search(r'\[Email\s', content, re.IGNORECASE):
        return 'email'
    # New OpenClaw 2026.2.x format: untrusted metadata with sender_id/message_id JSON
    if re.search(r'(?:untrusted metadata|Conversation info).*?["\']?sender_id["\']?\s*:', content, re.DOTALL | re.IGNORECASE):
        return 'telegram'
    # Also catch message_id numeric pattern (Telegram uses numeric IDs like "903")
    m = re.search(r'(?:untrusted metadata|Conversation info).*?["\']?message_id["\']?\s*:\s*["\']?(\d{1,6})["\']?', content, re.DOTALL | re.IGNORECASE)
    if m:
        return 'telegram'
    return None


def clean_user_message(content):
    """Strip channel metadata from user messages to get the actual text."""
    # Telegram format: [Telegram User (@handle) id:123 +1m 2026-01-31 21:10 EST] actual message
    m = re.match(r'\[Telegram[^\]]*\]\s*(.*)', content, re.DOTALL)
    if m:
        text = m.group(1).strip()
        # Also strip [message_id: xxx]
        text = re.sub(r'\[message_id:\s*\d+\]', '', text).strip()
        return text

    # New OpenClaw 2026.2.x format: "Conversation info (untrusted metadata):\n```json\n{...}\n```\n\nActual message"
    m = re.match(r'Conversation info \(untrusted metadata\):\s*```json\s*\{[^}]*\}\s*```\s*(.*)', content, re.DOTALL)
    if m:
        text = m.group(1).strip()
        return text if text else content

    # Dashboard context: strip the [DASHBOARD_CHAT_CONTEXT...] block
    m = re.search(r'\]\s*\n\s*\n(.+)$', content, re.DOTALL)
    if m:
        return m.group(1).strip()

    return content


def make_hash(session_key, timestamp, role, content_preview):
    """Create a unique hash for deduplication."""
    raw = f"{session_key}|{timestamp}|{role}|{content_preview[:200]}"
    return hashlib.md5(raw.encode()).hexdigest()


def extract_memories_from_text(text, role):
    """Extract memorable facts from message text (mirrors PHP memory extractor)."""
    if role != 'user' or len(text) < 10:
        return []

    memories = []
    lower = text.lower()

    for pattern in PERSONAL_PATTERNS:
        m = re.search(pattern, text, re.IGNORECASE)
        if m:
            fact = m.group(0).strip()
            if 10 < len(fact) < 200:
                memories.append(('personal_fact', fact, 8))

    for pattern in PREFERENCE_PATTERNS:
        m = re.search(pattern, text, re.IGNORECASE)
        if m:
            pref = m.group(0).strip()
            if 15 < len(pref) < 200:
                if not re.search(r'(?:check|scan|pentest|hack|search|find|show|list|run|tell me|what is)', pref, re.IGNORECASE):
                    memories.append(('preference', pref, 7))

    if re.search(EMOTIONAL_PATTERN, text, re.IGNORECASE):
        memories.append(('emotional', text[:300], 9))

    if re.search(r'(?:we decided|let\'s go with|i chose|the plan is|we\'ll use|switch to)', text, re.IGNORECASE):
        m = re.search(r'(?:we decided|let\'s go with|i chose|the plan is|we\'ll use|switch to) ([^.!?\n]{5,100})', text, re.IGNORECASE)
        if m:
            memories.append(('decision', m.group(0).strip(), 7))

    # Extract explicit paths/locations
    if re.search(PATH_PATTERN, text):
        memories.append(('personal_fact', text[:300].strip(), 7))

    return memories


def sync_jsonl_file(conn, filepath, session_key, state, session_meta=None):
    """Sync a single JSONL file into the unified database."""
    file_key = str(filepath)
    file_state = state['files'].get(file_key, {'offset': 0, 'synced': 0})
    offset = file_state['offset']

    try:
        file_size = filepath.stat().st_size
    except:
        return 0

    if offset > file_size:
        # File was compacted/rewritten — reset offset to re-read from start
        log(f"⚠️  {filepath.name}: offset {offset} > size {file_size}, resetting")
        offset = 0
        file_state['offset'] = 0

    if file_size <= offset:
        return 0  # No new data

    channel = detect_channel(session_key, session_meta)
    synced = 0

    try:
        with open(filepath, 'r') as f:
            f.seek(offset)
            new_data = f.read()
            new_offset = f.tell()

        for line in new_data.strip().split('\n'):
            if not line.strip():
                continue
            try:
                entry = json.loads(line)
            except json.JSONDecodeError:
                continue

            if entry.get('type') != 'message':
                continue

            role, text = extract_text_content(entry)
            if not text or role not in ('user', 'assistant', 'system'):
                continue
            if role == 'system' and len(text) > 5000:
                continue  # Skip huge system prompts

            # Detect channel from content if not already known
            content_channel = detect_channel_from_content(text)
            if content_channel:
                channel = content_channel

            # Clean the message for storage
            clean_text = clean_user_message(text) if role == 'user' else text

            # Skip empty or tiny messages
            if len(clean_text.strip()) < 3:
                continue

            timestamp = entry.get('message', {}).get('timestamp', '')
            if isinstance(timestamp, (int, float)):
                timestamp = datetime.fromtimestamp(timestamp / 1000).isoformat()
            elif not timestamp:
                timestamp = entry.get('timestamp', datetime.now().isoformat())

            model = entry.get('message', {}).get('model', '')
            usage = entry.get('message', {}).get('usage', {})
            tokens = usage.get('totalTokens', 0) if isinstance(usage, dict) else 0

            msg_hash = make_hash(session_key, timestamp, role, clean_text)

            try:
                conn.execute(
                    '''INSERT OR IGNORE INTO unified_conversations
                       (session_key, channel, role, content, timestamp, message_hash, model, tokens_used)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?)''',
                    (session_key, channel, role, clean_text, timestamp, msg_hash, model, tokens)
                )
                if conn.total_changes:
                    synced += 1

                    # Also extract memories from user messages
                    if role == 'user':
                        memories = extract_memories_from_text(clean_text, role)
                        for cat, content, importance in memories:
                            mem_hash = hashlib.md5(f"{cat}|{content}".encode()).hexdigest()
                            try:
                                conn.execute(
                                    '''INSERT OR IGNORE INTO conversation_memories
                                       (session_id, category, content, source_user, importance)
                                       VALUES (?, ?, ?, ?, ?)''',
                                    (session_key, cat, content, clean_text[:500], importance)
                                )
                            except:
                                pass  # Table might not exist yet, that's ok
            except sqlite3.IntegrityError:
                pass  # Duplicate, skip

        file_state['offset'] = new_offset
        file_state['synced'] = file_state.get('synced', 0) + synced
        file_state['last_sync'] = datetime.now().isoformat()
        state['files'][file_key] = file_state

    except Exception as e:
        log(f"Error syncing {filepath.name}: {e}")

    return synced


def run_sync(backfill=False):
    """Main sync: scan all JSONL files and sync new messages."""
    if not SESSIONS_DIR.exists():
        log("Sessions directory not found")
        return 0

    state = load_sync_state()
    if backfill:
        state['files'] = {}  # Reset all offsets

    session_meta = get_session_meta()

    conn = sqlite3.connect(str(MEMORY_DB))
    conn.execute("PRAGMA journal_mode=WAL")
    ensure_unified_tables(conn)

    total_synced = 0
    files_processed = 0

    for jsonl_file in SESSIONS_DIR.glob('*.jsonl'):
        # Skip deleted sessions
        if '.deleted.' in jsonl_file.name:
            continue

        session_key = jsonl_file.stem
        meta = session_meta.get(session_key, None)

        synced = sync_jsonl_file(conn, jsonl_file, session_key, state, meta)
        if synced > 0:
            total_synced += synced
            files_processed += 1

    conn.commit()
    conn.close()

    state['total_synced'] = state.get('total_synced', 0) + total_synced
    save_sync_state(state)

    if total_synced > 0:
        log(f"Synced {total_synced} messages from {files_processed} sessions")

    return total_synced


def show_status():
    """Show sync statistics."""
    state = load_sync_state()
    print(f"Last run: {state.get('last_run', 'never')}")
    print(f"Total messages synced: {state.get('total_synced', 0)}")
    print(f"Sessions tracked: {len(state.get('files', {}))}")

    if MEMORY_DB.exists():
        conn = sqlite3.connect(str(MEMORY_DB))
        try:
            row = conn.execute("SELECT COUNT(*) FROM unified_conversations").fetchone()
            print(f"\nUnified conversations table: {row[0]} messages")

            rows = conn.execute(
                "SELECT channel, COUNT(*), MAX(timestamp) FROM unified_conversations GROUP BY channel"
            ).fetchall()
            for ch, count, last in rows:
                print(f"  {ch}: {count} messages (last: {last})")

            row = conn.execute("SELECT COUNT(*) FROM conversation_memories").fetchone()
            print(f"\nConversation memories: {row[0]} facts stored")
        except Exception as e:
            print(f"DB query error: {e}")
        conn.close()


def run_daemon(interval=30):
    """Run continuously, syncing every N seconds."""
    log("Daemon started — syncing every {interval}s")
    print(f"Unified Memory Sync daemon started (every {interval}s). Ctrl+C to stop.")
    while True:
        try:
            synced = run_sync()
            if synced > 0:
                print(f"[{datetime.now().strftime('%H:%M:%S')}] Synced {synced} new messages")
        except Exception as e:
            log(f"Daemon error: {e}")
        time.sleep(interval)


if __name__ == '__main__':
    if '--daemon' in sys.argv:
        run_daemon()
    elif '--backfill' in sys.argv:
        print("Backfilling all sessions...")
        synced = run_sync(backfill=True)
        print(f"Done. Synced {synced} messages.")
        show_status()
    elif '--status' in sys.argv:
        show_status()
    else:
        synced = run_sync()
        if synced > 0:
            print(f"Synced {synced} new messages")
        else:
            print("No new messages to sync")
