#!/usr/bin/env python3
"""
KALI MODEL HELPER — Shared model resolution utility
====================================================
Single source of truth for resolving which Ollama model and host to use.

Priority order:
  1. Pinned Model (Autonomous) — behavior.pinned_model in settings.json
     (only if model is set AND fallback_enabled or model is explicitly set)
  2. Default Model — default_model / default_source in settings.json
  3. Built-in fallback — 'glm-5.2:cloud' on local VM

Usage:
    from kali_model_helper import get_model, get_ollama_base

    model, base_url = get_model()
    # → ('glm-5.2:cloud', 'http://127.0.0.1:11434')

    model, base_url = get_model(prefer_pinned=True)
    # → uses pinned model if configured, else default
"""

import json
from pathlib import Path

WORKSPACE     = Path.home() / '.openclaw' / 'workspace'
SETTINGS_PATH = WORKSPACE / 'dashboard' / 'settings.json'

# Built-in last-resort fallback — only used if settings.json is unreadable
_FALLBACK_MODEL  = 'glm-5.2:cloud'
_FALLBACK_SOURCE = 'local'


def _load_settings() -> dict:
    try:
        if SETTINGS_PATH.exists():
            return json.loads(SETTINGS_PATH.read_text())
    except Exception:
        pass
    return {}


def _source_to_base(source: str) -> str:
    if source == 'host':
        return 'http://127.0.0.1:11434'
    return 'http://127.0.0.1:11434'


def get_model(prefer_pinned: bool = True) -> tuple[str, str]:
    """
    Resolve the model and base URL to use for LLM calls.

    Args:
        prefer_pinned: If True, use the Pinned Model (Autonomous) from
                       Settings → Personality when it's configured.
                       Set to False to always use the default model.

    Returns:
        (model_name, base_url)  e.g. ('glm-5.2:cloud', 'http://127.0.0.1:11434')
    """
    s = _load_settings()

    # 1. Try pinned model (autonomous) if requested
    if prefer_pinned:
        pinned = s.get('behavior', {}).get('pinned_model', {})
        pinned_model  = (pinned.get('model') or '').strip()
        pinned_source = (pinned.get('source') or 'local').strip()
        if pinned_model:
            return pinned_model, _source_to_base(pinned_source)

    # 2. Default model from settings
    default_model  = (s.get('default_model') or '').strip()
    default_source = (s.get('default_source') or 'local').strip()
    if default_model:
        return default_model, _source_to_base(default_source)

    # 3. Last-resort fallback
    return _FALLBACK_MODEL, _source_to_base(_FALLBACK_SOURCE)


def get_triage_model() -> tuple[str, str]:
    """
    Resolve the triage model used by nervous system, dream engine,
    and emotional awareness. Reads nervous_system.triage_model from settings.
    Falls back to default model if not configured.
    """
    s = _load_settings()
    ns = s.get('nervous_system', {})
    triage_model  = (ns.get('triage_model') or '').strip()
    triage_source = (ns.get('triage_source') or 'local').strip()
    if triage_model:
        return triage_model, _source_to_base(triage_source)
    # Fall back to default
    return get_model(prefer_pinned=False)


def get_task_model(task: str) -> tuple[str, str]:
    """
    Resolve a task-specific model (screen_reading, coding, image_analysis).
    Falls back to default model if the task slot is disabled or unconfigured.

    Args:
        task: 'screen_reading' | 'coding' | 'image_analysis'
    """
    s = _load_settings()
    slot = s.get('task_models', {}).get(task, {})
    if slot.get('enabled') and slot.get('model'):
        return slot['model'], _source_to_base(slot.get('source', 'local'))
    return get_model(prefer_pinned=False)


if __name__ == '__main__':
    # Quick test
    model, base = get_model()
    print(f"Default/Pinned model: {model}  ({base})")
    model, base = get_model(prefer_pinned=False)
    print(f"Default model:        {model}  ({base})")
    tmodel, tbase = get_triage_model()
    print(f"Triage model:         {tmodel}  ({tbase})")
    for task in ('screen_reading', 'coding', 'image_analysis'):
        m, b = get_task_model(task)
        print(f"Task [{task}]: {m}  ({b})")
