#!/usr/bin/env python3
"""
kali_agent.py — Native agent turn loop for Kali.

Purpose: Execute one agent turn. Replaces OpenClaw's session/agent
         machinery for cron jobs and CLI-triggered tasks.

Flow:
  1. Load context (SOUL.md, IDENTITY_CORE.md, PERSONALITY_CONFIG.md)
  2. Send prompt to LLM via kali_llm
  3. Extract [CMD]...[/CMD] or shell commands from response
  4. Execute those commands (bounded by approvals)
  5. Feed results back to LLM if follow-up is needed (up to N iterations)
  6. Append full turn to the target session via kali_sessions

Used by:
  - kali_cron_runner.py (cron job execution)
  - kali agent CLI command (manual one-shot turns)

Keeping this simple: chat2.php handles interactive sessions with full
tool UI. This module handles headless/cron turns — less feature-rich
but complete enough for all current cron jobs.

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 5
"""

import argparse
import json
import os
import re
import subprocess
import sys
import time
from pathlib import Path
from typing import Any, Optional

# Add core to path
sys.path.insert(0, str(Path(__file__).parent))
from kali_config import KaliConfig  # noqa: E402
from kali_paths import (  # noqa: E402
    WORKSPACE, SOUL_MD, IDENTITY_CORE_MD, PERSONALITY_CONFIG_MD,
)
import kali_llm  # noqa: E402
import kali_sessions  # noqa: E402


# ----------------------------------------------------------------------
# Context loading
# ----------------------------------------------------------------------

def _read_if_exists(path: Path, max_chars: int = 20000) -> str:
    if not path.exists():
        return ''
    try:
        text = path.read_text(errors='replace')
        if len(text) > max_chars:
            text = text[:max_chars] + '\n... [truncated]'
        return text
    except OSError:
        return ''


def build_system_prompt(include_personality: bool = True,
                        include_identity: bool = True,
                        include_soul: bool = True) -> str:
    """Build the system prompt from Kali's identity files."""
    parts = []
    if include_identity and IDENTITY_CORE_MD.exists():
        parts.append('--- IDENTITY_CORE ---')
        parts.append(_read_if_exists(IDENTITY_CORE_MD))
    if include_soul and SOUL_MD.exists():
        parts.append('\n--- SOUL ---')
        parts.append(_read_if_exists(SOUL_MD))
    if include_personality and PERSONALITY_CONFIG_MD.exists():
        parts.append('\n--- PERSONALITY ---')
        parts.append(_read_if_exists(PERSONALITY_CONFIG_MD, max_chars=8000))
    return '\n\n'.join(parts)


# ----------------------------------------------------------------------
# Command extraction
# ----------------------------------------------------------------------

# CMD-tag pattern (Kali's convention for explicit tool calls in cron prompts)
CMD_TAG_RE = re.compile(r'\[CMD\](.*?)\[/CMD\]', re.DOTALL)
# "Run:" line pattern (used in cron prompts)
RUN_LINE_RE = re.compile(r'^\s*Run:\s*(.+)$', re.MULTILINE)


def extract_commands(text: str) -> list[str]:
    """Extract shell commands from an LLM response."""
    commands = []
    for m in CMD_TAG_RE.findall(text):
        cmd = m.strip()
        if cmd:
            commands.append(cmd)
    # Prompts sometimes use plain "Run: <command>" lines
    for m in RUN_LINE_RE.findall(text):
        cmd = m.strip()
        # Strip trailing punctuation that isn't shell-relevant
        cmd = cmd.rstrip('.;,')
        if cmd and cmd not in commands:
            commands.append(cmd)
    return commands


# ----------------------------------------------------------------------
# Command execution
# ----------------------------------------------------------------------

DEFAULT_CMD_TIMEOUT = 120  # seconds per command
MAX_OUTPUT_PER_CMD = 8000   # truncate long outputs

GUARD_SCRIPT = Path('/home/kali/.openclaw/workspace/kali_metacognition.py')
GUARD_TIMEOUT = 6


def check_command_guards(cmd: str) -> dict:
    """
    Wave 1.2 — Run LessonEnforcer.check_command via the Python module's CLI.
    Returns dict with safe/blocks/warnings/suggestions, or {} on any error.
    Never raises. Designed to be a fast advisory layer.
    """
    if not GUARD_SCRIPT.exists():
        return {}
    try:
        result = subprocess.run(
            ['python3', str(GUARD_SCRIPT), '--check', cmd, '--json'],
            capture_output=True, timeout=GUARD_TIMEOUT,
        )
        if result.returncode != 0:
            return {}
        out = result.stdout.decode('utf-8', errors='replace').strip()
        if not out:
            return {}
        import json as _json
        data = _json.loads(out)
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def execute_command(cmd: str, timeout: int = DEFAULT_CMD_TIMEOUT,
                    cwd: Optional[Path] = None,
                    skip_guard: bool = False) -> dict:
    """
    Run a shell command, capture output.

    Wave 1.2: runs LessonEnforcer guard check before exec. If a 'block'
    fires, returns immediately without executing — Kali sees the block
    in tool-result form and can revise on the next turn.

    Returns: {cmd, exit_code, stdout, stderr, duration, [guard_*]}
    """
    # Guard check
    guard_warnings: list[str] = []
    guard_suggestions: list[str] = []
    if not skip_guard:
        guard = check_command_guards(cmd)
        if guard:
            guard_warnings = guard.get('warnings') or []
            guard_suggestions = guard.get('suggestions') or []
            if not guard.get('safe', True) and guard.get('blocks'):
                blocks = guard['blocks']
                return {
                    'cmd': cmd,
                    'exit_code': 1,
                    'stdout': '',
                    'stderr': '🛡️ GUARD BLOCKED: ' + '; '.join(blocks)[:1000],
                    'duration': 0.0,
                    'guard_blocked': True,
                    'guard_blocks': blocks,
                    'guard_warnings': guard_warnings,
                    'guard_suggestions': guard_suggestions,
                }

    start = time.time()
    try:
        result = subprocess.run(
            cmd,
            shell=True,
            capture_output=True,
            text=True,
            timeout=timeout,
            cwd=str(cwd) if cwd else str(WORKSPACE),
        )
        duration = time.time() - start
        stdout = result.stdout[:MAX_OUTPUT_PER_CMD]
        stderr = result.stderr[:MAX_OUTPUT_PER_CMD]
        if len(result.stdout) > MAX_OUTPUT_PER_CMD:
            stdout += f'\n... [truncated, total {len(result.stdout)} bytes]'
        if len(result.stderr) > MAX_OUTPUT_PER_CMD:
            stderr += f'\n... [truncated, total {len(result.stderr)} bytes]'
        return {
            'cmd': cmd,
            'exit_code': result.returncode,
            'stdout': stdout,
            'stderr': stderr,
            'duration': round(duration, 2),
            'guard_warnings': guard_warnings,
            'guard_suggestions': guard_suggestions,
        }
    except subprocess.TimeoutExpired:
        return {
            'cmd': cmd,
            'exit_code': -1,
            'stdout': '',
            'stderr': f'TIMEOUT after {timeout}s',
            'duration': timeout,
            'guard_warnings': guard_warnings,
            'guard_suggestions': guard_suggestions,
        }
    except Exception as e:
        return {
            'cmd': cmd,
            'exit_code': -2,
            'stdout': '',
            'stderr': f'Execution error: {e}',
            'duration': round(time.time() - start, 2),
            'guard_warnings': guard_warnings,
            'guard_suggestions': guard_suggestions,
        }


def format_command_results(results: list[dict],
                           include_full_output: bool = True) -> str:
    """Format a batch of command results as text for the LLM."""
    parts = []
    for r in results:
        parts.append(f"$ {r['cmd']}")
        parts.append(f"(exit {r['exit_code']}, {r['duration']}s)")
        if include_full_output and r['stdout']:
            parts.append(r['stdout'].rstrip())
        if r['stderr']:
            parts.append(f"STDERR: {r['stderr'].rstrip()}")
        parts.append('')
    return '\n'.join(parts)


# ----------------------------------------------------------------------
# Agent turn
# ----------------------------------------------------------------------

def run_turn(message: str,
             session_id: Optional[str] = None,
             thinking: str = 'medium',
             model: Optional[str] = None,
             execute_commands_flag: bool = True,
             max_iterations: int = 1,
             llm_timeout: float = 120.0,
             cmd_timeout: int = DEFAULT_CMD_TIMEOUT,
             silent: bool = False,
             history_limit: int = 20) -> dict:
    """
    Run a single agent turn.

    Args:
        message: the user prompt (cron message or CLI input)
        session_id: session to write to (creates new if None)
        thinking: 'low', 'medium', or 'high'
        model: model override
        execute_commands_flag: whether to execute [CMD] tags / Run: lines
        max_iterations: 1 = single LLM response. >1 = feed command results
                        back and ask LLM again (agentic mode, bounded)
        silent: suppress stdout logging during execution
        history_limit: how many prior messages from the session to include
                       as conversation context (0 = fresh each turn)

    Returns:
        dict summary of what happened
    """
    # Create session if needed
    if session_id is None:
        session_id = 'cron_' + time.strftime('%Y%m%d_%H%M%S')
    turn_id = f'turn_{int(time.time() * 1000)}'

    if not silent:
        print(f'[agent] session={session_id} turn={turn_id}', file=sys.stderr)

    # Build system prompt
    system_prompt = build_system_prompt()

    # Build conversation context from prior session messages
    prior_history = []
    if history_limit > 0:
        try:
            prior = kali_sessions.history(session_id, limit=history_limit)
            # Filter out tool outputs — they're noisy and already in context
            # Also strip the `[Telegram Foo (id)]` prefix from user messages
            # so the LLM sees clean conversation
            import re as _re
            for m in prior:
                role = m.get('role')
                content = m.get('content', '')
                if role == 'user':
                    # Strip telegram marker prefix
                    content = _re.sub(
                        r'^\[Telegram [^\]]+\]\s*', '', content
                    )
                    content = _re.sub(
                        r'^\[Telegram \(inbound summary\)\]\s*', '', content
                    )
                if role in ('user', 'assistant') and content.strip():
                    prior_history.append({
                        'role': role,
                        'content': content.strip(),
                    })
        except Exception as e:
            if not silent:
                print(f'[agent] history load failed: {e}', file=sys.stderr)

    # Write user message to session (AFTER loading history — the current
    # message is passed separately to the LLM, not doubled up)
    kali_sessions.append_message(session_id, role='user', content=message,
                                 create_if_missing=True)

    iterations = []
    current_prompt = message
    all_commands = []

    for iteration in range(max_iterations):
        if not silent:
            print(f'[agent] LLM iteration {iteration + 1}/{max_iterations} '
                  f'(history={len(prior_history)} msgs)',
                  file=sys.stderr)

        try:
            # Pass history via a combined conversation format
            # (kali_llm.call only takes system+prompt — extend by prepending)
            if prior_history:
                # Format: "History:\n[role]: text\n...\n\nCurrent message: ..."
                history_block = '\n'.join([
                    f'[{m["role"]}]: {m["content"]}'
                    for m in prior_history
                ])
                full_prompt = (
                    f'--- Previous conversation with Master ---\n'
                    f'{history_block}\n'
                    f'--- End of history ---\n\n'
                    f'Master just said: {current_prompt}'
                )
            else:
                full_prompt = current_prompt

            response = kali_llm.call(
                full_prompt,
                system=system_prompt,
                thinking=thinking,
                model=model,
                timeout=llm_timeout,
            )
        except kali_llm.LLMError as e:
            if not silent:
                print(f'[agent] LLM error: {e}', file=sys.stderr)
            return {
                'session_id': session_id,
                'turn_id': turn_id,
                'status': 'llm_error',
                'error': str(e),
                'iterations': iterations,
            }

        # Write assistant response to session
        kali_sessions.append_message(session_id, role='assistant',
                                     content=response)

        iteration_record = {
            'iteration': iteration + 1,
            'response_preview': response[:500],
            'response_length': len(response),
            'commands': [],
        }

        # Extract commands
        commands = extract_commands(response)
        iteration_record['commands_found'] = len(commands)

        if not execute_commands_flag or not commands:
            iterations.append(iteration_record)
            break

        # Execute each command
        results = []
        for cmd in commands:
            if not silent:
                print(f'[agent] exec: {cmd[:80]}', file=sys.stderr)
            r = execute_command(cmd, timeout=cmd_timeout)
            results.append(r)
            iteration_record['commands'].append({
                'cmd': cmd[:200],
                'exit_code': r['exit_code'],
                'duration': r['duration'],
            })

        all_commands.extend(results)
        iterations.append(iteration_record)

        # If more iterations allowed, feed results back to LLM
        if iteration + 1 < max_iterations:
            results_text = format_command_results(results)
            follow_up = (
                f'Here are the results from the commands you ran:\n\n'
                f'{results_text}\n\n'
                f'Continue with the task or summarize if done.'
            )
            kali_sessions.append_message(
                session_id, role='tool', content=results_text,
            )
            current_prompt = follow_up
        # For single iteration, also append tool results as a tool message
        else:
            if results:
                kali_sessions.append_message(
                    session_id, role='tool',
                    content=format_command_results(results),
                )

    return {
        'session_id': session_id,
        'turn_id': turn_id,
        'status': 'ok',
        'iterations': iterations,
        'total_commands_executed': len(all_commands),
    }


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def cmd_run(args: argparse.Namespace) -> int:
    # Read message from argument or stdin
    if args.message:
        message = args.message
    else:
        message = sys.stdin.read().strip()
    if not message:
        print('Error: no message provided', file=sys.stderr)
        return 2

    result = run_turn(
        message=message,
        session_id=args.session,
        thinking=args.thinking,
        model=args.model,
        execute_commands_flag=not args.no_exec,
        max_iterations=args.iterations,
        llm_timeout=args.llm_timeout,
        cmd_timeout=args.cmd_timeout,
        silent=args.silent,
    )
    if args.json:
        print(json.dumps(result, indent=2))
    else:
        print(f"Session: {result['session_id']}")
        print(f"Turn: {result['turn_id']}")
        print(f"Status: {result['status']}")
        if result.get('error'):
            print(f"Error: {result['error']}")
            return 1
        for it in result.get('iterations', []):
            print(f"\nIteration {it['iteration']}:")
            print(f"  Response ({it['response_length']} chars):")
            print(f"  {it['response_preview']}")
            if it.get('commands'):
                print(f"  Commands run: {len(it['commands'])}")
                for c in it['commands']:
                    print(f"    $ {c['cmd'][:80]}  → exit {c['exit_code']}")
    return 0


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog='kali agent',
        description='Native agent turn loop (single-shot, cron-friendly).',
    )
    sub = parser.add_subparsers(dest='subcommand', required=True)

    p_run = sub.add_parser('run', help='Run one agent turn')
    p_run.add_argument('message', nargs='?',
                       help='Prompt text (or stdin if omitted)')
    p_run.add_argument('--session', help='Session id (default: cron_<ts>)')
    p_run.add_argument('--thinking', default='medium',
                       choices=['low', 'medium', 'high'])
    p_run.add_argument('--model', help='LLM model override')
    p_run.add_argument('--no-exec', action='store_true',
                       help='Do not execute extracted commands')
    p_run.add_argument('--iterations', type=int, default=1,
                       help='Max LLM iterations (1 = single response)')
    p_run.add_argument('--llm-timeout', type=float, default=120.0)
    p_run.add_argument('--cmd-timeout', type=int, default=DEFAULT_CMD_TIMEOUT)
    p_run.add_argument('--silent', action='store_true')
    p_run.add_argument('--json', action='store_true',
                       help='Output JSON summary')
    p_run.set_defaults(func=cmd_run)

    return parser


def main(argv: Optional[list] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    return args.func(args)


if __name__ == '__main__':
    sys.exit(main())
