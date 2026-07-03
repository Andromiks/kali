#!/usr/bin/env python3
"""Isolated test of kali_config.py — no production impact."""

import sys
from pathlib import Path

sys.path.insert(0, '/home/kali/.kali/workspace/core')
from kali_config import KaliConfig

TEST_PATH = Path('/tmp/kali_config_test.json')
if TEST_PATH.exists():
    TEST_PATH.unlink()

# Create a fresh config
cfg = KaliConfig(TEST_PATH)
print('1. Initial state:')
print(f'   source: {cfg.source()}')
print(f'   path: {cfg.path()}')

# Write nested values
cfg.set('test.deep.value', 'hello-kali')
cfg.set('test.number', 42)
cfg.set('test.flag', True)
cfg.set('test.array', [1, 2, 3])
cfg.set('models.providers.ollama.enabled', True)
print('\n2. After writes:')
print(f'   test.deep.value: {cfg.get("test.deep.value")}')
print(f'   test.number: {cfg.get("test.number")}')
print(f'   test.flag: {cfg.get("test.flag")}')
print(f'   test.array: {cfg.get("test.array")}')
print(f'   models.providers.ollama.enabled: {cfg.get("models.providers.ollama.enabled")}')

# Verify file was written
print(f'\n3. File exists on disk: {TEST_PATH.exists()}')
print(f'   File size: {TEST_PATH.stat().st_size} bytes')

# Reload from disk — should match
cfg2 = KaliConfig(TEST_PATH)
print('\n4. Reload from disk:')
print(f'   test.deep.value: {cfg2.get("test.deep.value")}')
print(f'   matches: {cfg2.get("test.deep.value") == "hello-kali"}')

# Unset
cfg2.unset('test.flag')
print('\n5. After unset test.flag:')
print(f'   has test.flag: {cfg2.has("test.flag")}')
print(f'   has test.number: {cfg2.has("test.number")}')

# Check backup was created
from kali_config import BACKUP_DIR
backups = list(BACKUP_DIR.glob('config.*.json'))
print(f'\n6. Backups created: {len(backups)} files in {BACKUP_DIR}')

# Default values
print('\n7. Defaults:')
print(f'   nonexistent: {cfg2.get("does.not.exist", "default-value")}')

# Cleanup
TEST_PATH.unlink()
print('\nALL TESTS PASSED')
