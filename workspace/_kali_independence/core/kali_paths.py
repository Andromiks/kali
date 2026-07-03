#!/usr/bin/env python3
"""
kali_paths.py — Central path registry for Kali.

Single source of truth for every path Kali cares about. When we migrate
from ~/.openclaw/ to ~/.kali/ in Week 6, we only need to change this
file.

All new Kali modules should import paths from here instead of hardcoding
them. Existing modules will be migrated gradually.

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 1 Day 4
"""

import os
from pathlib import Path

# ----------------------------------------------------------------------
# Root locations
# ----------------------------------------------------------------------

HOME = Path.home()

# During Phase 1 transition, the LEGACY path is still primary because
# Kali's codebase lives there and the OpenClaw gateway still reads from it.
# In Week 6 we'll flip KALI_ROOT to the native path and remove LEGACY_ROOT.
LEGACY_ROOT = HOME / '.openclaw'
NATIVE_ROOT = HOME / '.kali'

# The primary root for now — Python code should use this
KALI_ROOT = LEGACY_ROOT

# ----------------------------------------------------------------------
# Key subdirectories (derived from KALI_ROOT)
# ----------------------------------------------------------------------

WORKSPACE = KALI_ROOT / 'workspace'
MEMORY_SYSTEM = WORKSPACE / 'memory_system'
MEMORY_DB = MEMORY_SYSTEM / 'kali_memory.db'
DASHBOARD = WORKSPACE / 'dashboard'
DASHBOARD_SETTINGS = DASHBOARD / 'settings.json'
SKILLS = WORKSPACE / 'skills'
SKILLS_AUTO = SKILLS / 'auto'
MEMORY_DIR = WORKSPACE / 'memory'
CRON_DIR = KALI_ROOT / 'cron'
CRON_JOBS_FILE = CRON_DIR / 'jobs.json'
CRON_RUNS_DIR = CRON_DIR / 'runs'
SESSIONS_DIR = KALI_ROOT / 'agents' / 'main' / 'sessions'
EXEC_APPROVALS_FILE = KALI_ROOT / 'exec-approvals.json'
CONFIG_FILE = KALI_ROOT / 'openclaw.json'  # legacy name, contents are ours

# Identity & personality files
SOUL_MD = WORKSPACE / 'SOUL.md'
IDENTITY_CORE_MD = WORKSPACE / 'IDENTITY_CORE.md'
PERSONALITY_CONFIG_MD = WORKSPACE / 'PERSONALITY_CONFIG.md'
MEMORY_MD = WORKSPACE / 'MEMORY.md'
MASTER_MODEL_MD = WORKSPACE / 'MASTER_MODEL.md'
SELF_MODEL_MD = WORKSPACE / 'SELF_MODEL.md'

# ----------------------------------------------------------------------
# Native Kali structure (~/.kali/) — used by new modules
# ----------------------------------------------------------------------

KALI_BIN_DIR = NATIVE_ROOT / 'bin'
KALI_BIN = KALI_BIN_DIR / 'kali'                     # The unified CLI
NATIVE_CONFIG_FILE = NATIVE_ROOT / 'config.json'
NATIVE_CRON_DIR = NATIVE_ROOT / 'cron'
NATIVE_CRON_JOBS = NATIVE_CRON_DIR / 'jobs.json'
NATIVE_CORE_DIR = NATIVE_ROOT / 'workspace' / 'core'

# Config backups
CONFIG_BACKUPS = NATIVE_ROOT / 'config' / 'backups'
CRON_BACKUPS = NATIVE_CRON_DIR / 'backups'

# Archive (for old session JSONLs and migrated files)
ARCHIVE_DIR = NATIVE_ROOT / 'archive'

# ----------------------------------------------------------------------
# External / legacy binaries (to be removed in Week 6)
# ----------------------------------------------------------------------

OPENCLAW_NPM_ROOT = HOME / '.npm-global' / 'lib' / 'node_modules' / 'openclaw'
OPENCLAW_BIN = HOME / '.npm-global' / 'bin' / 'openclaw'

# Ollama CLI (kept — not OpenClaw)
OLLAMA_BIN = Path('/usr/local/bin/ollama')

# ----------------------------------------------------------------------
# URLs and ports
# ----------------------------------------------------------------------

GATEWAY_PORT = 18789                                  # Kali gateway
GATEWAY_URL = f'http://127.0.0.1:{GATEWAY_PORT}'
DASHBOARD_PORT = 8081                                 # PHP built-in
DASHBOARD_URL = f'http://127.0.0.1:{DASHBOARD_PORT}'

# ----------------------------------------------------------------------
# Helpers
# ----------------------------------------------------------------------

def ensure_dirs() -> None:
    """Create all directories Kali needs, idempotent."""
    for d in (
        NATIVE_ROOT, KALI_BIN_DIR, NATIVE_CORE_DIR, NATIVE_CRON_DIR,
        CRON_BACKUPS, NATIVE_ROOT / 'config', CONFIG_BACKUPS,
        ARCHIVE_DIR,
    ):
        d.mkdir(parents=True, exist_ok=True)


def workspace(*parts) -> Path:
    """Build a workspace-relative path: kali_paths.workspace('kali_agent.py')"""
    return WORKSPACE.joinpath(*parts)


def dashboard(*parts) -> Path:
    """Build a dashboard-relative path: kali_paths.dashboard('chat2.php')"""
    return DASHBOARD.joinpath(*parts)


def skill(name: str) -> Path:
    """Path to a skill directory: kali_paths.skill('osint-pentest')"""
    return SKILLS / name


def skill_md(name: str) -> Path:
    """Path to a skill's SKILL.md file"""
    return SKILLS / name / 'SKILL.md'


# ----------------------------------------------------------------------
# Self-test / status
# ----------------------------------------------------------------------

def status() -> dict:
    """Return status info about where paths resolve."""
    return {
        'home': str(HOME),
        'kali_root': str(KALI_ROOT),
        'native_root': str(NATIVE_ROOT),
        'workspace': str(WORKSPACE),
        'workspace_exists': WORKSPACE.is_dir(),
        'memory_db': str(MEMORY_DB),
        'memory_db_exists': MEMORY_DB.is_file(),
        'cron_jobs_file': str(CRON_JOBS_FILE),
        'cron_jobs_exists': CRON_JOBS_FILE.is_file(),
        'kali_bin': str(KALI_BIN),
        'kali_bin_exists': KALI_BIN.is_file(),
        'legacy_openclaw_bin': str(OPENCLAW_BIN),
        'legacy_openclaw_installed': OPENCLAW_BIN.is_file() or OPENCLAW_BIN.is_symlink(),
        'phase': 'Phase 1 - OpenClaw Disconnect',
        'week': 1,
    }


if __name__ == '__main__':
    import json
    print(json.dumps(status(), indent=2))
