#!/usr/bin/env python3
"""
Helper script for chat2.php self-improvement logging.
Reads arguments from a JSON temp file to avoid shell interpretation
of heredocs and special characters in command strings.

Usage:
    python3 kali_log_helper.py --mode retro   --file /tmp/kali_retro_XXXX
    python3 kali_log_helper.py --mode error   --file /tmp/kali_errlog_XXXX
    python3 kali_log_helper.py --mode fixpair --file /tmp/kali_fix_XXXX
"""
import sys
import os
import json
import subprocess

WORKSPACE = '/home/kali/.openclaw/workspace'
sys.path.insert(0, WORKSPACE)


def main():
    import argparse
    parser = argparse.ArgumentParser()
    parser.add_argument('--mode', required=True, choices=['retro', 'error', 'fixpair'])
    parser.add_argument('--file', required=True)
    args = parser.parse_args()

    tmp_file = args.file
    if not os.path.exists(tmp_file):
        return

    try:
        if args.mode == 'retro':
            d = json.load(open(tmp_file))
            os.unlink(tmp_file)
            retro_script = os.path.join(WORKSPACE, 'kali_task_retrospective.py')
            cmd_args = [
                sys.executable, retro_script,
                '--log', d['cmd'],
                '--exit-code', str(d['exit_code']),
                '--duration', d['duration'],
                '--task-type', 'cmd_single',
                '--channel', d.get('channel', 'chat2'),
                '--output', d['output']
            ]
            if d.get('error'):
                cmd_args += ['--error', d['error']]
            # Wave 1.3 — pass session_id so the skill creator can group by session
            if d.get('session_id'):
                cmd_args += ['--session', d['session_id']]
            subprocess.run(cmd_args, capture_output=True, timeout=30)

        elif args.mode == 'error':
            d = json.load(open(tmp_file))
            os.unlink(tmp_file)
            error_script = os.path.join(WORKSPACE, 'kali_error_memory.py')
            subprocess.run([
                sys.executable, error_script,
                '--log-error', d['output'],
                '--command', d['command']
            ], capture_output=True, timeout=30)

        elif args.mode == 'fixpair':
            cmd_text = open(tmp_file).read()
            os.unlink(tmp_file)
            from kali_error_memory import ErrorMemory
            em = ErrorMemory()
            em.auto_pair_fix(cmd_text, 0)
            em.close()

    except Exception:
        pass  # Non-blocking logger — never crash the dashboard
    finally:
        # Clean up temp file if it still exists
        try:
            os.unlink(tmp_file)
        except OSError:
            pass


if __name__ == '__main__':
    main()
