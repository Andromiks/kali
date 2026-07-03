#!/usr/bin/env python3
"""
kali_message.py — Native message sender for Kali.

Purpose: Replace 'openclaw message send' with direct HTTPS calls to
         channel APIs. Zero dependency on the openclaw binary.

Supported channels:
  - telegram (uses config: channels.telegram.botToken)

Future channels (placeholders):
  - discord
  - signal
  - whatsapp

Usage:
  Python:
    from kali_message import send_telegram, send
    send_telegram("Hello Master", target=_kali_master_telegram_id())
    send("telegram", "Hello", target=_kali_master_telegram_id(), silent=True)

  CLI (via kali wrapper):
    kali message send --channel telegram --target YOUR_CHAT_ID -m "Hello"

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 1 Day 4
"""

import argparse
import json
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Optional

# Add core to path for local imports
sys.path.insert(0, str(Path(__file__).parent))
from kali_config import KaliConfig  # noqa: E402
# ── Wave 7: read Telegram chat_id from settings.json ─────────────
import sys as _sys_kt
from pathlib import Path as _Path_kt
_independence = _Path_kt(__file__).resolve().parent / "_kali_independence" / "core"
if not _independence.is_dir():
    # Try parent (for files inside _kali_independence/core/)
    _independence = _Path_kt(__file__).resolve().parent.parent.parent / "_kali_independence" / "core"
_sys_kt.path.insert(0, str(_independence))
try:
    from kali_settings import telegram_chat_id as _telegram_chat_id
except ImportError:
    def _telegram_chat_id(default=_kali_master_telegram_id()):
        return default
def _kali_master_telegram_id():
    return _telegram_chat_id() or _kali_master_telegram_id()


# ----------------------------------------------------------------------
# Telegram
# ----------------------------------------------------------------------

TELEGRAM_API = 'https://api.telegram.org'


class TelegramError(RuntimeError):
    pass


def _get_telegram_token() -> str:
    """Read the Telegram bot token from config.

    Lookup order:
      1. messaging.telegram.bot_token in secrets.json (the wizard writes here)
      2. channels.telegram.botToken in legacy KaliConfig (pre-Wave-9 layout)
    """
    # Wave 9: read from settings/secrets via kali_settings (the canonical path
    # written by the dashboard wizard at Settings → Messaging → Telegram).
    try:
        from kali_settings import telegram_bot_token as _kst
        token = _kst()
        if token:
            return token
    except Exception:
        pass

    # Legacy fallback: pre-Wave-9 OpenClaw KaliConfig location.
    try:
        cfg = KaliConfig()
        token = cfg.get('channels.telegram.botToken')
        if token:
            return token
    except Exception:
        pass

    raise TelegramError(
        'No Telegram bot token configured. '
        "Open the dashboard → Settings → Messaging → Telegram, paste the bot "
        'token from @BotFather, then click Save & Validate.'
    )


def _tg_api_call(method: str, payload: dict, timeout: float = 15.0) -> dict:
    """Generic Telegram Bot API call helper."""
    token = _get_telegram_token()
    url = f'{TELEGRAM_API}/bot{token}/{method}'
    data = json.dumps(payload).encode('utf-8')
    req = urllib.request.Request(
        url,
        data=data,
        headers={'Content-Type': 'application/json'},
        method='POST',
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            body = resp.read().decode('utf-8')
            result = json.loads(body)
    except urllib.error.HTTPError as e:
        body = e.read().decode('utf-8', errors='replace')
        try:
            result = json.loads(body)
        except json.JSONDecodeError:
            result = {'ok': False, 'error_code': e.code, 'description': body}
        raise TelegramError(
            f'Telegram API error {e.code} on {method}: '
            f'{result.get("description", body)}'
        ) from e
    except urllib.error.URLError as e:
        raise TelegramError(f'Telegram network error: {e.reason}') from e

    if not result.get('ok'):
        raise TelegramError(
            f'Telegram {method} returned ok=false: '
            f'{result.get("description", result)}'
        )
    return result


def send_telegram(
    message: str,
    target: str,
    silent: bool = False,
    reply_to: Optional[int] = None,
    parse_mode: Optional[str] = None,
    timeout: float = 15.0,
) -> dict:
    """
    Send a Telegram message via direct HTTP POST to api.telegram.org.

    Args:
        message: text body
        target: chat id (numeric) or @username
        silent: suppress notification sound
        reply_to: message id to reply to
        parse_mode: 'Markdown', 'MarkdownV2', 'HTML', or None
        timeout: seconds

    Returns:
        dict: parsed JSON response from Telegram Bot API
    """
    payload = {
        'chat_id': target,
        'text': message,
    }
    if silent:
        payload['disable_notification'] = True
    if reply_to is not None:
        payload['reply_to_message_id'] = int(reply_to)
    if parse_mode:
        payload['parse_mode'] = parse_mode
    return _tg_api_call('sendMessage', payload, timeout=timeout)


def send_chat_action(target: str, action: str = 'typing',
                     timeout: float = 10.0) -> dict:
    """
    Send a chat action (e.g. 'typing' indicator).

    Telegram shows the indicator for ~5 seconds — call repeatedly for
    longer operations.

    Valid actions: typing, upload_photo, record_video, upload_video,
                   record_voice, upload_voice, upload_document,
                   find_location, record_video_note, upload_video_note
    """
    return _tg_api_call('sendChatAction', {
        'chat_id': target,
        'action': action,
    }, timeout=timeout)


def edit_message(target: str, message_id: int, text: str,
                 parse_mode: Optional[str] = None,
                 timeout: float = 10.0) -> dict:
    """
    Edit an existing message's text.

    Used for streaming-style updates — post an initial message, then
    edit it as new content arrives.
    """
    payload = {
        'chat_id': target,
        'message_id': int(message_id),
        'text': text,
    }
    if parse_mode:
        payload['parse_mode'] = parse_mode
    return _tg_api_call('editMessageText', payload, timeout=timeout)


# ----------------------------------------------------------------------
# Unified send()
# ----------------------------------------------------------------------

def send(channel: str, message: str, target: str, **kwargs) -> dict:
    """
    Dispatch to the right channel.

    Supported channels: telegram
    """
    if channel == 'telegram':
        return send_telegram(message, target, **kwargs)
    raise ValueError(
        f"Unsupported channel: {channel!r} "
        f"(supported: telegram)"
    )


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def cmd_send(args: argparse.Namespace) -> int:
    # If --target wasn't provided, fall back to the chat_id configured in
    # settings.json (Settings → Messaging → Telegram). This makes the common
    # "send me a message on Telegram" case a single short command without
    # requiring the LLM to memorize Master's chat ID.
    target = args.target
    if not target and args.channel == 'telegram':
        try:
            target = _telegram_chat_id()
        except Exception:
            target = None
    if not target:
        print(
            'Error: no --target given and no chat_id configured.\n'
            'Either pass --target <CHAT_ID> or set messaging.telegram.chat_id '
            'in Settings → Messaging.',
            file=sys.stderr,
        )
        return 2

    try:
        result = send(
            channel=args.channel,
            message=args.message,
            target=target,
            silent=args.silent,
            reply_to=args.reply_to,
            parse_mode=args.parse_mode,
        )
    except TelegramError as e:
        print(f'Error: {e}', file=sys.stderr)
        return 1
    except ValueError as e:
        print(f'Error: {e}', file=sys.stderr)
        return 2

    if args.json:
        print(json.dumps(result, indent=2))
    else:
        msg_id = result.get('result', {}).get('message_id')
        print(f'Sent (message_id={msg_id})' if msg_id else 'Sent')
    return 0


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog='kali message',
        description='Send a message via a chat channel (native).',
    )
    sub = parser.add_subparsers(dest='subcommand', required=True)

    p_send = sub.add_parser('send', help='Send a message')
    p_send.add_argument('--channel', required=True,
                        choices=['telegram'])
    p_send.add_argument('-t', '--target', required=False, default=None,
                        help='Chat id (Telegram) or equivalent. '
                             'If omitted, defaults to messaging.telegram.chat_id from settings.json.')
    p_send.add_argument('-m', '--message', required=True,
                        help='Message body')
    p_send.add_argument('--silent', action='store_true',
                        help='Send without notification sound')
    p_send.add_argument('--reply-to', type=int, default=None,
                        help='Reply to message id')
    p_send.add_argument('--parse-mode',
                        choices=['Markdown', 'MarkdownV2', 'HTML'],
                        default=None)
    p_send.add_argument('--json', action='store_true',
                        help='Print API response as JSON')
    p_send.set_defaults(func=cmd_send)

    return parser


def main(argv: Optional[list] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    return args.func(args)


if __name__ == '__main__':
    sys.exit(main())
