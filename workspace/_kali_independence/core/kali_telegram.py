#!/usr/bin/env python3
"""
kali_telegram.py — Native Telegram bot for Kali.

Purpose: Replace OpenClaw's Telegram channel adapter with a native
         long-polling bot. Pure stdlib — no external deps.

Flow:
  1. Poll Telegram's getUpdates endpoint (long polling, 30s)
  2. For each incoming message:
       - Verify sender is in allowlist (config channels.telegram.allowFrom)
       - Append to session via kali_sessions
       - unified_memory_sync picks it up automatically (no change there)
  3. Outbound messages use kali_message.send_telegram()

Storage:
  Session per chat_id, mirrors OpenClaw's format:
    session id = 'telegram_<chat_id>' (or custom pattern)

Config keys used:
  channels.telegram.enabled (bool) — master toggle
  channels.telegram.botToken (str) — bot token
  channels.telegram.allowFrom (list[str]) — allowlist of chat_ids
  channels.telegram.sessionPattern (str, optional) — defaults to 'telegram_{chat_id}'

Usage:
  kali telegram poll            — single poll cycle (debug)
  kali telegram run             — run bot daemon (blocks)
  kali telegram status          — show state
  kali telegram reset-offset    — clear update offset (reprocess backlog)

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 4
"""

import argparse
import json
import logging
import os
import signal
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Optional

# Add core to path
sys.path.insert(0, str(Path(__file__).parent))
from kali_config import KaliConfig  # noqa: E402
from kali_paths import KALI_ROOT, NATIVE_ROOT  # noqa: E402
import kali_sessions  # noqa: E402

# ----------------------------------------------------------------------
# Config & paths
# ----------------------------------------------------------------------

TELEGRAM_API = 'https://api.telegram.org'
OFFSET_FILE = NATIVE_ROOT / 'telegram' / 'offset.json'
LOG_FILE = NATIVE_ROOT / 'telegram' / 'bot.log'
LONG_POLL_TIMEOUT = 30            # seconds for getUpdates
PROCESS_INTERVAL = 1              # seconds between poll cycles on error
LOCKFILE = NATIVE_ROOT / 'telegram' / 'poller.lock'  # Prevents double-pollers

DEFAULT_SESSION_PATTERN = 'telegram_{chat_id}'


# ----------------------------------------------------------------------
# Logging
# ----------------------------------------------------------------------

def _setup_logging() -> logging.Logger:
    OFFSET_FILE.parent.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger('kali.telegram')
    if logger.handlers:
        return logger
    logger.setLevel(logging.INFO)
    fmt = logging.Formatter(
        '%(asctime)s %(levelname)-5s %(message)s',
        datefmt='%Y-%m-%d %H:%M:%S',
    )
    fh = logging.FileHandler(LOG_FILE)
    fh.setFormatter(fmt)
    logger.addHandler(fh)
    sh = logging.StreamHandler(sys.stderr)
    sh.setFormatter(fmt)
    logger.addHandler(sh)
    return logger


log = _setup_logging()


# ----------------------------------------------------------------------
# Offset persistence
# ----------------------------------------------------------------------

def _load_offset() -> int:
    """Load the last-seen update_id + 1."""
    if not OFFSET_FILE.exists():
        return 0
    try:
        with OFFSET_FILE.open('r') as f:
            return int(json.load(f).get('offset', 0))
    except (OSError, json.JSONDecodeError, ValueError):
        return 0


def _save_offset(offset: int) -> None:
    OFFSET_FILE.parent.mkdir(parents=True, exist_ok=True)
    tmp = OFFSET_FILE.with_suffix('.json.tmp')
    with tmp.open('w') as f:
        json.dump({'offset': offset, 'saved_at': time.time()}, f)
    tmp.replace(OFFSET_FILE)


# ----------------------------------------------------------------------
# Telegram API
# ----------------------------------------------------------------------

def _get_token() -> str:
    cfg = KaliConfig()
    token = cfg.get('channels.telegram.botToken')
    if not token:
        raise RuntimeError(
            'No Telegram bot token configured '
            '(channels.telegram.botToken)'
        )
    return token


def _get_allowlist() -> list[str]:
    cfg = KaliConfig()
    allow = cfg.get('channels.telegram.allowFrom', []) or []
    return [str(x) for x in allow]


def _is_enabled() -> bool:
    cfg = KaliConfig()
    return bool(cfg.get('channels.telegram.enabled', True))


def _get_session_pattern() -> str:
    cfg = KaliConfig()
    return cfg.get('channels.telegram.sessionPattern', DEFAULT_SESSION_PATTERN)


def _api_get(method: str, params: Optional[dict] = None,
             timeout: float = 35.0) -> dict:
    """Call a Telegram Bot API method via HTTPS GET."""
    token = _get_token()
    url = f'{TELEGRAM_API}/bot{token}/{method}'
    if params:
        url += '?' + urllib.parse.urlencode(params)
    req = urllib.request.Request(url, method='GET')
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            body = resp.read().decode('utf-8')
            return json.loads(body)
    except urllib.error.HTTPError as e:
        body = e.read().decode('utf-8', errors='replace')
        try:
            return json.loads(body)
        except json.JSONDecodeError:
            return {'ok': False, 'error_code': e.code, 'description': body}
    except urllib.error.URLError as e:
        return {'ok': False, 'error_code': 'network', 'description': str(e.reason)}


def get_me() -> dict:
    """Return the bot's identity. Useful for health checks."""
    return _api_get('getMe', timeout=10)


def get_updates(offset: int, timeout: int = LONG_POLL_TIMEOUT) -> dict:
    """Long-poll for new updates. Returns raw API response."""
    return _api_get('getUpdates', {
        'offset': offset,
        'timeout': timeout,
        'allowed_updates': json.dumps(['message', 'edited_message']),
    }, timeout=timeout + 5)


# ----------------------------------------------------------------------
# Message handling
# ----------------------------------------------------------------------

def _extract_message(update: dict) -> Optional[dict]:
    """Pull the message payload from an update (plain or edited)."""
    return update.get('message') or update.get('edited_message')


def _chat_id_str(message: dict) -> str:
    chat = message.get('chat', {})
    return str(chat.get('id', ''))


def _sender_str(message: dict) -> str:
    frm = message.get('from', {})
    return str(frm.get('id', ''))


def _session_id_for(chat_id: str) -> str:
    pattern = _get_session_pattern()
    return pattern.format(chat_id=chat_id)


def _message_text(message: dict) -> str:
    """Extract readable text from a Telegram message (text + caption)."""
    text = message.get('text') or message.get('caption') or ''
    # Handle photo/document captions and voice/audio later (Phase 2)
    if message.get('photo') and not text:
        text = '[Photo]'
    elif message.get('document') and not text:
        text = f'[Document: {message["document"].get("file_name", "unknown")}]'
    elif message.get('voice') and not text:
        text = '[Voice note]'
    elif message.get('audio') and not text:
        text = '[Audio]'
    elif message.get('video') and not text:
        text = '[Video]'
    return text


def _format_for_session(message: dict) -> str:
    """
    Wrap a Telegram message with the standard [Telegram ...] marker so
    unified_memory_sync detects it as a telegram message.
    """
    sender = message.get('from', {})
    sender_name = sender.get('first_name') or sender.get('username') or 'unknown'
    sender_id = sender.get('id', '?')
    text = _message_text(message)
    return f'[Telegram {sender_name} ({sender_id})] {text}'


def process_message(update: dict,
                    allowlist: Optional[list[str]] = None,
                    dry_run: bool = False,
                    trigger_agent: bool = True) -> Optional[dict]:
    """
    Handle a single update. Returns a summary dict or None if skipped.

    trigger_agent: if True, spawns kali_agent in the background to
                   generate and send a response (normal operation).
                   Set False to just capture messages without replying.
    """
    message = _extract_message(update)
    if not message:
        return None

    chat_id = _chat_id_str(message)
    sender_id = _sender_str(message)

    # Allowlist check
    if allowlist is None:
        allowlist = _get_allowlist()
    if allowlist and sender_id not in allowlist and chat_id not in allowlist:
        log.info(f'Rejecting message from {sender_id} (not in allowlist)')
        return {
            'update_id': update.get('update_id'),
            'skipped': True,
            'reason': 'not_allowlisted',
            'sender_id': sender_id,
        }

    session_id = _session_id_for(chat_id)
    formatted = _format_for_session(message)
    text = _message_text(message)

    if dry_run:
        return {
            'update_id': update.get('update_id'),
            'dry_run': True,
            'session_id': session_id,
            'sender_id': sender_id,
            'text_preview': text[:100],
        }

    # Write to session — create if doesn't exist
    try:
        event_id = kali_sessions.append_message(
            session_id, role='user', content=formatted,
            create_if_missing=True,
        )
    except Exception as e:
        log.error(f'Failed to append to session {session_id}: {e}')
        return {
            'update_id': update.get('update_id'),
            'error': str(e),
            'session_id': session_id,
        }

    log.info(
        f'Received from {sender_id} in chat {chat_id} '
        f'(session={session_id}, event={event_id}): {text[:80]}'
    )

    # Trigger agent response in the background (fire and forget)
    if trigger_agent and text.strip():
        _spawn_agent_reply(session_id, chat_id, text)

    return {
        'update_id': update.get('update_id'),
        'session_id': session_id,
        'event_id': event_id,
        'sender_id': sender_id,
        'text_preview': text[:100],
        'agent_triggered': trigger_agent,
    }


def _spawn_agent_reply(session_id: str, chat_id: str, user_text: str) -> None:
    """
    Spawn kali_agent in the background to generate a reply, then send it
    back to Telegram. Uses double-fork so the grandchild is reparented
    to init and auto-reaped (no zombies).
    """
    try:
        import os as _os
        pid = _os.fork()
        if pid == 0:
            # First child
            _os.setsid()
            pid2 = _os.fork()
            if pid2 == 0:
                # Grandchild — runs the reply flow
                try:
                    for fd in (0, 1, 2):
                        try:
                            _os.close(fd)
                        except OSError:
                            pass
                    _os.open('/dev/null', _os.O_RDWR)
                    _os.dup2(0, 1)
                    _os.dup2(0, 2)
                except OSError:
                    pass
                # Execute the reply handler (replaces the grandchild)
                script = Path(__file__).resolve()
                _os.execv(
                    sys.executable,
                    [sys.executable, str(script), '_internal_reply',
                     '--session', session_id,
                     '--chat-id', chat_id,
                     '--prompt', user_text],
                )
                _os._exit(127)
            else:
                _os._exit(0)  # First child exits
        else:
            _os.waitpid(pid, 0)  # Parent reaps first child
    except Exception as e:
        log.error(f'Failed to spawn agent reply for {session_id}: {e}')


def _handle_internal_reply(session_id: str, chat_id: str,
                           prompt: str) -> int:
    """
    Internal handler for the grandchild process.

    Flow:
      1. Start a typing-indicator thread (refreshes every 4s)
      2. Load system prompt (SOUL/IDENTITY/PERSONALITY)
      3. Stream response from Ollama, editing a Telegram message
         in chunks to show live progress
      4. Execute any [CMD] blocks in the final response
      5. Write the clean text to the session
    """
    import re as _re
    import threading
    import time as _time

    # ── Start the typing indicator in a background thread ─────────────
    typing_stop = threading.Event()

    def _typing_loop():
        from kali_message import send_chat_action
        while not typing_stop.is_set():
            try:
                send_chat_action(chat_id, action='typing')
            except Exception:
                pass
            # Telegram shows typing for ~5s — refresh every 4s
            typing_stop.wait(4.0)

    typing_thread = threading.Thread(target=_typing_loop, daemon=True)
    typing_thread.start()

    log.info(f'[reply] generating for session={session_id}')

    # ── Imports ───────────────────────────────────────────────────────
    try:
        import kali_llm
        import kali_agent
        from kali_message import send_telegram, edit_message
    except ImportError as e:
        log.error(f'[reply] import error: {e}')
        typing_stop.set()
        return 1

    # ── Get rich memory context via PHP buildContext() ───────────────
    # Dashboard uses this to include relevant memories, facts, skills,
    # and cross-channel history. buildContext() ALREADY INCLUDES
    # IDENTITY_CORE, so we use it as the system prompt directly and
    # don't layer another system prompt on top.
    memory_context = ''
    try:
        import subprocess
        # Note: we explicitly bypass Python's default UTF-8 strict decoding.
        # `kali_context_retriever.php` truncates memory text at char budgets
        # using byte-level substr(), which can chop a multi-byte UTF-8
        # character in half (emoji, em-dash, curly quote, etc.). If we let
        # subprocess decode with `text=True`, a single bad byte anywhere in
        # ~50KB throws UnicodeDecodeError and we lose ALL memory context
        # (not just the broken part) — which makes Kali look like she has
        # amnesia on Telegram. Capture as raw bytes and decode with replace
        # so the worst case is one '?' character, not full memory loss.
        ctx_result = subprocess.run(
            ['php', '-r',
             'require_once "/home/kali/.openclaw/workspace/dashboard/kali_context_retriever.php"; '
             'echo buildContext($argv[1]);',
             '--',
             prompt],
            capture_output=True, timeout=25,
        )
        if ctx_result.returncode == 0 and ctx_result.stdout:
            raw = ctx_result.stdout.decode('utf-8', errors='replace')
            # Cap at 50KB for Telegram — context window budget
            memory_context = raw[:50000]
            log.info(f'[reply] loaded {len(memory_context)} chars of memory context')
        else:
            stderr_s = (ctx_result.stderr or b'').decode('utf-8', errors='replace')
            log.warning(f'[reply] buildContext failed (rc={ctx_result.returncode}): '
                        f'{stderr_s[:200]}')
    except subprocess.TimeoutExpired:
        log.warning('[reply] buildContext timed out after 25s — proceeding without it')
    except Exception as e:
        log.warning(f'[reply] buildContext error: {e}')

    # ── Build system prompt ──────────────────────────────────────────
    # If we got rich memory context, use THAT as the system prompt
    # (it already includes IDENTITY_CORE). Otherwise fall back to
    # kali_agent's system prompt (SOUL + IDENTITY + PERSONALITY).
    if memory_context:
        system_prompt = memory_context
    else:
        try:
            system_prompt = kali_agent.build_system_prompt()
        except Exception as e:
            log.warning(f'[reply] could not build system prompt: {e}')
            system_prompt = None

    # ── Load recent session history for immediate conversational flow ─
    history_block = ''
    try:
        prior = kali_sessions.history(session_id, limit=20)
        import re as _re
        history_lines = []
        for m in prior:
            role = m.get('role')
            content = m.get('content', '')
            if role == 'user':
                content = _re.sub(r'^\[Telegram [^\]]+\]\s*', '', content)
                content = _re.sub(
                    r'^\[Telegram \(inbound summary\)\]\s*', '', content,
                )
            if role in ('user', 'assistant') and content.strip():
                history_lines.append(f'[{role}]: {content.strip()}')
        # Drop the last user entry since it's the current message
        if history_lines and history_lines[-1].startswith('[user]:'):
            history_lines = history_lines[:-1]
        if history_lines:
            history_block = (
                '--- Recent conversation with Master ---\n'
                + '\n'.join(history_lines)
                + '\n--- End of recent history ---\n\n'
            )
            log.info(f'[reply] loaded {len(history_lines)} prior messages')
    except Exception as e:
        log.warning(f'[reply] history load failed: {e}')

    # ── Assemble the prompt ──────────────────────────────────────────
    full_prompt = history_block + f'Master just said (via Telegram): {prompt}'

    # ── Stream response with live edits ──────────────────────────────
    accumulated = []
    sent_message_id = None
    last_edit_time = 0.0
    last_edit_len = 0
    EDIT_MIN_INTERVAL = 1.2    # seconds between edits (stay within Telegram's 30/sec global)
    EDIT_MIN_CHARS = 40        # at least this many new chars before editing

    def _strip_for_display(text: str) -> str:
        t = _re.sub(r'\[CMD\].*?\[/CMD\]', '', text, flags=_re.DOTALL)
        t = _re.sub(r'<thinking>.*?</thinking>', '', t, flags=_re.DOTALL)
        t = _re.sub(r'<final>|</final>', '', t)
        return t.strip()

    try:
        stream = kali_llm.stream(
            full_prompt,
            system=system_prompt,
            thinking='medium',
            timeout=180.0,
        )
        for chunk in stream:
            accumulated.append(chunk)
            display_text = _strip_for_display(''.join(accumulated))
            if not display_text:
                continue

            now = _time.time()
            # First send: establish the message as soon as we have something visible
            if sent_message_id is None:
                try:
                    result = send_telegram(display_text, target=chat_id)
                    sent_message_id = result.get('result', {}).get('message_id')
                    last_edit_time = now
                    last_edit_len = len(display_text)
                    log.info(f'[reply] streaming started msg={sent_message_id}')
                except Exception as e:
                    log.error(f'[reply] initial send failed: {e}')
                    break
                continue

            # Subsequent edits: rate-limited
            elapsed = now - last_edit_time
            new_chars = len(display_text) - last_edit_len
            if elapsed < EDIT_MIN_INTERVAL and new_chars < EDIT_MIN_CHARS:
                continue

            # Truncate to Telegram limit
            if len(display_text) > 4000:
                display_text_send = display_text[:3990] + '…'
            else:
                display_text_send = display_text

            try:
                edit_message(chat_id, sent_message_id, display_text_send)
                last_edit_time = now
                last_edit_len = len(display_text)
            except Exception as e:
                # Ignore "message not modified" errors — they're harmless
                if 'not modified' not in str(e).lower():
                    log.debug(f'[reply] edit error: {e}')
    except Exception as e:
        log.error(f'[reply] stream error: {e}')
    finally:
        typing_stop.set()

    full_response = ''.join(accumulated).strip()

    # ── Write full response to session ────────────────────────────────
    try:
        kali_sessions.append_message(
            session_id, role='user',
            content=f'[Telegram (inbound summary)] {prompt}',
            create_if_missing=True,
        )
    except Exception:
        pass  # The original receive already wrote this — belt and suspenders only
    try:
        kali_sessions.append_message(
            session_id, role='assistant', content=full_response,
            create_if_missing=True,
        )
    except Exception as e:
        log.error(f'[reply] session write error: {e}')

    # ── Execute any [CMD] blocks ──────────────────────────────────────
    try:
        commands = kali_agent.extract_commands(full_response)
    except Exception:
        commands = []

    tool_results = []
    if commands:
        log.info(f'[reply] executing {len(commands)} command(s)')
        for cmd in commands:
            try:
                r = kali_agent.execute_command(cmd, timeout=60)
                tool_results.append(r)
            except Exception as e:
                log.error(f'[reply] cmd exec error: {e}')
        # Write tool output to session for context continuity
        if tool_results:
            try:
                kali_sessions.append_message(
                    session_id, role='tool',
                    content=kali_agent.format_command_results(tool_results),
                )
            except Exception:
                pass

    # ── If we ran commands, do a follow-up LLM turn to summarize ─────
    # This is what makes Kali respond with the actual data, not just
    # "Let me look that up" — she reads the tool output and answers.
    if tool_results:
        log.info('[reply] follow-up turn with tool results')
        # Resume typing indicator while the follow-up generates
        typing_stop_2 = threading.Event()

        def _typing_loop_2():
            from kali_message import send_chat_action
            while not typing_stop_2.is_set():
                try:
                    send_chat_action(chat_id, action='typing')
                except Exception:
                    pass
                typing_stop_2.wait(4.0)

        typing_thread_2 = threading.Thread(target=_typing_loop_2, daemon=True)
        typing_thread_2.start()

        results_text = kali_agent.format_command_results(tool_results)
        # Trim to avoid blowing context
        if len(results_text) > 6000:
            results_text = results_text[:6000] + '\n\n...(truncated)'

        follow_up_prompt = (
            f"Master asked: {prompt}\n\n"
            f"You started with: {_strip_for_display(full_response)[:400]}\n\n"
            f"Command results:\n{results_text}\n\n"
            f"Now give Master the actual answer based on these results. "
            f"Be concise and Telegram-friendly. Do NOT include any [CMD] tags "
            f"or commands — just the answer Master wanted."
        )

        follow_up_chunks = []
        follow_up_msg_id = None
        last_edit_time_2 = 0.0
        last_edit_len_2 = 0

        try:
            follow_stream = kali_llm.stream(
                follow_up_prompt,
                system=system_prompt,  # Reuse the rich-memory system prompt
                thinking='medium',
                timeout=120.0,
            )
            for chunk in follow_stream:
                follow_up_chunks.append(chunk)
                display_text = _strip_for_display(''.join(follow_up_chunks))
                if not display_text:
                    continue

                now = _time.time()
                if follow_up_msg_id is None:
                    try:
                        result = send_telegram(display_text, target=chat_id)
                        follow_up_msg_id = result.get('result', {}).get('message_id')
                        last_edit_time_2 = now
                        last_edit_len_2 = len(display_text)
                    except Exception as e:
                        log.error(f'[reply] follow-up initial send failed: {e}')
                        break
                    continue

                elapsed = now - last_edit_time_2
                new_chars = len(display_text) - last_edit_len_2
                if elapsed < EDIT_MIN_INTERVAL and new_chars < EDIT_MIN_CHARS:
                    continue

                send_text = display_text
                if len(send_text) > 4000:
                    send_text = send_text[:3990] + '…'
                try:
                    edit_message(chat_id, follow_up_msg_id, send_text)
                    last_edit_time_2 = now
                    last_edit_len_2 = len(display_text)
                except Exception as e:
                    if 'not modified' not in str(e).lower():
                        log.debug(f'[reply] follow-up edit error: {e}')
        except Exception as e:
            log.error(f'[reply] follow-up stream error: {e}')
        finally:
            typing_stop_2.set()

        follow_up_text = ''.join(follow_up_chunks).strip()
        follow_up_clean = _strip_for_display(follow_up_text)

        # Persist to session
        if follow_up_clean:
            try:
                kali_sessions.append_message(
                    session_id, role='assistant',
                    content=follow_up_clean,
                    create_if_missing=True,
                )
            except Exception:
                pass

        # Final edit to match full text
        if follow_up_msg_id and follow_up_clean:
            send_text = follow_up_clean
            if len(send_text) > 4000:
                send_text = send_text[:3990] + '…'
            if len(send_text) != last_edit_len_2:
                try:
                    edit_message(chat_id, follow_up_msg_id, send_text)
                    log.info(f'[reply] follow-up final edit ({len(send_text)} chars)')
                except Exception as e:
                    if 'not modified' not in str(e).lower():
                        log.debug(f'[reply] follow-up final edit error: {e}')

    # ── Final display text guarantee ─────────────────────────────────
    final_display = _strip_for_display(full_response)
    if not final_display and commands:
        # All commands — give Master a short confirmation so he knows
        # something happened
        final_display = f'(ran {len(commands)} command(s))'

    if sent_message_id is None and final_display:
        # Stream never produced a visible chunk — send as one shot
        try:
            send_telegram(final_display[:4000], target=chat_id)
            log.info(f'[reply] one-shot send ({len(final_display)} chars)')
        except Exception as e:
            log.error(f'[reply] final send failed: {e}')
            return 1
    elif sent_message_id and final_display:
        # Ensure final edit matches final display text
        if len(final_display) > 4000:
            final_display_send = final_display[:3990] + '…'
        else:
            final_display_send = final_display
        if len(final_display_send) != last_edit_len:
            try:
                edit_message(chat_id, sent_message_id, final_display_send)
                log.info(f'[reply] final edit ({len(final_display_send)} chars)')
            except Exception as e:
                if 'not modified' not in str(e).lower():
                    log.debug(f'[reply] final edit error: {e}')

    # ── Continuous learning hook (Wave 1.1) ────────────────────────────
    # Fire-and-forget background review after each reply. The module checks
    # its own thresholds and skips if below them. Never blocks the reply.
    try:
        ccl_path = '/home/kali/.openclaw/workspace/kali_continuous_learning.py'
        if os.path.exists(ccl_path):
            subprocess.Popen(
                ['python3', ccl_path, '--review', '--session', session_id, '--json'],
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                stdin=subprocess.DEVNULL, start_new_session=True,
                close_fds=True,
            )
    except Exception as e:
        log.debug(f'[reply] continuous learning trigger failed: {e}')

    return 0


# ----------------------------------------------------------------------
# Daemon loop
# ----------------------------------------------------------------------

_running = True


def _stop_handler(signum, frame):
    global _running
    log.info(f'Received signal {signum}, stopping...')
    _running = False


def _acquire_lock() -> bool:
    """
    Try to acquire an exclusive lock on the poller lockfile.
    Returns True if we got it, False if another poller holds it.

    Lock is released when the process exits (flock is tied to file descriptor).
    The returned fd must be kept alive for the duration of the daemon.
    """
    import fcntl
    LOCKFILE.parent.mkdir(parents=True, exist_ok=True)
    global _LOCK_FD
    try:
        _LOCK_FD = os.open(str(LOCKFILE), os.O_CREAT | os.O_RDWR, 0o644)
        fcntl.flock(_LOCK_FD, fcntl.LOCK_EX | fcntl.LOCK_NB)
        # Write our pid for debugging
        os.ftruncate(_LOCK_FD, 0)
        os.write(_LOCK_FD, f'{os.getpid()}\n'.encode())
        return True
    except (OSError, BlockingIOError):
        return False


_LOCK_FD: Optional[int] = None


def run_daemon() -> int:
    """Main poll loop. Runs until SIGTERM/SIGINT."""
    global _running
    signal.signal(signal.SIGTERM, _stop_handler)
    signal.signal(signal.SIGINT, _stop_handler)

    if not _is_enabled():
        log.info('Telegram bot disabled in config. Exiting.')
        return 0

    # Ensure only one long-poller at a time
    if not _acquire_lock():
        log.error(
            f'Another poller holds the lock at {LOCKFILE}. '
            'Exiting to avoid duplicate polling.'
        )
        return 1
    log.info(f'Acquired poll lock at {LOCKFILE}')

    try:
        me = get_me()
    except Exception as e:
        log.error(f'Failed to query getMe: {e}')
        return 1
    if not me.get('ok'):
        log.error(f'getMe failed: {me.get("description")}')
        return 1
    bot_info = me.get('result', {})
    log.info(
        f"Bot ready: @{bot_info.get('username')} "
        f"(id={bot_info.get('id')})"
    )

    allowlist = _get_allowlist()
    log.info(f'Allowlist: {allowlist or "(empty — anyone can message)"}')

    offset = _load_offset()
    log.info(f'Starting with offset={offset}')

    processed = 0
    errors = 0

    while _running:
        try:
            response = get_updates(offset, timeout=LONG_POLL_TIMEOUT)
        except Exception as e:
            log.error(f'Poll error: {e}')
            errors += 1
            time.sleep(PROCESS_INTERVAL)
            continue

        if not response.get('ok'):
            desc = response.get('description', '?')
            log.error(f'API error: {desc}')
            errors += 1
            time.sleep(PROCESS_INTERVAL)
            continue

        updates = response.get('result', [])
        for update in updates:
            update_id = update.get('update_id', 0)
            try:
                process_message(update, allowlist=allowlist)
                processed += 1
            except Exception as e:
                log.error(f'Processing update {update_id} failed: {e}')
                errors += 1
            # Advance offset regardless so we don't reprocess on restart
            offset = max(offset, update_id + 1)

        if updates:
            _save_offset(offset)
            log.info(f'Batch done. Processed={processed} Errors={errors} Offset={offset}')

    _save_offset(offset)
    log.info(f'Shutdown clean. Total processed={processed}, errors={errors}')
    return 0


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def cmd_status(args: argparse.Namespace) -> int:
    offset = _load_offset()
    cfg = KaliConfig()
    enabled = cfg.get('channels.telegram.enabled')
    allow = cfg.get('channels.telegram.allowFrom', [])

    try:
        me = get_me()
    except Exception as e:
        me = {'ok': False, 'description': str(e)}

    status = {
        'enabled': bool(enabled),
        'bot_ok': me.get('ok', False),
        'bot_username': me.get('result', {}).get('username') if me.get('ok') else None,
        'bot_id': me.get('result', {}).get('id') if me.get('ok') else None,
        'allowlist': allow,
        'current_offset': offset,
        'offset_file': str(OFFSET_FILE),
        'log_file': str(LOG_FILE),
    }
    print(json.dumps(status, indent=2))
    return 0 if status['bot_ok'] else 1


def cmd_poll(args: argparse.Namespace) -> int:
    """One-shot poll for debugging."""
    offset = _load_offset()
    log.info(f'Single-shot poll with offset={offset}')
    response = get_updates(offset, timeout=args.timeout)
    if not response.get('ok'):
        print(json.dumps(response, indent=2))
        return 1

    updates = response.get('result', [])
    results = []
    for update in updates:
        result = process_message(
            update,
            dry_run=args.dry_run,
        )
        if result:
            results.append(result)
        if update.get('update_id') is not None:
            offset = max(offset, update['update_id'] + 1)

    if not args.dry_run and updates:
        _save_offset(offset)

    print(json.dumps({
        'received': len(updates),
        'processed': len(results),
        'new_offset': offset,
        'details': results,
    }, indent=2))
    return 0


def cmd_run(args: argparse.Namespace) -> int:
    return run_daemon()


def cmd_reset_offset(args: argparse.Namespace) -> int:
    if OFFSET_FILE.exists():
        OFFSET_FILE.unlink()
        print(f'Removed {OFFSET_FILE}')
    else:
        print(f'No offset file at {OFFSET_FILE}')
    return 0


def cmd_getme(args: argparse.Namespace) -> int:
    result = get_me()
    print(json.dumps(result, indent=2))
    return 0 if result.get('ok') else 1


def cmd_internal_reply(args: argparse.Namespace) -> int:
    """Hidden subcommand for the double-fork grandchild reply handler."""
    return _handle_internal_reply(
        session_id=args.session,
        chat_id=args.chat_id,
        prompt=args.prompt,
    )


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog='kali telegram',
        description='Native Telegram bot for Kali (inbound + outbound).',
    )
    sub = parser.add_subparsers(dest='subcommand', required=True)

    sub.add_parser('status', help='Show bot status').set_defaults(func=cmd_status)
    sub.add_parser('run', help='Run the daemon (blocks)').set_defaults(func=cmd_run)
    sub.add_parser('getme', help='Query getMe').set_defaults(func=cmd_getme)

    p_poll = sub.add_parser('poll', help='Single poll cycle (debug)')
    p_poll.add_argument('--timeout', type=int, default=5)
    p_poll.add_argument('--dry-run', action='store_true',
                        help='Do not write to sessions')
    p_poll.set_defaults(func=cmd_poll)

    p_reset = sub.add_parser(
        'reset-offset',
        help='Clear saved offset (WILL reprocess backlog)',
    )
    p_reset.set_defaults(func=cmd_reset_offset)

    # Hidden: used by double-fork reply path
    p_reply = sub.add_parser('_internal_reply',
                             help=argparse.SUPPRESS)
    p_reply.add_argument('--session', required=True)
    p_reply.add_argument('--chat-id', required=True)
    p_reply.add_argument('--prompt', required=True)
    p_reply.set_defaults(func=cmd_internal_reply)

    return parser


def main(argv: Optional[list] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    return args.func(args)


if __name__ == '__main__':
    sys.exit(main())
