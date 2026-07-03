#!/usr/bin/env python3
"""
kali_config.py — Native configuration manager for Kali.

Purpose: Replace 'openclaw config get/set/unset' with native Python.
         Zero dependency on the openclaw binary.

Config location: ~/.kali/config.json
Legacy location: ~/.openclaw/openclaw.json (read-only fallback during transition)

Author: Kiro + Master, May 9, 2026
Phase: 1 (OpenClaw Disconnect), Week 1
"""

import argparse
import json
import shutil
import sys
import time
from pathlib import Path
from typing import Any, Optional

# Canonical paths
KALI_HOME = Path.home() / '.kali'
KALI_CONFIG = KALI_HOME / 'config.json'
LEGACY_OPENCLAW_CONFIG = Path.home() / '.openclaw' / 'openclaw.json'
BACKUP_DIR = KALI_HOME / 'config' / 'backups'


class KaliConfig:
    """
    Native config manager. Reads and writes ~/.kali/config.json.

    During Phase 1 transition, if ~/.kali/config.json doesn't exist but
    ~/.openclaw/openclaw.json does, we read from the legacy file as a
    fallback.

    Dual-write mode (default ON during transition): writes go to BOTH
    ~/.kali/config.json AND ~/.openclaw/openclaw.json. This keeps the
    still-running OpenClaw gateway in sync. Turn off in Week 6 when we
    remove OpenClaw entirely.
    """

    def __init__(self, config_path: Optional[Path] = None,
                 dual_write_legacy: bool = True):
        self.config_path = config_path or KALI_CONFIG
        self.dual_write_legacy = dual_write_legacy
        self._data: dict = {}
        self._loaded = False
        self._ensure_parent_dir()
        self._load()

    def _ensure_parent_dir(self) -> None:
        """Create ~/.kali/ directory if it doesn't exist."""
        self.config_path.parent.mkdir(parents=True, exist_ok=True)
        BACKUP_DIR.mkdir(parents=True, exist_ok=True)

    def _load(self) -> None:
        """
        Load config. Priority order:
          1. ~/.kali/config.json (native) — if it exists
          2. ~/.openclaw/openclaw.json (legacy) — read-only fallback

        Reading from legacy is safe; we never write back to it. Explicit
        migration happens only via migrate_from_legacy().
        """
        if self.config_path.exists():
            with self.config_path.open('r') as f:
                self._data = json.load(f)
            self._loaded = True
            return

        if LEGACY_OPENCLAW_CONFIG.exists():
            with LEGACY_OPENCLAW_CONFIG.open('r') as f:
                self._data = json.load(f)
            self._loaded = True
            return

        self._data = {}
        self._loaded = True

    def _backup_before_write(self) -> Optional[Path]:
        """Create a timestamped backup before any write operation."""
        if not self.config_path.exists():
            return None
        timestamp = time.strftime('%Y%m%d_%H%M%S')
        backup_path = BACKUP_DIR / f'config.{timestamp}.json'
        shutil.copy2(self.config_path, backup_path)
        # Keep only the 10 most recent backups
        backups = sorted(BACKUP_DIR.glob('config.*.json'))
        for old_backup in backups[:-10]:
            old_backup.unlink()
        return backup_path

    # ------------------------------------------------------------------
    # Dotted-path accessors (mirror OpenClaw's CLI semantics)
    # ------------------------------------------------------------------

    def get(self, key: str, default: Any = None) -> Any:
        """
        Get a value by dotted path.

        Examples:
            cfg.get('agents.defaults.model.primary')
            cfg.get('models.providers.ollama.baseUrl')
        """
        parts = key.split('.')
        node: Any = self._data
        for part in parts:
            if not isinstance(node, dict):
                return default
            if part not in node:
                return default
            node = node[part]
        return node

    def set(self, key: str, value: Any, auto_save: bool = True) -> None:
        """
        Set a value by dotted path. Creates intermediate dicts as needed.
        """
        parts = key.split('.')
        node = self._data
        for part in parts[:-1]:
            if part not in node or not isinstance(node[part], dict):
                node[part] = {}
            node = node[part]
        node[parts[-1]] = value
        if auto_save:
            self.save()

    def unset(self, key: str, auto_save: bool = True) -> bool:
        """
        Remove a key by dotted path. Returns True if removed.
        """
        parts = key.split('.')
        node: Any = self._data
        for part in parts[:-1]:
            if not isinstance(node, dict) or part not in node:
                return False
            node = node[part]
        if not isinstance(node, dict) or parts[-1] not in node:
            return False
        del node[parts[-1]]
        if auto_save:
            self.save()
        return True

    def has(self, key: str) -> bool:
        """Check if a dotted-path key exists."""
        _sentinel = object()
        return self.get(key, _sentinel) is not _sentinel

    def all(self) -> dict:
        """Return the full config dict (reference — don't mutate!)."""
        return self._data

    # ------------------------------------------------------------------
    # Persistence
    # ------------------------------------------------------------------

    def save(self) -> None:
        """
        Write config to disk atomically, with backup.

        During Phase 1 transition with dual_write_legacy=True (default),
        we also write to ~/.openclaw/openclaw.json so the still-running
        OpenClaw gateway stays in sync.
        """
        self._backup_before_write()
        tmp_path = self.config_path.with_suffix('.json.tmp')
        with tmp_path.open('w') as f:
            json.dump(self._data, f, indent=2, sort_keys=False)
            f.write('\n')
        tmp_path.replace(self.config_path)

        # Dual-write to legacy location during transition
        if self.dual_write_legacy and LEGACY_OPENCLAW_CONFIG.exists():
            self._dual_write_legacy()

    def _dual_write_legacy(self) -> None:
        """
        Also write our data to ~/.openclaw/openclaw.json so the still-running
        OpenClaw gateway picks up config changes. Safe: we only overwrite
        the legacy file with the same JSON data we just saved natively.
        """
        try:
            legacy_tmp = LEGACY_OPENCLAW_CONFIG.with_suffix('.json.tmp')
            with legacy_tmp.open('w') as f:
                json.dump(self._data, f, indent=2, sort_keys=False)
                f.write('\n')
            legacy_tmp.replace(LEGACY_OPENCLAW_CONFIG)
        except OSError:
            # Dual-write is best-effort; don't fail the primary write
            pass

    def reload(self) -> None:
        """Re-read config from disk."""
        self._load()

    # ------------------------------------------------------------------
    # Migration & introspection
    # ------------------------------------------------------------------

    def migrate_from_legacy(self, dry_run: bool = False) -> dict:
        """
        One-time explicit migration from ~/.openclaw/openclaw.json.

        Safe to call multiple times — only copies if native config
        doesn't already exist.
        """
        report = {
            'legacy_path': str(LEGACY_OPENCLAW_CONFIG),
            'native_path': str(self.config_path),
            'legacy_exists': LEGACY_OPENCLAW_CONFIG.exists(),
            'native_exists': self.config_path.exists(),
            'action': None,
            'dry_run': dry_run,
        }

        if not LEGACY_OPENCLAW_CONFIG.exists():
            report['action'] = 'skip_no_legacy'
            return report

        if self.config_path.exists():
            report['action'] = 'skip_native_already_exists'
            return report

        if dry_run:
            report['action'] = 'would_copy'
            return report

        with LEGACY_OPENCLAW_CONFIG.open('r') as f:
            legacy_data = json.load(f)
        self._data = legacy_data
        self.save()
        report['action'] = 'copied'
        report['keys_migrated'] = len(legacy_data)
        return report

    def source(self) -> str:
        """Return which file the current data was loaded from."""
        if self.config_path.exists():
            return 'native'
        if LEGACY_OPENCLAW_CONFIG.exists():
            return 'legacy'
        return 'empty'

    def path(self) -> Path:
        """Return the path to the config file (native or legacy)."""
        if self.config_path.exists():
            return self.config_path
        if LEGACY_OPENCLAW_CONFIG.exists():
            return LEGACY_OPENCLAW_CONFIG
        return self.config_path


# ----------------------------------------------------------------------
# CLI entry point
# ----------------------------------------------------------------------

def cmd_get(cfg: KaliConfig, args: argparse.Namespace) -> int:
    value = cfg.get(args.key)
    if value is None:
        print(f'(not set: {args.key})', file=sys.stderr)
        return 1
    if isinstance(value, (dict, list)):
        print(json.dumps(value, indent=2))
    elif isinstance(value, bool):
        # Print JSON-style booleans (true/false) to match OpenClaw CLI
        print('true' if value else 'false')
    else:
        print(value)
    return 0


def cmd_set(cfg: KaliConfig, args: argparse.Namespace) -> int:
    try:
        value = json.loads(args.value)
    except json.JSONDecodeError:
        value = args.value
    cfg.set(args.key, value)
    print(f'Set {args.key}')
    return 0


def cmd_unset(cfg: KaliConfig, args: argparse.Namespace) -> int:
    if cfg.unset(args.key):
        print(f'Unset {args.key}')
        return 0
    print(f'(not found: {args.key})', file=sys.stderr)
    return 1


def cmd_has(cfg: KaliConfig, args: argparse.Namespace) -> int:
    return 0 if cfg.has(args.key) else 1


def cmd_list(cfg: KaliConfig, args: argparse.Namespace) -> int:
    data = cfg.all()
    print(json.dumps(data, indent=2))
    return 0


def cmd_path(cfg: KaliConfig, args: argparse.Namespace) -> int:
    print(cfg.path())
    return 0


def cmd_source(cfg: KaliConfig, args: argparse.Namespace) -> int:
    print(cfg.source())
    return 0


def cmd_migrate(cfg: KaliConfig, args: argparse.Namespace) -> int:
    report = cfg.migrate_from_legacy(dry_run=args.dry_run)
    print(json.dumps(report, indent=2))
    ok_actions = ('copied', 'skip_native_already_exists', 'would_copy')
    return 0 if report['action'] in ok_actions else 1


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog='kali config',
        description='Native Kali configuration manager.',
    )
    sub = parser.add_subparsers(dest='subcommand', required=True)

    p_get = sub.add_parser('get', help='Get a config value by dotted path')
    p_get.add_argument('key')
    p_get.set_defaults(func=cmd_get)

    p_set = sub.add_parser('set', help='Set a config value by dotted path')
    p_set.add_argument('key')
    p_set.add_argument('value')
    p_set.set_defaults(func=cmd_set)

    p_unset = sub.add_parser('unset', help='Remove a config key')
    p_unset.add_argument('key')
    p_unset.set_defaults(func=cmd_unset)

    p_has = sub.add_parser('has', help='Check if a key exists')
    p_has.add_argument('key')
    p_has.set_defaults(func=cmd_has)

    p_list = sub.add_parser('list', help='Print the full config as JSON')
    p_list.set_defaults(func=cmd_list)

    p_path = sub.add_parser('path', help='Print the active config file path')
    p_path.set_defaults(func=cmd_path)

    p_source = sub.add_parser(
        'source', help='Print where config is loaded from'
    )
    p_source.set_defaults(func=cmd_source)

    p_migrate = sub.add_parser(
        'migrate', help='Migrate from ~/.openclaw/openclaw.json'
    )
    p_migrate.add_argument('--dry-run', action='store_true')
    p_migrate.set_defaults(func=cmd_migrate)

    return parser


def main(argv: Optional[list] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    cfg = KaliConfig()
    return args.func(cfg, args)


if __name__ == '__main__':
    sys.exit(main())
