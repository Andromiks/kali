#!/usr/bin/env python3
"""
kali_settings.py — Minimal Python settings reader for Kali daemons.

Wave 6 of github-publishable-onboarding.

Daemons (kali_curiosity.py, kali_skill_compiler.py, kali_telegram.py, etc.)
import this module to read the same configuration the dashboard writes.

Public API:
    get(key, default=None)   Read dotted-key from settings.json,
                             fall back to secrets.json if not found in settings.
    reload()                 Drop internal cache (no-op currently — reserved).

Both files are read every time `get()` is called. Daemons are short-lived
cron processes and re-read on every tick, so disk reads stay cheap.
No external dependencies beyond the Python stdlib.

Examples:
    from kali_settings import get
    SEARXNG = get('services.searxng.base_url', 'http://127.0.0.1:8888')
    OPENAI_KEY = get('ai_providers.openai.api_key', '')
    OLLAMA_HOST = get('services.embeddings.base_url', 'http://127.0.0.1:11434')
"""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

# Resolve settings/secrets paths relative to this file so daemons work on
# any install location (Master's dev box, fresh-install VMs, GitHub clones).
# Layout: workspace/_kali_independence/core/kali_settings.py
#   ../../dashboard/  →  workspace/dashboard/
_HERE = Path(__file__).resolve().parent
_DASHBOARD = (_HERE.parent.parent / "dashboard").resolve()

SETTINGS_PATH = _DASHBOARD / "settings.json"
SECRETS_PATH  = _DASHBOARD / "secrets.json"
SETTINGS_EXAMPLE_PATH = _DASHBOARD / "settings.example.json"

# Defense-in-depth: if for some reason the relative resolution misses the
# directory (e.g. the file was copied somewhere unexpected), fall back to the
# legacy absolute path Master's dev box uses.
if not _DASHBOARD.is_dir():
    _LEGACY = Path("/home/kali/.openclaw/workspace/dashboard")
    if _LEGACY.is_dir():
        SETTINGS_PATH = _LEGACY / "settings.json"
        SECRETS_PATH  = _LEGACY / "secrets.json"
        SETTINGS_EXAMPLE_PATH = _LEGACY / "settings.example.json"


def _safe_load(path: Path) -> dict:
    try:
        return json.loads(path.read_text())
    except FileNotFoundError:
        return {}
    except (json.JSONDecodeError, OSError):
        return {}


def _dotted(cfg: dict, key: str, default: Any = None) -> Any:
    cur: Any = cfg
    for part in key.split("."):
        if not isinstance(cur, dict) or part not in cur:
            return default
        cur = cur[part]
    return cur


def get(key: str, default: Any = None) -> Any:
    """Read a dotted key.

    Order of precedence:
      1. settings.json (non-secret config)
      2. secrets.json  (api keys, passwords, tokens)
      3. settings.example.json (last-resort default for keys absent everywhere
         else — keeps daemons working on a fresh install before user has saved
         anything via the dashboard)
      4. The `default` argument
    """
    val = _dotted(_safe_load(SETTINGS_PATH), key)
    if val is not None:
        return val
    val = _dotted(_safe_load(SECRETS_PATH), key)
    if val is not None:
        return val
    val = _dotted(_safe_load(SETTINGS_EXAMPLE_PATH), key)
    if val is not None:
        return val
    return default


def reload() -> None:
    """Reserved for future caching. Currently a no-op."""
    return None


# Convenience namespaced accessors used by several daemons
def ollama_host_url(default: str = "http://127.0.0.1:11434") -> str:
    """Returns the Ollama URL daemons should hit for general LLM calls.
    Prefers `ai_providers.ollama_host.base_url` when enabled, else local."""
    enabled_host = get("ai_providers.ollama_host.enabled", False)
    if enabled_host:
        return get("ai_providers.ollama_host.base_url", default)
    enabled_local = get("ai_providers.ollama_local.enabled", True)
    if enabled_local:
        return get("ai_providers.ollama_local.base_url", default)
    return default


def searxng_url(default: str = "http://127.0.0.1:8888") -> str:
    return get("services.searxng.base_url", default)


def agent_browser_path(default: str = "/usr/local/bin/agent-browser") -> str:
    return get("services.agent_browser.binary_path", default)


def telegram_bot_token() -> str:
    return get("messaging.telegram.bot_token", "") or ""


def telegram_chat_id() -> str:
    return get("messaging.telegram.chat_id", "") or ""


if __name__ == "__main__":
    # Smoke test: print key configured values
    import sys
    print(f"SETTINGS_PATH: {SETTINGS_PATH} (exists: {SETTINGS_PATH.exists()})")
    print(f"SECRETS_PATH:  {SECRETS_PATH} (exists: {SECRETS_PATH.exists()})")
    print()
    keys = [
        "search.engine_type",
        "search.base_url",
        "services.searxng.base_url",
        "services.embeddings.base_url",
        "services.embeddings.model",
        "services.agent_browser.binary_path",
        "ai_providers.ollama_local.enabled",
        "ai_providers.ollama_local.base_url",
        "messaging.telegram.enabled",
        "security.allow_local_targets",
    ]
    for k in keys:
        v = get(k, "(unset)")
        print(f"  {k:50s} = {v!r}")
    print()
    print(f"ollama_host_url():     {ollama_host_url()}")
    print(f"searxng_url():         {searxng_url()}")
    print(f"agent_browser_path():  {agent_browser_path()}")
    sys.exit(0)
