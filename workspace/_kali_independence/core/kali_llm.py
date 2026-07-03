#!/usr/bin/env python3
"""
kali_llm.py — Native LLM client for Kali.

Purpose: One-shot LLM calls without going through OpenClaw's sessions
         system. Talks directly to Ollama via HTTP.

Supported providers:
  - ollama (local or cloud — via config channels.providers.ollama.baseUrl)

Used by:
  - kali_behavioral_learning.py (analysis prompts)
  - kali_self_model.py (synthesis prompts)
  - Any module needing "ask LLM a question, get answer"

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 3 Day 6
"""

import json
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Optional

# Add core to path
sys.path.insert(0, str(Path(__file__).parent))
from kali_config import KaliConfig  # noqa: E402


# Thinking → temperature mapping
# Mirrors how OpenClaw's --thinking flag behaves
THINKING_TEMPERATURE = {
    'low':    0.2,
    'medium': 0.5,
    'high':   0.8,
}

DEFAULT_TIMEOUT = 120  # seconds
DEFAULT_MAX_TOKENS = 4096


class LLMError(RuntimeError):
    pass


def _ollama_config() -> dict:
    """Read Ollama connection info from Kali config."""
    cfg = KaliConfig()
    base_url = cfg.get('models.providers.ollama.baseUrl',
                       'http://127.0.0.1:11434/v1')
    # Strip trailing /v1 for native Ollama API
    if base_url.endswith('/v1'):
        base_url = base_url[:-3]
    elif base_url.endswith('/v1/'):
        base_url = base_url[:-4]
    model = cfg.get('agents.defaults.model.primary',
                    'ollama/glm-5.2:cloud')
    # Strip 'ollama/' prefix if present (that's an OpenClaw-ism)
    if model.startswith('ollama/'):
        model = model[len('ollama/'):]
    return {
        'base_url': base_url.rstrip('/'),
        'model': model,
    }


def _http_post_json(url: str, body: dict, timeout: float) -> dict:
    data = json.dumps(body).encode('utf-8')
    req = urllib.request.Request(
        url,
        data=data,
        headers={'Content-Type': 'application/json'},
        method='POST',
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            text = resp.read().decode('utf-8')
            return json.loads(text)
    except urllib.error.HTTPError as e:
        body_text = e.read().decode('utf-8', errors='replace')
        raise LLMError(
            f'HTTP {e.code}: {body_text[:500]}'
        ) from e
    except urllib.error.URLError as e:
        raise LLMError(f'Network error: {e.reason}') from e
    except json.JSONDecodeError as e:
        raise LLMError(f'Invalid JSON response: {e}') from e


def call(prompt: str,
         model: Optional[str] = None,
         thinking: str = 'medium',
         system: Optional[str] = None,
         max_tokens: int = DEFAULT_MAX_TOKENS,
         timeout: float = DEFAULT_TIMEOUT,
         temperature: Optional[float] = None) -> str:
    """
    Send a prompt to the LLM and return the response text.

    Args:
        prompt: the user prompt
        model: model name (e.g. 'glm-5.2:cloud') or None for default
        thinking: 'low', 'medium', or 'high' — maps to temperature
        system: optional system prompt
        max_tokens: max tokens to generate
        timeout: seconds before giving up
        temperature: override thinking→temp mapping

    Returns:
        The response text (stripped).

    Raises:
        LLMError on failure.
    """
    cfg = _ollama_config()
    model_name = model or cfg['model']
    temp = temperature if temperature is not None else \
        THINKING_TEMPERATURE.get(thinking, 0.5)

    messages = []
    if system:
        messages.append({'role': 'system', 'content': system})
    messages.append({'role': 'user', 'content': prompt})

    payload = {
        'model': model_name,
        'messages': messages,
        'stream': False,
        'options': {
            'temperature': temp,
            'num_predict': max_tokens,
        },
    }

    url = f"{cfg['base_url']}/api/chat"
    result = _http_post_json(url, payload, timeout)

    # Ollama /api/chat returns {message: {role: assistant, content: "..."}}
    msg = result.get('message') or {}
    content = msg.get('content', '')
    return content.strip()


def stream(prompt: str,
           model: Optional[str] = None,
           thinking: str = 'medium',
           system: Optional[str] = None,
           max_tokens: int = DEFAULT_MAX_TOKENS,
           timeout: float = DEFAULT_TIMEOUT,
           temperature: Optional[float] = None):
    """
    Stream a response from the LLM as chunks arrive.

    Yields strings (incremental content tokens). Caller accumulates.

    Same args as call(). Uses Ollama's stream=True on /api/chat.
    """
    cfg = _ollama_config()
    model_name = model or cfg['model']
    temp = temperature if temperature is not None else \
        THINKING_TEMPERATURE.get(thinking, 0.5)

    messages = []
    if system:
        messages.append({'role': 'system', 'content': system})
    messages.append({'role': 'user', 'content': prompt})

    payload = {
        'model': model_name,
        'messages': messages,
        'stream': True,
        'options': {
            'temperature': temp,
            'num_predict': max_tokens,
        },
    }

    url = f"{cfg['base_url']}/api/chat"
    data = json.dumps(payload).encode('utf-8')
    req = urllib.request.Request(
        url,
        data=data,
        headers={'Content-Type': 'application/json'},
        method='POST',
    )

    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            # Ollama streams newline-delimited JSON
            for raw_line in resp:
                line = raw_line.strip()
                if not line:
                    continue
                try:
                    chunk = json.loads(line)
                except json.JSONDecodeError:
                    continue
                # Each chunk has {message: {role, content}} with incremental content
                msg = chunk.get('message') or {}
                content = msg.get('content', '')
                if content:
                    yield content
                if chunk.get('done'):
                    break
    except urllib.error.HTTPError as e:
        body_text = e.read().decode('utf-8', errors='replace')
        raise LLMError(f'HTTP {e.code}: {body_text[:500]}') from e
    except urllib.error.URLError as e:
        raise LLMError(f'Network error: {e.reason}') from e


def call_json(prompt: str, **kwargs) -> Any:
    """
    Call LLM and parse response as JSON.

    Returns the parsed object, or raises LLMError if parsing fails.
    """
    text = call(prompt, **kwargs)
    # Try to extract JSON from a code fence first
    import re
    fence = re.search(r'```(?:json)?\s*(.*?)\s*```', text, re.DOTALL)
    if fence:
        text = fence.group(1).strip()
    # Try direct parse, fallback to finding the first {...}
    try:
        return json.loads(text)
    except json.JSONDecodeError:
        brace = re.search(r'(\{[\s\S]*\}|\[[\s\S]*\])', text)
        if brace:
            try:
                return json.loads(brace.group(1))
            except json.JSONDecodeError as e:
                raise LLMError(f'Could not parse JSON: {e}; raw: {text[:300]}')
        raise LLMError(f'Response had no JSON: {text[:300]}')


# ----------------------------------------------------------------------
# CLI
# ----------------------------------------------------------------------

def main(argv: Optional[list] = None) -> int:
    import argparse
    parser = argparse.ArgumentParser(
        prog='kali llm',
        description='Native LLM client for Kali.',
    )
    parser.add_argument('prompt', nargs='?',
                        help='Prompt text (or read from stdin if omitted)')
    parser.add_argument('--model',
                        help='Model override (e.g. glm-5.2:cloud)')
    parser.add_argument('--thinking', default='medium',
                        choices=['low', 'medium', 'high'])
    parser.add_argument('--system', help='System prompt')
    parser.add_argument('--json', action='store_true',
                        help='Parse response as JSON and pretty-print')
    parser.add_argument('--timeout', type=float, default=DEFAULT_TIMEOUT)
    parser.add_argument('--temperature', type=float,
                        help='Override thinking→temp mapping')
    args = parser.parse_args(argv)

    prompt = args.prompt
    if not prompt:
        prompt = sys.stdin.read().strip()
    if not prompt:
        print('Error: no prompt provided', file=sys.stderr)
        return 2

    try:
        if args.json:
            result = call_json(
                prompt, model=args.model, thinking=args.thinking,
                system=args.system, timeout=args.timeout,
                temperature=args.temperature,
            )
            print(json.dumps(result, indent=2))
        else:
            result = call(
                prompt, model=args.model, thinking=args.thinking,
                system=args.system, timeout=args.timeout,
                temperature=args.temperature,
            )
            print(result)
    except LLMError as e:
        print(f'Error: {e}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
