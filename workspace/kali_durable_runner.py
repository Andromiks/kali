#!/usr/bin/env python3
"""
KALI DURABLE RUNNER — Wrapper for bg_run.sh that reports back to DurableTaskManager
====================================================================================
Called by bg_task_watcher.sh via the durable task system.
Executes the actual command, catches failures, and reports success/failure
back to the durable task manager for retry handling.

Usage (called automatically, not manually):
    python3 kali_durable_runner.py --task-id dtask_abc123 -- nmap -sV 192.168.0.0/24
"""

import subprocess
import sys
import os
import json
import argparse
from pathlib import Path

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
sys.path.insert(0, str(WORKSPACE))

from kali_durable_tasks import DurableTaskManager


def main():
    # Parse args: everything after -- is the command
    parser = argparse.ArgumentParser()
    parser.add_argument('--task-id', required=True)
    args, remaining = parser.parse_known_args()

    # Strip leading '--' if present
    if remaining and remaining[0] == '--':
        remaining = remaining[1:]

    command = ' '.join(remaining)
    task_id = args.task_id
    dtm = DurableTaskManager()

    try:
        # Run the command
        result = subprocess.run(
            command, shell=True,
            capture_output=True, text=True,
            timeout=3600  # 1 hour max per attempt
        )

        output = result.stdout
        if result.stderr:
            output += "\n--- STDERR ---\n" + result.stderr

        # Truncate large output
        if len(output) > 20000:
            output = output[:20000] + "\n\n[...truncated at 20KB...]"

        if result.returncode == 0:
            dtm.complete(task_id, result=output, success=True)
        else:
            dtm.complete(task_id,
                         result=f"Exit code {result.returncode}\n{output}",
                         success=False)

    except subprocess.TimeoutExpired:
        dtm.complete(task_id, result="Task timed out after 1 hour", success=False)

    except Exception as e:
        dtm.complete(task_id, result=f"Runner error: {str(e)}", success=False)


if __name__ == '__main__':
    main()
