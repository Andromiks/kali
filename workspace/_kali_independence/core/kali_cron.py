#!/usr/bin/env python3
"""
kali_cron.py — Native cron job manager for Kali.

Purpose: Replace 'openclaw cron list/add/edit/rm/run' with native Python.
         Zero dependency on the openclaw binary.

Storage: ~/.openclaw/cron/jobs.json (during Phase 1 transition — so the
         still-running OpenClaw scheduler keeps firing jobs on time)

In Week 5 we'll move storage to ~/.kali/cron/jobs.json and replace the
scheduler itself. For now, we manage the same file OpenClaw reads.

Commands supported:
  list            — List all jobs (matches 'openclaw cron list --json')
  add             — Add a new job
  edit            — Edit a job (patch fields)
  rm              — Remove a job
  enable/disable  — Toggle job
  run             — Run a job now (uses kali_gateway.py in Week 5;
                    falls through to openclaw for now)
  runs            — Show run history

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 1 (Day 3)
"""

import argparse
import json
import os
import shutil
import subprocess
import sys
import time
import uuid
from pathlib import Path
from typing import Any, Optional

# Canonical paths
KALI_HOME = Path.home() / '.kali'
LEGACY_CRON_DIR = Path.home() / '.openclaw' / 'cron'
LEGACY_JOBS_FILE = LEGACY_CRON_DIR / 'jobs.json'
LEGACY_RUNS_DIR = LEGACY_CRON_DIR / 'runs'

NATIVE_CRON_DIR = KALI_HOME / 'cron'
NATIVE_JOBS_FILE = NATIVE_CRON_DIR / 'jobs.json'
NATIVE_RUNS_DIR = NATIVE_CRON_DIR / 'runs'
BACKUP_DIR = NATIVE_CRON_DIR / 'backups'

# Fallback for cron run during transition (Week 5 removes this)
OPENCLAW_BIN = Path.home() / '.npm-global' / 'bin' / 'openclaw'


class KaliCron:
    """
    Native cron manager. Reads and writes jobs.json in a format
    compatible with OpenClaw's scheduler.

    Dual-file mode (default during Phase 1): primary storage is the
    legacy ~/.openclaw/cron/jobs.json so OpenClaw's scheduler keeps
    firing jobs on time. A mirror copy is kept at ~/.kali/cron/jobs.json
    for our own reference. In Week 5 we'll flip this and take over
    scheduling ourselves.
    """

    def __init__(self, jobs_file: Optional[Path] = None,
                 mirror_to_native: bool = True):
        # Primary: the file OpenClaw's scheduler reads
        self.jobs_file = jobs_file or LEGACY_JOBS_FILE
        self.mirror_to_native = mirror_to_native
        self._ensure_dirs()
        self._data = self._load()

    def _ensure_dirs(self) -> None:
        NATIVE_CRON_DIR.mkdir(parents=True, exist_ok=True)
        NATIVE_RUNS_DIR.mkdir(parents=True, exist_ok=True)
        BACKUP_DIR.mkdir(parents=True, exist_ok=True)

    def _load(self) -> dict:
        """Load jobs from the primary file."""
        if not self.jobs_file.exists():
            return {'version': 1, 'jobs': []}
        with self.jobs_file.open('r') as f:
            data = json.load(f)
        # Normalize shape
        if 'version' not in data:
            data['version'] = 1
        if 'jobs' not in data:
            data['jobs'] = []
        return data

    def _backup_before_write(self) -> Optional[Path]:
        if not self.jobs_file.exists():
            return None
        timestamp = time.strftime('%Y%m%d_%H%M%S')
        backup_path = BACKUP_DIR / f'jobs.{timestamp}.json'
        shutil.copy2(self.jobs_file, backup_path)
        # Keep only 10 most recent
        backups = sorted(BACKUP_DIR.glob('jobs.*.json'))
        for old in backups[:-10]:
            old.unlink()
        return backup_path

    def _save(self) -> None:
        """Atomic write with backup + mirror."""
        self._backup_before_write()
        tmp = self.jobs_file.with_suffix('.json.tmp')
        with tmp.open('w') as f:
            json.dump(self._data, f, indent=2)
            f.write('\n')
        tmp.replace(self.jobs_file)

        # Mirror to ~/.kali/cron/jobs.json for our own reference
        if self.mirror_to_native and self.jobs_file != NATIVE_JOBS_FILE:
            try:
                shutil.copy2(self.jobs_file, NATIVE_JOBS_FILE)
            except OSError:
                pass  # Mirror is best-effort

    # ------------------------------------------------------------------
    # Read operations
    # ------------------------------------------------------------------

    def list(self) -> list:
        """Return all jobs."""
        return list(self._data.get('jobs', []))

    def get(self, job_id: str) -> Optional[dict]:
        """Get a single job by ID."""
        for j in self._data.get('jobs', []):
            if j.get('id') == job_id:
                return j
        return None

    def find_by_name(self, name: str) -> Optional[dict]:
        """Find a job by name (first match)."""
        for j in self._data.get('jobs', []):
            if j.get('name') == name:
                return j
        return None

    # ------------------------------------------------------------------
    # Write operations
    # ------------------------------------------------------------------

    def add(self, name: str, schedule: dict, message: str,
            description: str = '',
            agent_id: str = 'main',
            session_target: str = 'isolated',
            wake_mode: str = 'now',
            thinking: str = 'medium',
            delivery_mode: str = 'none',
            delivery_channel: str = 'last',
            enabled: bool = True,
            delete_after_run: bool = False,
            job_id: Optional[str] = None) -> dict:
        """
        Add a new cron job. Returns the created job dict.

        schedule: one of:
            {'kind': 'cron', 'expr': '0 9 * * *'}
            {'kind': 'every', 'every': 3600}   # seconds
            {'kind': 'at', 'at': '2026-05-15T12:00:00.000Z'}
        """
        if not job_id:
            job_id = str(uuid.uuid4())

        now_ms = int(time.time() * 1000)

        job = {
            'id': job_id,
            'agentId': agent_id,
            'name': name,
            'description': description,
            'createdAtMs': now_ms,
            'updatedAtMs': now_ms,
            'schedule': schedule,
            'sessionTarget': session_target,
            'wakeMode': wake_mode,
            'payload': {
                'kind': 'agentTurn',
                'message': message,
                'thinking': thinking,
                'channel': delivery_channel,
            },
            'state': {
                'lastStatus': None,
                'lastRunAtMs': None,
                'lastDurationMs': None,
                'consecutiveErrors': 0,
            },
            'enabled': enabled,
            'deleteAfterRun': delete_after_run,
            'delivery': {
                'mode': delivery_mode,
                'channel': delivery_channel,
            },
        }

        self._data.setdefault('jobs', []).append(job)
        self._save()
        return job

    def edit(self, job_id: str, **updates) -> Optional[dict]:
        """
        Update fields on a job. Returns the updated job or None if not found.

        Supported update keys (flat):
            name, description, enabled, schedule, message, thinking,
            delivery_mode, delivery_channel, session_target, wake_mode
        """
        job = self.get(job_id)
        if not job:
            return None

        if 'name' in updates:
            job['name'] = updates['name']
        if 'description' in updates:
            job['description'] = updates['description']
        if 'enabled' in updates:
            job['enabled'] = bool(updates['enabled'])
        if 'schedule' in updates:
            job['schedule'] = updates['schedule']
        if 'session_target' in updates:
            job['sessionTarget'] = updates['session_target']
        if 'wake_mode' in updates:
            job['wakeMode'] = updates['wake_mode']

        payload = job.setdefault('payload', {})
        if 'message' in updates:
            payload['message'] = updates['message']
        if 'thinking' in updates:
            payload['thinking'] = updates['thinking']

        delivery = job.setdefault('delivery', {})
        if 'delivery_mode' in updates:
            delivery['mode'] = updates['delivery_mode']
        if 'delivery_channel' in updates:
            delivery['channel'] = updates['delivery_channel']

        job['updatedAtMs'] = int(time.time() * 1000)
        self._save()
        return job

    def remove(self, job_id: str) -> bool:
        """Remove a job by ID. Returns True if removed."""
        jobs = self._data.get('jobs', [])
        before = len(jobs)
        self._data['jobs'] = [j for j in jobs if j.get('id') != job_id]
        if len(self._data['jobs']) == before:
            return False
        self._save()
        return True

    def enable(self, job_id: str) -> bool:
        """Enable a job. Returns True if the job existed."""
        job = self.get(job_id)
        if not job:
            return False
        job['enabled'] = True
        job['updatedAtMs'] = int(time.time() * 1000)
        self._save()
        return True

    def disable(self, job_id: str) -> bool:
        """Disable a job. Returns True if the job existed."""
        job = self.get(job_id)
        if not job:
            return False
        job['enabled'] = False
        job['updatedAtMs'] = int(time.time() * 1000)
        self._save()
        return True

    # ------------------------------------------------------------------
    # Execution
    # ------------------------------------------------------------------

    def run(self, job_id: str, timeout_ms: int = 30000) -> dict:
        """
        Run a job now. During Phase 1 this forwards to openclaw — in
        Week 5 we replace this with native execution via kali_gateway.
        """
        job = self.get(job_id)
        if not job:
            return {'ok': False, 'error': f'Job not found: {job_id}'}

        if not OPENCLAW_BIN.exists():
            return {
                'ok': False,
                'error': 'Native execution not yet implemented; '
                         'openclaw binary not found',
            }

        result = subprocess.run(
            [str(OPENCLAW_BIN), 'cron', 'run', job_id,
             '--timeout', str(timeout_ms)],
            capture_output=True,
            text=True,
            timeout=(timeout_ms / 1000) + 10,
        )
        return {
            'ok': result.returncode == 0,
            'stdout': result.stdout,
            'stderr': result.stderr,
            'returncode': result.returncode,
            '_via': 'openclaw (transitional)',
        }

    def runs_history(self, job_id: Optional[str] = None, limit: int = 50) -> list:
        """
        Return recent run records. Reads from legacy ~/.openclaw/cron/runs/
        during Phase 1. In Week 5 we'll move this to ~/.kali/cron/runs/.
        """
        runs_dir = LEGACY_RUNS_DIR if LEGACY_RUNS_DIR.exists() else NATIVE_RUNS_DIR
        if not runs_dir.exists():
            return []

        results = []
        # Runs are in JSONL files per job
        for f in sorted(runs_dir.glob('*.jsonl'), reverse=True):
            if job_id and f.stem != job_id:
                continue
            try:
                with f.open('r') as fh:
                    for line in fh:
                        line = line.strip()
                        if not line:
                            continue
                        try:
                            results.append(json.loads(line))
                        except json.JSONDecodeError:
                            continue
            except OSError:
                continue
            if len(results) >= limit:
                break
        # Sort by timestamp descending
        results.sort(key=lambda r: r.get('startedAtMs', 0), reverse=True)
        return results[:limit]


# ----------------------------------------------------------------------
# Schedule parsing helpers
# ----------------------------------------------------------------------

def parse_schedule(s: str) -> dict:
    """
    Parse a schedule string into the dict form OpenClaw expects.

    Accepted formats:
      'every 30m', 'every 2h', 'every 45s'
      'cron 0 9 * * *'        (5 fields)
      'at 2026-05-15T12:00:00.000Z'
      Plain 5-field crontab: '0 9 * * *'

    Note: OpenClaw stores 'every' schedules as 'everyMs' (milliseconds).
    """
    s = s.strip()
    parts = s.split(None, 1)

    if parts[0] == 'every' and len(parts) == 2:
        val = parts[1].strip()
        multiplier = 1
        if val.endswith('s'):
            val, multiplier = val[:-1], 1
        elif val.endswith('m'):
            val, multiplier = val[:-1], 60
        elif val.endswith('h'):
            val, multiplier = val[:-1], 3600
        elif val.endswith('d'):
            val, multiplier = val[:-1], 86400
        try:
            seconds = int(val) * multiplier
        except ValueError:
            raise ValueError(f'Invalid duration: {parts[1]}')
        return {'kind': 'every', 'everyMs': seconds * 1000}

    if parts[0] == 'cron' and len(parts) == 2:
        return {'kind': 'cron', 'expr': parts[1].strip()}

    if parts[0] == 'at' and len(parts) == 2:
        return {'kind': 'at', 'at': parts[1].strip()}

    # Plain 5-field crontab expression
    if len(s.split()) == 5:
        return {'kind': 'cron', 'expr': s}

    raise ValueError(f'Unrecognized schedule: {s!r}')


def describe_schedule(sched: dict) -> str:
    """Human-readable schedule description."""
    kind = sched.get('kind')
    if kind == 'cron':
        return f'cron: {sched.get("expr", "?")}'
    if kind == 'every':
        # OpenClaw uses everyMs; older/alternative forms may use every (seconds)
        if 'everyMs' in sched:
            sec = int(sched['everyMs'] / 1000)
        else:
            sec = int(sched.get('every', 0))
        if sec >= 86400 and sec % 86400 == 0:
            return f'every {sec // 86400}d'
        if sec >= 3600 and sec % 3600 == 0:
            return f'every {sec // 3600}h'
        if sec >= 60 and sec % 60 == 0:
            return f'every {sec // 60}m'
        return f'every {sec}s'
    if kind == 'at':
        return f'at: {sched.get("at", "?")}'
    return str(sched)


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def cmd_list(cron: KaliCron, args: argparse.Namespace) -> int:
    jobs = cron.list()
    if args.json:
        # Mirror OpenClaw's --json output shape
        out = {
            'jobs': jobs,
            'total': len(jobs),
            'offset': 0,
            'limit': len(jobs),
            'hasMore': False,
            'nextOffset': None,
        }
        print(json.dumps(out, indent=2))
        return 0
    # Human output
    if not jobs:
        print('(no jobs)')
        return 0
    print(f'{"ID":40} {"Name":35} {"Schedule":25} {"Enabled":8} {"Last":10}')
    print('-' * 120)
    for j in jobs:
        enabled = 'yes' if j.get('enabled') else 'no'
        last = j.get('state', {}).get('lastStatus') or 'never'
        sched = describe_schedule(j.get('schedule', {}))
        print(f'{j.get("id", "?")[:38]:40} {j.get("name", "?")[:33]:35} {sched[:23]:25} {enabled:8} {last:10}')
    return 0


def cmd_get(cron: KaliCron, args: argparse.Namespace) -> int:
    job = cron.get(args.id) or cron.find_by_name(args.id)
    if not job:
        print(f'Not found: {args.id}', file=sys.stderr)
        return 1
    print(json.dumps(job, indent=2))
    return 0


def cmd_add(cron: KaliCron, args: argparse.Namespace) -> int:
    schedule = parse_schedule(args.schedule)
    job = cron.add(
        name=args.name,
        schedule=schedule,
        message=args.message,
        description=args.description or '',
        thinking=args.thinking,
        delivery_mode=args.delivery_mode,
        delivery_channel=args.delivery_channel,
        enabled=not args.disabled,
    )
    print(json.dumps(job, indent=2))
    return 0


def cmd_edit(cron: KaliCron, args: argparse.Namespace) -> int:
    updates = {}
    if args.name is not None:
        updates['name'] = args.name
    if args.description is not None:
        updates['description'] = args.description
    if args.enable:
        updates['enabled'] = True
    if args.disable:
        updates['enabled'] = False
    if args.schedule is not None:
        updates['schedule'] = parse_schedule(args.schedule)
    if args.message is not None:
        updates['message'] = args.message
    if args.thinking is not None:
        updates['thinking'] = args.thinking

    job = cron.edit(args.id, **updates)
    if not job:
        print(f'Not found: {args.id}', file=sys.stderr)
        return 1
    print(json.dumps(job, indent=2))
    return 0


def cmd_rm(cron: KaliCron, args: argparse.Namespace) -> int:
    if cron.remove(args.id):
        print(f'Removed {args.id}')
        return 0
    print(f'Not found: {args.id}', file=sys.stderr)
    return 1


def cmd_enable(cron: KaliCron, args: argparse.Namespace) -> int:
    if cron.enable(args.id):
        print(f'Enabled {args.id}')
        return 0
    print(f'Not found: {args.id}', file=sys.stderr)
    return 1


def cmd_disable(cron: KaliCron, args: argparse.Namespace) -> int:
    if cron.disable(args.id):
        print(f'Disabled {args.id}')
        return 0
    print(f'Not found: {args.id}', file=sys.stderr)
    return 1


def cmd_run(cron: KaliCron, args: argparse.Namespace) -> int:
    result = cron.run(args.id, timeout_ms=args.timeout)
    print(json.dumps(result, indent=2))
    return 0 if result.get('ok') else 1


def cmd_runs(cron: KaliCron, args: argparse.Namespace) -> int:
    history = cron.runs_history(job_id=args.id, limit=args.limit)
    print(json.dumps(history, indent=2))
    return 0


def cmd_status(cron: KaliCron, args: argparse.Namespace) -> int:
    jobs = cron.list()
    enabled = sum(1 for j in jobs if j.get('enabled'))
    disabled = len(jobs) - enabled
    print(f'Total jobs: {len(jobs)}')
    print(f'Enabled:    {enabled}')
    print(f'Disabled:   {disabled}')
    print(f'Jobs file:  {cron.jobs_file}')
    mode = 'legacy (OpenClaw scheduler)' if cron.jobs_file == LEGACY_JOBS_FILE else 'native'
    print(f'Mode:       {mode}')
    return 0


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog='kali cron',
                                     description='Native cron manager.')
    sub = parser.add_subparsers(dest='subcommand', required=True)

    p_list = sub.add_parser('list', help='List all cron jobs')
    p_list.add_argument('--json', action='store_true')
    p_list.set_defaults(func=cmd_list)

    p_get = sub.add_parser('get', help='Show one job as JSON')
    p_get.add_argument('id')
    p_get.set_defaults(func=cmd_get)

    p_add = sub.add_parser('add', help='Add a new cron job')
    p_add.add_argument('--name', required=True)
    p_add.add_argument('--schedule', required=True,
                       help='e.g. "every 30m", "cron 0 9 * * *", or raw crontab')
    p_add.add_argument('--message', required=True)
    p_add.add_argument('--description', default='')
    p_add.add_argument('--thinking', default='medium',
                       choices=['low', 'medium', 'high'])
    p_add.add_argument('--delivery-mode', default='none')
    p_add.add_argument('--delivery-channel', default='last')
    p_add.add_argument('--disabled', action='store_true')
    p_add.set_defaults(func=cmd_add)

    p_edit = sub.add_parser('edit', help='Edit a cron job')
    p_edit.add_argument('id')
    p_edit.add_argument('--name')
    p_edit.add_argument('--description')
    p_edit.add_argument('--enable', action='store_true')
    p_edit.add_argument('--disable', action='store_true')
    p_edit.add_argument('--schedule')
    p_edit.add_argument('--message')
    p_edit.add_argument('--thinking', choices=['low', 'medium', 'high'])
    p_edit.set_defaults(func=cmd_edit)

    p_rm = sub.add_parser('rm', help='Remove a cron job')
    p_rm.add_argument('id')
    p_rm.set_defaults(func=cmd_rm)

    p_enable = sub.add_parser('enable', help='Enable a job')
    p_enable.add_argument('id')
    p_enable.set_defaults(func=cmd_enable)

    p_disable = sub.add_parser('disable', help='Disable a job')
    p_disable.add_argument('id')
    p_disable.set_defaults(func=cmd_disable)

    p_run = sub.add_parser('run', help='Run a cron job now')
    p_run.add_argument('id')
    p_run.add_argument('--timeout', type=int, default=30000, help='ms')
    p_run.set_defaults(func=cmd_run)

    p_runs = sub.add_parser('runs', help='Show run history')
    p_runs.add_argument('--id', help='Filter by job id')
    p_runs.add_argument('--limit', type=int, default=50)
    p_runs.set_defaults(func=cmd_runs)

    p_status = sub.add_parser('status', help='Show scheduler status')
    p_status.set_defaults(func=cmd_status)

    return parser


def main(argv: Optional[list] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    cron = KaliCron()
    return args.func(cron, args)


if __name__ == '__main__':
    sys.exit(main())
