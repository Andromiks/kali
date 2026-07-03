#!/usr/bin/env python3
"""
kali_cron_runner.py — Native cron scheduler for Kali.

Purpose: Fires cron jobs at scheduled times. Replaces OpenClaw's gateway
         scheduler. Uses kali_cron for job storage + kali_agent for
         execution.

Flow:
  1. Every 10s, read jobs.json
  2. For each enabled job, check if it's due to fire
     (cron expr match, or every interval elapsed)
  3. If due, invoke kali_agent.run_turn() asynchronously
  4. Update job state (lastRunAtMs, nextRunAtMs, lastStatus)
  5. Log run to ~/.kali/cron/runs/<job-id>.jsonl

Usage:
  kali cron-runner run              — Run scheduler daemon (blocks)
  kali cron-runner tick             — Single tick (debug: check once)
  kali cron-runner due               — Show jobs due to fire now
  kali cron-runner fire <id>         — Manually fire one job now

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 5
"""

import argparse
import json
import logging
import signal
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Optional

# Add core to path
sys.path.insert(0, str(Path(__file__).parent))
from kali_paths import NATIVE_ROOT, KALI_ROOT  # noqa: E402
import kali_cron as cron_mod  # noqa: E402


# ----------------------------------------------------------------------
# Paths & config
# ----------------------------------------------------------------------

RUNS_DIR = NATIVE_ROOT / 'cron' / 'runs'
LOG_FILE = NATIVE_ROOT / 'cron' / 'scheduler.log'
AGENT_SCRIPT = NATIVE_ROOT / 'workspace' / 'core' / 'kali_agent.py'

TICK_INTERVAL_SEC = 10


# ----------------------------------------------------------------------
# Logging
# ----------------------------------------------------------------------

def _setup_logging() -> logging.Logger:
    RUNS_DIR.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger('kali.cron.runner')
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
# Cron expression matching (simple 5-field parser)
# ----------------------------------------------------------------------

def _parse_field(field: str, min_val: int, max_val: int) -> set[int]:
    """Parse a single cron field into a set of valid values."""
    values: set[int] = set()
    for part in field.split(','):
        if '/' in part:
            rng, step = part.split('/')
            step = int(step)
        else:
            rng, step = part, 1

        if rng == '*':
            start, end = min_val, max_val
        elif '-' in rng:
            a, b = rng.split('-')
            start, end = int(a), int(b)
        else:
            v = int(rng)
            start, end = v, v

        for v in range(start, end + 1, step):
            if min_val <= v <= max_val:
                values.add(v)
    return values


def cron_matches(expr: str, now: datetime) -> bool:
    """Check if a 5-field cron expression matches the given datetime."""
    parts = expr.split()
    if len(parts) != 5:
        return False
    minute, hour, day, month, weekday = parts
    try:
        if now.minute not in _parse_field(minute, 0, 59):
            return False
        if now.hour not in _parse_field(hour, 0, 23):
            return False
        if now.day not in _parse_field(day, 1, 31):
            return False
        if now.month not in _parse_field(month, 1, 12):
            return False
        # Cron weekday: 0=Sunday; Python: 0=Monday. Convert.
        cron_wd = (now.weekday() + 1) % 7
        if cron_wd not in _parse_field(weekday, 0, 6):
            return False
    except (ValueError, TypeError):
        return False
    return True


# ----------------------------------------------------------------------
# Due-checking
# ----------------------------------------------------------------------

def _job_is_due(job: dict, now_ms: int, now_dt: datetime,
                tick_window_sec: int = TICK_INTERVAL_SEC) -> bool:
    """Decide whether a job should fire in this tick."""
    if not job.get('enabled'):
        return False

    schedule = job.get('schedule', {})
    kind = schedule.get('kind')
    state = job.get('state', {})
    last_run_ms = state.get('lastRunAtMs') or 0

    if kind == 'every':
        every_ms = schedule.get('everyMs') or (schedule.get('every', 0) * 1000)
        if every_ms <= 0:
            return False
        elapsed_ms = now_ms - last_run_ms
        return elapsed_ms >= every_ms

    if kind == 'cron':
        expr = schedule.get('expr', '')
        if not expr:
            return False
        # Only fire if we're within the tick-window of a match and haven't
        # fired in this minute already
        if not cron_matches(expr, now_dt):
            return False
        # Prevent same-minute re-fires
        last_run_same_minute = False
        if last_run_ms:
            last_dt = datetime.fromtimestamp(last_run_ms / 1000, tz=timezone.utc)
            if last_dt.replace(second=0, microsecond=0) == \
                    now_dt.replace(second=0, microsecond=0):
                last_run_same_minute = True
        return not last_run_same_minute

    if kind == 'at':
        at_str = schedule.get('at', '')
        if not at_str:
            return False
        try:
            at_dt = datetime.fromisoformat(at_str.replace('Z', '+00:00'))
        except ValueError:
            return False
        if last_run_ms:
            return False  # Already fired
        return now_dt >= at_dt

    return False


def get_due_jobs(jobs: list[dict], now_ms: Optional[int] = None) -> list[dict]:
    """Return subset of jobs that are due to fire now."""
    if now_ms is None:
        now_ms = int(time.time() * 1000)
    now_dt = datetime.fromtimestamp(now_ms / 1000, tz=timezone.utc)
    due = []
    for job in jobs:
        try:
            if _job_is_due(job, now_ms, now_dt):
                due.append(job)
        except Exception as e:
            log.warning(f"Error checking job {job.get('name')}: {e}")
    return due


# ----------------------------------------------------------------------
# Firing jobs
# ----------------------------------------------------------------------

def fire_job(job: dict, timeout: int = 300,
             background: bool = True) -> dict:
    """
    Fire a single cron job.

    If background=True, spawns a subprocess that runs kali agent and
    returns immediately. If False, runs synchronously (for debug/CLI).
    """
    payload = job.get('payload', {})
    message = payload.get('message', '')
    thinking = payload.get('thinking', 'medium')
    job_id = job.get('id')
    name = job.get('name', 'unnamed')
    now_ms = int(time.time() * 1000)

    # Session id for this cron run
    session_id = f"cron_{name}_{now_ms}"

    # Write run-start record
    run_record = {
        'job_id': job_id,
        'job_name': name,
        'session_id': session_id,
        'started_at_ms': now_ms,
        'status': 'running',
    }
    _write_run_record(job_id, run_record)

    # Update job state (mark as running)
    _update_job_state(job_id, {
        'lastRunAtMs': now_ms,
        'lastStatus': 'running',
    })

    if background:
        # Spawn kali agent in background with double-fork to avoid zombies
        try:
            import os as _os
            pid = _os.fork()
            if pid == 0:
                # First child
                _os.setsid()
                pid2 = _os.fork()
                if pid2 == 0:
                    # Grandchild — actually runs the agent
                    # Redirect stdio
                    for fd in (0, 1, 2):
                        try:
                            _os.close(fd)
                        except OSError:
                            pass
                    try:
                        _os.open('/dev/null', _os.O_RDWR)
                        _os.dup2(0, 1)
                        _os.dup2(0, 2)
                    except OSError:
                        pass
                    _os.execv(sys.executable, [
                        sys.executable, str(AGENT_SCRIPT), 'run',
                        '--session', session_id,
                        '--thinking', thinking,
                        '--silent', '--json',
                        message,
                    ])
                    _os._exit(127)
                else:
                    _os._exit(0)  # First child exits, grandchild is reparented to init
            else:
                # Parent — reap the first child immediately
                _os.waitpid(pid, 0)
            log.info(f"Fired [{name}] session={session_id}")
            return {
                'job_id': job_id,
                'session_id': session_id,
                'status': 'started',
            }
        except Exception as e:
            log.error(f"Failed to fire [{name}]: {e}")
            _update_job_state(job_id, {
                'lastStatus': 'error',
                'lastError': str(e),
            })
            run_record['status'] = 'error'
            run_record['error'] = str(e)
            _write_run_record(job_id, run_record)
            return {
                'job_id': job_id,
                'status': 'error',
                'error': str(e),
            }

    # Synchronous path (CLI debugging)
    try:
        result = subprocess.run(
            [
                sys.executable, str(AGENT_SCRIPT), 'run',
                '--session', session_id,
                '--thinking', thinking,
                '--silent', '--json',
                message,
            ],
            capture_output=True, text=True, timeout=timeout,
        )
        duration_ms = int(time.time() * 1000) - now_ms
        success = result.returncode == 0
        log.info(f"[{name}] done exit={result.returncode} duration={duration_ms}ms")
        _update_job_state(job_id, {
            'lastStatus': 'ok' if success else 'error',
            'lastDurationMs': duration_ms,
            'lastRunStatus': 'ok' if success else 'error',
        })
        run_record.update({
            'status': 'ok' if success else 'error',
            'duration_ms': duration_ms,
            'exit_code': result.returncode,
        })
        _write_run_record(job_id, run_record)
        return {
            'job_id': job_id,
            'session_id': session_id,
            'status': 'ok' if success else 'error',
            'exit_code': result.returncode,
            'duration_ms': duration_ms,
        }
    except subprocess.TimeoutExpired:
        log.error(f"[{name}] timeout after {timeout}s")
        _update_job_state(job_id, {
            'lastStatus': 'timeout',
            'lastRunStatus': 'timeout',
        })
        run_record['status'] = 'timeout'
        _write_run_record(job_id, run_record)
        return {'job_id': job_id, 'status': 'timeout'}


def _update_job_state(job_id: str, updates: dict) -> None:
    """Patch the state block of a job in the jobs.json file."""
    cron = cron_mod.KaliCron()
    job = cron.get(job_id)
    if not job:
        return
    state = job.setdefault('state', {})
    state.update(updates)
    # Save through the KaliCron edit path to keep dual-write semantics
    # (we only touch state, not schedule/message)
    cron._save()  # type: ignore[attr-defined]


def _write_run_record(job_id: str, record: dict) -> None:
    """Append a run record to ~/.kali/cron/runs/<job-id>.jsonl"""
    RUNS_DIR.mkdir(parents=True, exist_ok=True)
    path = RUNS_DIR / f'{job_id}.jsonl'
    try:
        with path.open('a') as f:
            f.write(json.dumps(record) + '\n')
    except OSError as e:
        log.warning(f"Failed to write run record: {e}")


# ----------------------------------------------------------------------
# Daemon loop
# ----------------------------------------------------------------------

_running = True


def _stop_handler(signum, frame):
    global _running
    log.info(f"Signal {signum} received, shutting down")
    _running = False


def run_daemon() -> int:
    """Main scheduler loop — ticks every TICK_INTERVAL_SEC seconds."""
    global _running
    signal.signal(signal.SIGTERM, _stop_handler)
    signal.signal(signal.SIGINT, _stop_handler)

    log.info(f"Cron scheduler starting (tick={TICK_INTERVAL_SEC}s)")
    cron = cron_mod.KaliCron()
    jobs_count = len(cron.list())
    enabled_count = sum(1 for j in cron.list() if j.get('enabled'))
    log.info(f"Loaded {jobs_count} jobs ({enabled_count} enabled)")

    while _running:
        try:
            cron._data = cron._load()  # type: ignore[attr-defined]
            jobs = cron.list()
            due = get_due_jobs(jobs)
            for job in due:
                fire_job(job, background=True)
        except Exception as e:
            log.error(f"Tick error: {e}")
        # Sleep in small chunks so SIGTERM is responsive
        for _ in range(TICK_INTERVAL_SEC):
            if not _running:
                break
            time.sleep(1)

    log.info("Cron scheduler shutdown clean")
    return 0


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def cmd_run(args: argparse.Namespace) -> int:
    return run_daemon()


def cmd_tick(args: argparse.Namespace) -> int:
    """Single-tick check: which jobs would fire right now?"""
    cron = cron_mod.KaliCron()
    jobs = cron.list()
    due = get_due_jobs(jobs)
    print(f"Loaded {len(jobs)} jobs. {len(due)} due now.")
    for job in due:
        print(f"  - {job.get('name')} ({job.get('id')})")
        if args.fire:
            result = fire_job(job, background=False, timeout=args.timeout)
            print(f"    → {result.get('status')}")
    return 0


def cmd_due(args: argparse.Namespace) -> int:
    cron = cron_mod.KaliCron()
    due = get_due_jobs(cron.list())
    if args.json:
        print(json.dumps([
            {
                'id': j.get('id'),
                'name': j.get('name'),
                'schedule': j.get('schedule'),
            } for j in due
        ], indent=2))
        return 0
    if not due:
        print('(no jobs due)')
        return 0
    for j in due:
        schedule_desc = cron_mod.describe_schedule(j.get('schedule', {}))
        print(f"  - {j.get('name')} ({schedule_desc})")
    return 0


def cmd_fire(args: argparse.Namespace) -> int:
    cron = cron_mod.KaliCron()
    job = cron.get(args.id) or cron.find_by_name(args.id)
    if not job:
        print(f"Not found: {args.id}", file=sys.stderr)
        return 1
    result = fire_job(job, background=args.background, timeout=args.timeout)
    print(json.dumps(result, indent=2))
    return 0 if result.get('status') in ('ok', 'started') else 1


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog='kali cron-runner',
        description='Native cron scheduler daemon for Kali.',
    )
    sub = parser.add_subparsers(dest='subcommand', required=True)

    sub.add_parser('run', help='Run scheduler daemon (blocks)')\
        .set_defaults(func=cmd_run)

    p_tick = sub.add_parser('tick', help='Single tick (debug)')
    p_tick.add_argument('--fire', action='store_true',
                        help='Actually fire due jobs (otherwise just list)')
    p_tick.add_argument('--timeout', type=int, default=300)
    p_tick.set_defaults(func=cmd_tick)

    p_due = sub.add_parser('due', help='List jobs due to fire now')
    p_due.add_argument('--json', action='store_true')
    p_due.set_defaults(func=cmd_due)

    p_fire = sub.add_parser('fire', help='Fire a single job by id/name')
    p_fire.add_argument('id')
    p_fire.add_argument('--background', action='store_true',
                        help='Fire async (don\'t wait for result)')
    p_fire.add_argument('--timeout', type=int, default=300)
    p_fire.set_defaults(func=cmd_fire)

    return parser


def main(argv: Optional[list] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    return args.func(args)


if __name__ == '__main__':
    sys.exit(main())
