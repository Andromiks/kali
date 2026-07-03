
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
#!/usr/bin/env python3
"""Kali Trade Notifications - Sends Telegram alerts on trades"""
import subprocess
import sys

def send_telegram(message):
    """Send Telegram notification to Master"""
    cmd = [
        '/home/kali/.npm-global/bin/openclaw', 'message', 'send',
        '--channel', 'telegram',
        '--target', _kali_master_telegram_id(),
        '-m', message
    ]
    try:
        subprocess.run(cmd, capture_output=True, timeout=30)
        return True
    except:
        return False

if __name__ == '__main__':
    if len(sys.argv) > 1:
        send_telegram(' '.join(sys.argv[1:]))
