#!/usr/bin/env python3
"""
KALI CRON JITTER — Deterministic Schedule Obfuscation
======================================================
Applies a consistent, hash-derived offset to every cron job so the schedule
looks organic to an outside observer but remains predictable to Kali.

How it works:
  - SHA256(task_name) → deterministic offset in seconds
  - Offset range: ±10% of interval (for "every N" jobs)
  - Offset range: ±90 seconds (for cron-expression jobs)
  - Same task always gets the same offset — no randomness at runtime
  - "at" (one-shot) jobs are skipped — they're already fired or irrelevant

Usage:
    python3 kali_cron_jitter.py --preview          # Show what would change
    python3 kali_cron_jitter.py --apply            # Apply jitter to all jobs
    python3 kali_cron_jitter.py --reset            # Remove jitter (restore originals)
    python3 kali_cron_jitter.py --status           # Show current jitter state
    python3 kali_cron_jitter.py --check-flag       # Check feature flag before applying
"""

import hashlib
import json
import argparse
import subprocess
import sys
from pathlib import Path
from datetime import datetime

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
OPENCLAW_BIN = '/home/kali/.npm-global/bin/openclaw'
KALI_BIN = '/home/kali/.kali/bin/kali'
JITTER_STATE_FILE = WORKSPACE / 'kali_cron_jitter_state.json'

# Max jitter as fraction of interval for "every" jobs
EVERY_JITTER_FRACTION = 0.10   # ±10%
EVERY_JITTER_MIN_SEC  = 30     # minimum ±30s even for very short intervals
EVERY_JITTER_MAX_SEC  = 600    # cap at ±10 minutes

# Max jitter for cron-expression jobs (minutes offset on the minute field)
CRON_JITTER_MAX_MIN   = 3      # ±3 minutes on cron expressions


def get_jitter_seconds(task_name: str, interval_seconds: int) -> int:
    """
    Derive a deterministic jitter offset from the task name.
    Returns a signed integer (seconds) — same name always gives same result.
    """
    digest = hashlib.sha256(task_name.encode()).hexdigest()
    # Use first 8 hex chars as a 32-bit unsigned int
    raw = int(digest[:8], 16)

    max_jitter = max(
        EVERY_JITTER_MIN_SEC,
        min(int(interval_seconds * EVERY_JITTER_FRACTION), EVERY_JITTER_MAX_SEC)
    )

    # Map raw [0, 2^32) → [-max_jitter, +max_jitter]
    offset = (raw % (2 * max_jitter + 1)) - max_jitter
    return offset


def get_cron_jitter_minutes(task_name: str) -> int:
    """
    Derive a deterministic minute offset for cron-expression jobs.
    Returns a signed integer in [-CRON_JITTER_MAX_MIN, +CRON_JITTER_MAX_MIN].
    """
    digest = hashlib.sha256(task_name.encode()).hexdigest()
    raw = int(digest[:8], 16)
    span = 2 * CRON_JITTER_MAX_MIN + 1
    return (raw % span) - CRON_JITTER_MAX_MIN


def apply_cron_minute_offset(expr: str, offset_minutes: int) -> str:
    """
    Shift the minute field of a cron expression by offset_minutes.
    Handles wrap-around (e.g. minute 1 - 3 = 58, hour adjusted).
    Only modifies the minute field; leaves everything else intact.
    """
    parts = expr.split()
    if len(parts) != 5:
        return expr  # non-standard, leave alone

    minute_field = parts[0]
    hour_field   = parts[1]

    # Only handle simple numeric minute/hour fields
    if not minute_field.lstrip('-').isdigit() or not hour_field.lstrip('-').isdigit():
        return expr

    minute = int(minute_field)
    hour   = int(hour_field)

    new_minute = minute + offset_minutes
    hour_carry = 0

    if new_minute < 0:
        new_minute += 60
        hour_carry = -1
    elif new_minute >= 60:
        new_minute -= 60
        hour_carry = 1

    new_hour = (hour + hour_carry) % 24

    parts[0] = str(new_minute)
    parts[1] = str(new_hour)
    return ' '.join(parts)


def get_jobs() -> list:
    """Fetch all cron jobs from openclaw CLI."""
    result = subprocess.run(
        [KALI_BIN, 'cron', 'list', '--json'],
        capture_output=True, text=True, timeout=15
    )
    if result.returncode != 0:
        print(f"❌ Failed to list cron jobs: {result.stderr.strip()}")
        sys.exit(1)
    try:
        data = json.loads(result.stdout)
        return data.get('jobs', data) if isinstance(data, dict) else data
    except json.JSONDecodeError:
        print(f"❌ Could not parse cron job list")
        sys.exit(1)


def load_jitter_state() -> dict:
    """Load saved jitter state (original schedules before jitter was applied)."""
    if JITTER_STATE_FILE.exists():
        try:
            return json.loads(JITTER_STATE_FILE.read_text())
        except Exception:
            pass
    return {}


def save_jitter_state(state: dict):
    JITTER_STATE_FILE.write_text(json.dumps(state, indent=2))


def check_feature_flag() -> bool:
    """Check if cron_jitter feature flag is enabled in settings.json."""
    settings_path = WORKSPACE / 'dashboard' / 'settings.json'
    if not settings_path.exists():
        return True  # default on if no settings
    try:
        settings = json.loads(settings_path.read_text())
        return bool(settings.get('feature_toggles', {}).get('cron_jitter', True))
    except Exception:
        return True


def compute_jitter_plan(jobs: list) -> list:
    """
    For each jitterable job, compute what the new schedule would be.
    Returns list of dicts: {id, name, kind, original, jittered, offset_desc}
    """
    plan = []
    for job in jobs:
        name     = job.get('name', '')
        job_id   = job.get('id', '')
        schedule = job.get('schedule', {})
        kind     = schedule.get('kind', '')

        if kind == 'at':
            # One-shot jobs — skip
            continue

        if kind == 'every':
            every_ms = schedule.get('everyMs', 0)
            if every_ms <= 0:
                continue
            interval_sec = every_ms // 1000
            offset_sec   = get_jitter_seconds(name, interval_sec)
            new_every_ms = every_ms + (offset_sec * 1000)

            plan.append({
                'id':           job_id,
                'name':         name,
                'kind':         'every',
                'original':     schedule,
                'jittered':     {**schedule, 'everyMs': new_every_ms},
                'offset_desc':  f"{offset_sec:+d}s on {interval_sec}s interval",
            })

        elif kind == 'cron':
            expr   = schedule.get('expr', '')
            tz     = schedule.get('tz', 'America/Toronto')
            offset = get_cron_jitter_minutes(name)
            new_expr = apply_cron_minute_offset(expr, offset)

            if new_expr == expr:
                continue  # no change (complex expression, skip)

            plan.append({
                'id':           job_id,
                'name':         name,
                'kind':         'cron',
                'original':     schedule,
                'jittered':     {'kind': 'cron', 'expr': new_expr, 'tz': tz},
                'offset_desc':  f"{offset:+d} min  [{expr}] → [{new_expr}]",
            })

    return plan


def preview(jobs: list):
    """Print what jitter would be applied without changing anything."""
    plan = compute_jitter_plan(jobs)
    state = load_jitter_state()

    print(f"\n{'─'*60}")
    print(f"  CRON JITTER PREVIEW  ({len(plan)} jobs affected)")
    print(f"{'─'*60}")

    for p in plan:
        already = '✅ applied' if p['id'] in state else '⬜ pending'
        print(f"\n  {p['name']}")
        print(f"    Kind:    {p['kind']}")
        print(f"    Offset:  {p['offset_desc']}")
        print(f"    Status:  {already}")

    skipped = [j for j in jobs if j.get('schedule', {}).get('kind') == 'at']
    if skipped:
        print(f"\n  Skipped (one-shot 'at' jobs): {len(skipped)}")
        for j in skipped:
            print(f"    • {j.get('name', '?')}")

    print(f"\n{'─'*60}\n")


def apply(jobs: list, dry_run: bool = False):
    """Apply jitter to all eligible jobs via kali cron edit."""
    plan = compute_jitter_plan(jobs)
    state = load_jitter_state()

    applied = 0
    skipped = 0

    for p in plan:
        if p['id'] in state:
            print(f"  ⏭️  {p['name']} — already jittered, skipping")
            skipped += 1
            continue

        # Save original before modifying
        state[p['id']] = {
            'name':     p['name'],
            'original': p['original'],
            'applied_at': datetime.now().isoformat(),
        }

        if dry_run:
            print(f"  [DRY RUN] Would jitter: {p['name']}  ({p['offset_desc']})")
            applied += 1
            continue

        # Build kali cron edit command (native, dual-writes to jobs.json)
        if p['kind'] == 'every':
            every_sec = p['jittered']['everyMs'] // 1000
            cmd = [KALI_BIN, 'cron', 'edit', p['id'], '--schedule', f'every {every_sec}s']
        else:
            cmd = [KALI_BIN, 'cron', 'edit', p['id'], '--schedule', f'cron {p["jittered"]["expr"]}']

        result = subprocess.run(cmd, capture_output=True, text=True, timeout=15)
        if result.returncode == 0:
            print(f"  ✅ {p['name']}  ({p['offset_desc']})")
            applied += 1
        else:
            print(f"  ❌ {p['name']} — {result.stderr.strip()}")
            # Don't save state for failed jobs
            del state[p['id']]

    if not dry_run:
        save_jitter_state(state)

    print(f"\n  Applied: {applied}  |  Skipped (already done): {skipped}\n")


def reset(jobs: list):
    """Restore all jobs to their original schedules."""
    state = load_jitter_state()
    if not state:
        print("  ℹ️  No jitter state found — nothing to reset.")
        return

    restored = 0
    for job_id, saved in state.items():
        original = saved.get('original', {})
        name     = saved.get('name', job_id)

        # Use native kali CLI to edit (writes to same jobs.json OpenClaw reads)
        if original.get('kind') == 'every':
            every_sec = original.get('everyMs', 0) // 1000
            cmd = [KALI_BIN, 'cron', 'edit', job_id, '--schedule', f'every {every_sec}s']
        elif original.get('kind') == 'cron':
            cmd = [KALI_BIN, 'cron', 'edit', job_id, '--schedule', f'cron {original.get("expr", "")}']
        else:
            print(f"  ⚠️  Unknown original kind for {name}; skipping")
            continue

        result = subprocess.run(cmd, capture_output=True, text=True, timeout=15)
        if result.returncode == 0:
            print(f"  ✅ Restored: {name}")
            restored += 1
        else:
            print(f"  ❌ Failed to restore {name}: {result.stderr.strip()}")

    # Clear state file
    JITTER_STATE_FILE.unlink(missing_ok=True)
    print(f"\n  Restored: {restored} job(s). Jitter state cleared.\n")


def status():
    """Show current jitter state."""
    state = load_jitter_state()
    if not state:
        print("\n  ℹ️  Jitter has not been applied yet.\n")
        return

    print(f"\n{'─'*60}")
    print(f"  JITTER STATE  ({len(state)} jobs jittered)")
    print(f"{'─'*60}")
    for job_id, saved in state.items():
        print(f"\n  {saved.get('name', job_id)}")
        print(f"    Applied: {saved.get('applied_at', '?')}")
        orig = saved.get('original', {})
        print(f"    Original schedule: {json.dumps(orig)}")
    print(f"\n{'─'*60}\n")


def main():
    parser = argparse.ArgumentParser(description='Kali Cron Jitter — Deterministic schedule obfuscation')
    parser.add_argument('--preview',    action='store_true', help='Show what would change without applying')
    parser.add_argument('--apply',      action='store_true', help='Apply jitter to all eligible cron jobs')
    parser.add_argument('--reset',      action='store_true', help='Restore original schedules')
    parser.add_argument('--status',     action='store_true', help='Show current jitter state')
    parser.add_argument('--check-flag', action='store_true', help='Exit 1 if feature flag is disabled')
    parser.add_argument('--dry-run',    action='store_true', help='With --apply: show changes without executing')
    args = parser.parse_args()

    if args.check_flag:
        enabled = check_feature_flag()
        print(f"cron_jitter feature flag: {'✅ enabled' if enabled else '❌ disabled'}")
        sys.exit(0 if enabled else 1)

    # Feature flag check for apply
    if args.apply and not check_feature_flag():
        print("ℹ️  Cron jitter is disabled via feature flag. Enable it in Settings → Feature Flags first.")
        sys.exit(0)

    jobs = get_jobs()

    if args.preview:
        preview(jobs)
    elif args.apply:
        print(f"\n  Applying cron jitter to {len(jobs)} jobs...\n")
        apply(jobs, dry_run=args.dry_run)
    elif args.reset:
        print(f"\n  Resetting cron jitter...\n")
        reset(jobs)
    elif args.status:
        status()
    else:
        parser.print_help()


if __name__ == '__main__':
    main()
