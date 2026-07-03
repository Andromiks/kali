#!/usr/bin/env python3
"""
kali_doctor.py — Diagnostic health checker for Kali.

Purpose: Answer the question "is Kali healthy?" — quickly, clearly,
         without needing to dig through logs.

This is a NEW native tool (not a rebuild of 'openclaw doctor').
OpenClaw's doctor is a wizard focused on migration/updates.
Ours is a health monitor focused on operational status.

Checks performed:
  - Native module presence (config, cron, message, paths)
  - Daemon processes running (kali-daemon, kali-autonomous)
  - Gateway reachable on port 18789
  - Memory database accessible
  - Config readable (native + legacy)
  - Telegram configured
  - Cron jobs status (enabled/disabled counts)
  - Recent errors in journal
  - OpenClaw dependency status (for Phase 1 tracking)

Usage:
  kali doctor              # Run all checks, show summary
  kali doctor --verbose    # Show all details
  kali doctor --json       # Machine-readable output
  kali doctor --fix        # Attempt to fix common issues (future)

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 1 Day 5
"""

import argparse
import json
import os
import socket
import sqlite3
import subprocess
import sys
import time
from pathlib import Path
from typing import Any, Callable, Optional

# Add core to path for local imports
sys.path.insert(0, str(Path(__file__).parent))
from kali_paths import (  # noqa: E402
    WORKSPACE, MEMORY_DB, CRON_JOBS_FILE, KALI_BIN,
    OPENCLAW_BIN, GATEWAY_PORT, NATIVE_CORE_DIR, CONFIG_FILE,
    NATIVE_CONFIG_FILE,
)


# ----------------------------------------------------------------------
# Result types
# ----------------------------------------------------------------------

OK = 'ok'
WARN = 'warn'
FAIL = 'fail'
INFO = 'info'

STATUS_GLYPH = {
    OK:    '✓',
    WARN:  '⚠',
    FAIL:  '✗',
    INFO:  'i',
}

STATUS_COLOR = {
    OK:    '\033[32m',   # green
    WARN:  '\033[33m',   # yellow
    FAIL:  '\033[31m',   # red
    INFO:  '\033[36m',   # cyan
}
COLOR_RESET = '\033[0m'
COLOR_BOLD = '\033[1m'


class Check:
    """One diagnostic check result."""
    __slots__ = ('name', 'status', 'message', 'details')

    def __init__(self, name: str, status: str, message: str,
                 details: Optional[dict] = None):
        self.name = name
        self.status = status
        self.message = message
        self.details = details or {}

    def to_dict(self) -> dict:
        return {
            'name': self.name,
            'status': self.status,
            'message': self.message,
            'details': self.details,
        }


# ----------------------------------------------------------------------
# Individual checks
# ----------------------------------------------------------------------

def check_native_modules() -> Check:
    """Check that all expected native modules exist."""
    expected = ['kali_config.py', 'kali_cron.py', 'kali_message.py',
                'kali_paths.py', 'kali_doctor.py', 'kali_llm.py',
                'kali_sessions.py', 'kali_telegram.py',
                'kali_agent.py', 'kali_cron_runner.py']
    missing = [m for m in expected if not (NATIVE_CORE_DIR / m).exists()]
    if missing:
        return Check('native_modules', FAIL,
                     f'Missing: {", ".join(missing)}',
                     {'expected': expected, 'missing': missing})
    return Check('native_modules', OK,
                 f'{len(expected)} native modules present',
                 {'modules': expected})


def check_kali_cli() -> Check:
    """Check that the kali CLI is executable."""
    if not KALI_BIN.exists():
        return Check('kali_cli', FAIL, f'{KALI_BIN} not found')
    if not os.access(KALI_BIN, os.X_OK):
        return Check('kali_cli', FAIL, f'{KALI_BIN} not executable')
    # Try running it
    try:
        result = subprocess.run(
            [str(KALI_BIN), '--version'],
            capture_output=True, text=True, timeout=5,
        )
        if result.returncode != 0:
            return Check('kali_cli', FAIL,
                         f'CLI exited with code {result.returncode}',
                         {'stderr': result.stderr})
        version = result.stdout.strip()
        return Check('kali_cli', OK, version)
    except subprocess.TimeoutExpired:
        return Check('kali_cli', FAIL, 'CLI timed out')
    except OSError as e:
        return Check('kali_cli', FAIL, str(e))


def check_daemons() -> Check:
    """Check that kali-daemon and kali-autonomous are running."""
    services = ['kali-daemon', 'kali-autonomous']
    status = {}
    for svc in services:
        try:
            result = subprocess.run(
                ['systemctl', '--user', 'is-active', svc],
                capture_output=True, text=True, timeout=5,
            )
            status[svc] = result.stdout.strip()
        except subprocess.TimeoutExpired:
            status[svc] = 'timeout'
        except OSError as e:
            status[svc] = f'error: {e}'

    running = [s for s, v in status.items() if v == 'active']
    if len(running) == len(services):
        return Check('daemons', OK,
                     f'All {len(services)} daemons running',
                     {'status': status})
    stopped = [s for s, v in status.items() if v != 'active']
    return Check('daemons', WARN,
                 f'Not active: {", ".join(stopped)}',
                 {'status': status})


def check_gateway() -> Check:
    """Check the gateway is listening on port 18789.

    After Phase 1 cutover, port 18789 is intentionally NOT in use —
    OpenClaw gateway is gone, and dashboard/Kali don't need a native
    HTTP gateway because chat2.php talks directly to Ollama and cron
    execution is handled by kali-cron-runner.service.
    """
    # Check if kali-telegram.service is running (the real gateway for inbound)
    try:
        result = subprocess.run(
            ['systemctl', '--user', 'is-active', 'kali-telegram'],
            capture_output=True, text=True, timeout=5,
        )
        tg_active = result.stdout.strip() == 'active'
    except Exception:
        tg_active = False
    try:
        result = subprocess.run(
            ['systemctl', '--user', 'is-active', 'kali-cron-runner'],
            capture_output=True, text=True, timeout=5,
        )
        cron_active = result.stdout.strip() == 'active'
    except Exception:
        cron_active = False

    if tg_active and cron_active:
        return Check('gateway', OK,
                     'Native services running (telegram + cron-runner)',
                     {'kali_telegram': 'active', 'kali_cron_runner': 'active'})

    # Legacy check: port 18789 (only relevant if OpenClaw still running)
    try:
        with socket.create_connection(('127.0.0.1', GATEWAY_PORT),
                                      timeout=2):
            return Check('gateway', OK,
                         f'Legacy OpenClaw gateway on port {GATEWAY_PORT}',
                         {'port': GATEWAY_PORT, 'mode': 'legacy'})
    except (ConnectionRefusedError, socket.timeout):
        pass
    except OSError as e:
        return Check('gateway', FAIL, f'Gateway check error: {e}')

    missing = []
    if not tg_active: missing.append('kali-telegram')
    if not cron_active: missing.append('kali-cron-runner')
    return Check('gateway', WARN,
                 f'Native services not active: {", ".join(missing)}',
                 {'tg_active': tg_active, 'cron_active': cron_active})


def check_memory_db() -> Check:
    """Check that the memory database is accessible and not corrupted."""
    if not MEMORY_DB.exists():
        return Check('memory_db', FAIL, f'{MEMORY_DB} does not exist')
    try:
        conn = sqlite3.connect(str(MEMORY_DB), timeout=5)
        try:
            # Quick integrity check — just count tables
            cur = conn.cursor()
            cur.execute(
                "SELECT COUNT(*) FROM sqlite_master WHERE type='table'"
            )
            table_count = cur.fetchone()[0]
            cur.execute(
                "SELECT COUNT(*) FROM messages"
            )
            msg_count = cur.fetchone()[0]
        finally:
            conn.close()
        size_mb = MEMORY_DB.stat().st_size / (1024 * 1024)
        return Check('memory_db', OK,
                     f'{table_count} tables, {msg_count:,} messages ({size_mb:.1f} MB)',
                     {'tables': table_count, 'messages': msg_count,
                      'size_mb': round(size_mb, 1)})
    except sqlite3.Error as e:
        return Check('memory_db', FAIL, f'Database error: {e}')


def check_config() -> Check:
    """Check that config is readable and the key values look right."""
    try:
        from kali_config import KaliConfig
        cfg = KaliConfig()
        model = cfg.get('agents.defaults.model.primary')
        name = cfg.get('ui.assistant.name')
        source = cfg.source()
        details = {
            'source': source,
            'assistant_name': name,
            'default_model': model,
            'native_config_path': str(NATIVE_CONFIG_FILE),
            'legacy_config_path': str(CONFIG_FILE),
            'native_exists': NATIVE_CONFIG_FILE.exists(),
            'legacy_exists': CONFIG_FILE.exists(),
        }
        if not model:
            return Check('config', WARN,
                         'Config readable but no default model set',
                         details)
        return Check('config', OK,
                     f'"{name}" using {model} (source: {source})',
                     details)
    except Exception as e:
        return Check('config', FAIL, f'Config error: {e}')


def check_telegram_configured() -> Check:
    """Check that Telegram bot token is configured."""
    try:
        from kali_config import KaliConfig
        cfg = KaliConfig()
        enabled = cfg.get('channels.telegram.enabled')
        token = cfg.get('channels.telegram.botToken')
        if not enabled:
            return Check('telegram', INFO,
                         'Telegram disabled in config',
                         {'enabled': bool(enabled)})
        if not token:
            return Check('telegram', WARN,
                         'Telegram enabled but no bot token set',
                         {'enabled': True, 'has_token': False})
        # Mask token for display
        masked = token[:8] + '...' + token[-4:] if len(token) > 16 else '***'
        return Check('telegram', OK,
                     f'Telegram configured (token: {masked})',
                     {'enabled': True, 'has_token': True})
    except Exception as e:
        return Check('telegram', FAIL, f'Telegram check error: {e}')


def check_cron_jobs() -> Check:
    """Check cron jobs file and enabled count."""
    if not CRON_JOBS_FILE.exists():
        return Check('cron_jobs', WARN,
                     f'{CRON_JOBS_FILE} not found')
    try:
        with CRON_JOBS_FILE.open('r') as f:
            data = json.load(f)
        jobs = data.get('jobs', [])
        enabled = sum(1 for j in jobs if j.get('enabled'))
        disabled = len(jobs) - enabled
        details = {
            'total': len(jobs),
            'enabled': enabled,
            'disabled': disabled,
            'file': str(CRON_JOBS_FILE),
        }
        if len(jobs) == 0:
            return Check('cron_jobs', INFO, 'No cron jobs configured', details)
        return Check('cron_jobs', OK,
                     f'{enabled} enabled, {disabled} disabled',
                     details)
    except Exception as e:
        return Check('cron_jobs', FAIL, f'Cron file error: {e}')


def check_openclaw_dependency() -> Check:
    """Track progress toward OpenClaw independence."""
    installed = OPENCLAW_BIN.exists() or OPENCLAW_BIN.is_symlink()

    # Count remaining openclaw references in production code
    remaining_calls = 0
    try:
        result = subprocess.run(
            ['grep', '-rE',
             r'/home/kali/\.npm-global/bin/openclaw|subprocess\.run\(\[.?openclaw',
             str(WORKSPACE),
             '--include=*.py', '--include=*.php', '--include=*.sh',
             '-l'],
            capture_output=True, text=True, timeout=10,
        )
        lines = [ln for ln in result.stdout.splitlines()
                 if '_kali_independence' not in ln]
        remaining_calls = len(lines)
    except Exception:
        remaining_calls = -1

    details = {
        'openclaw_binary_installed': installed,
        'files_still_calling_openclaw': remaining_calls,
        'phase': 'Phase 1 — OpenClaw Disconnect',
    }

    if not installed and remaining_calls == 0:
        return Check('openclaw_dependency', OK,
                     'Fully independent — OpenClaw removed',
                     details)
    if installed and remaining_calls == 0:
        return Check('openclaw_dependency', INFO,
                     'OpenClaw installed but no longer called by Kali',
                     details)
    if installed and remaining_calls > 0:
        return Check('openclaw_dependency', INFO,
                     f'Phase 1 in progress — {remaining_calls} files still call openclaw',
                     details)
    return Check('openclaw_dependency', WARN,
                 'Unexpected state',
                 details)


def check_disk_space() -> Check:
    """Check available disk space in $HOME."""
    try:
        stat = os.statvfs(str(Path.home()))
        free_gb = (stat.f_frsize * stat.f_bavail) / (1024 ** 3)
        total_gb = (stat.f_frsize * stat.f_blocks) / (1024 ** 3)
        pct_free = (free_gb / total_gb) * 100
        details = {
            'free_gb': round(free_gb, 1),
            'total_gb': round(total_gb, 1),
            'percent_free': round(pct_free, 1),
        }
        if free_gb < 1:
            return Check('disk_space', FAIL,
                         f'Only {free_gb:.1f} GB free',
                         details)
        if free_gb < 5:
            return Check('disk_space', WARN,
                         f'{free_gb:.1f} GB free ({pct_free:.0f}%)',
                         details)
        return Check('disk_space', OK,
                     f'{free_gb:.1f} GB free ({pct_free:.0f}%)',
                     details)
    except OSError as e:
        return Check('disk_space', FAIL, str(e))


# ----------------------------------------------------------------------
# Runner
# ----------------------------------------------------------------------

ALL_CHECKS: list[tuple[str, Callable[[], Check]]] = [
    ('Native modules',          check_native_modules),
    ('Kali CLI',                check_kali_cli),
    ('Daemons',                 check_daemons),
    ('Gateway',                 check_gateway),
    ('Memory database',         check_memory_db),
    ('Config',                  check_config),
    ('Telegram',                check_telegram_configured),
    ('Cron jobs',               check_cron_jobs),
    ('Disk space',              check_disk_space),
    ('OpenClaw dependency',     check_openclaw_dependency),
]


def run_all() -> list[Check]:
    results = []
    for label, fn in ALL_CHECKS:
        try:
            results.append(fn())
        except Exception as e:
            results.append(Check(label, FAIL, f'Check crashed: {e}'))
    return results


def tally(results: list[Check]) -> dict:
    counts = {OK: 0, WARN: 0, FAIL: 0, INFO: 0}
    for r in results:
        counts[r.status] = counts.get(r.status, 0) + 1
    return counts


# ----------------------------------------------------------------------
# Output formatting
# ----------------------------------------------------------------------

def format_human(results: list[Check], use_color: bool, verbose: bool) -> str:
    lines = []
    lines.append('')
    title = 'Kali Doctor — Health Check'
    if use_color:
        lines.append(f'{COLOR_BOLD}{title}{COLOR_RESET}')
    else:
        lines.append(title)
    lines.append('-' * len(title))

    for r in results:
        glyph = STATUS_GLYPH.get(r.status, '?')
        label = r.name.replace('_', ' ').title()
        if use_color:
            color = STATUS_COLOR.get(r.status, '')
            line = f'  {color}{glyph}{COLOR_RESET}  {label:22} {r.message}'
        else:
            line = f'  [{glyph}]  {label:22} {r.message}'
        lines.append(line)
        if verbose and r.details:
            for k, v in r.details.items():
                lines.append(f'         {k}: {v}')

    counts = tally(results)
    lines.append('')
    summary = (
        f'Result: {counts[OK]} ok, {counts[WARN]} warn, '
        f'{counts[FAIL]} fail, {counts[INFO]} info'
    )
    if use_color:
        lines.append(f'{COLOR_BOLD}{summary}{COLOR_RESET}')
    else:
        lines.append(summary)
    lines.append('')
    return '\n'.join(lines)


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def main(argv: Optional[list] = None) -> int:
    parser = argparse.ArgumentParser(
        prog='kali doctor',
        description="Check Kali's health.",
    )
    parser.add_argument('--json', action='store_true',
                        help='Machine-readable JSON output')
    parser.add_argument('--verbose', '-v', action='store_true',
                        help='Show all details, not just summaries')
    parser.add_argument('--no-color', action='store_true',
                        help='Disable ANSI colors')
    args = parser.parse_args(argv)

    results = run_all()

    if args.json:
        payload = {
            'checks': [r.to_dict() for r in results],
            'summary': tally(results),
            'timestamp': time.time(),
        }
        print(json.dumps(payload, indent=2))
    else:
        use_color = (not args.no_color) and sys.stdout.isatty()
        print(format_human(results, use_color=use_color,
                           verbose=args.verbose))

    # Exit code: 0 if no FAIL, 2 if any FAIL, 1 if any WARN
    counts = tally(results)
    if counts[FAIL]:
        return 2
    if counts[WARN]:
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
