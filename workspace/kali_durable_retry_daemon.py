#!/usr/bin/env python3
"""
KALI DURABLE RETRY DAEMON — Processes pending retries on schedule
==================================================================
Runs as a lightweight loop (or via cron) to check for tasks
that are due for retry and dispatches them.

Can run standalone or be called from kali_autonomous_core.py.

Usage:
    # Standalone daemon (checks every 15 seconds)
    python3 kali_durable_retry_daemon.py

    # Single check (for cron or autonomous core)
    python3 kali_durable_retry_daemon.py --once
"""

import sys
import time
import argparse
from pathlib import Path

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
sys.path.insert(0, str(WORKSPACE))

from kali_durable_tasks import DurableTaskManager


def run_once():
    dtm = DurableTaskManager()
    count = dtm.process_retries()
    return count


def run_daemon(interval=15):
    print(f"🔁 Durable retry daemon started (checking every {interval}s)")
    dtm = DurableTaskManager()
    while True:
        try:
            count = dtm.process_retries()
            if count:
                print(f"  Dispatched {count} retry(s)")
        except Exception as e:
            print(f"  Error: {e}")
        time.sleep(interval)


def main():
    parser = argparse.ArgumentParser(description='Kali Durable Retry Daemon')
    parser.add_argument('--once', action='store_true', help='Single check then exit')
    parser.add_argument('--interval', type=int, default=15, help='Check interval in seconds')
    args = parser.parse_args()

    if args.once:
        count = run_once()
        if count:
            print(f"🔁 Dispatched {count} retry(s)")
        sys.exit(0)
    else:
        run_daemon(args.interval)


if __name__ == '__main__':
    main()
