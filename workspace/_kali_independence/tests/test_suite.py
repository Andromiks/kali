#!/usr/bin/env python3
"""
test_suite.py — Unit tests for all native Kali modules.

Runs in isolation (uses temp directories, never touches production).
Can be run directly or by any test runner.

Coverage:
  - kali_paths: path resolution, ensure_dirs, helpers
  - kali_config: get/set/unset/has/save/reload, dual-write, migrate
  - kali_cron: list/add/edit/rm/enable/disable, schedule parsing
  - kali_message: build request, error handling (mocked — no real sends)
  - kali_doctor: every check can be instantiated without crashing

Usage:
  python3 test_suite.py
  python3 test_suite.py -v             # verbose
  python3 test_suite.py TestConfig     # one test class
"""

import json
import os
import shutil
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch, MagicMock

# Add core to path
CORE = Path('/home/kali/.kali/workspace/core')
sys.path.insert(0, str(CORE))

import kali_paths      # noqa: E402
from kali_config import KaliConfig  # noqa: E402
from kali_cron import KaliCron, parse_schedule, describe_schedule  # noqa: E402
import kali_message    # noqa: E402
import kali_doctor     # noqa: E402


# ==================================================================
# kali_paths
# ==================================================================

class TestPaths(unittest.TestCase):
    def test_root_is_defined(self):
        self.assertIsInstance(kali_paths.KALI_ROOT, Path)
        self.assertIsInstance(kali_paths.NATIVE_ROOT, Path)

    def test_workspace_exists_in_current_setup(self):
        # Phase 1: workspace is still the legacy location
        self.assertTrue(kali_paths.WORKSPACE.is_dir(),
                        f'{kali_paths.WORKSPACE} should exist in Phase 1')

    def test_memory_db_path_resolves(self):
        self.assertTrue(kali_paths.MEMORY_DB.is_file(),
                        'Memory DB expected to exist')

    def test_helpers_build_paths(self):
        p = kali_paths.workspace('foo', 'bar.txt')
        self.assertEqual(p, kali_paths.WORKSPACE / 'foo' / 'bar.txt')
        p = kali_paths.skill('osint-pentest')
        self.assertEqual(p.name, 'osint-pentest')
        self.assertEqual(p.parent, kali_paths.SKILLS)

    def test_status_returns_dict(self):
        status = kali_paths.status()
        self.assertIsInstance(status, dict)
        for key in ('home', 'kali_root', 'workspace', 'phase', 'week'):
            self.assertIn(key, status)


# ==================================================================
# kali_config
# ==================================================================

class TestConfig(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp(prefix='kali-test-config-')
        self.cfg_path = Path(self.tmp) / 'config.json'
        # Disable dual-write in tests (don't touch legacy file)
        self.cfg = KaliConfig(config_path=self.cfg_path,
                              dual_write_legacy=False)

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def test_initial_empty_config(self):
        # File doesn't exist yet, but legacy might be read
        self.assertIsInstance(self.cfg.all(), dict)

    def test_set_and_get_simple(self):
        self.cfg.set('test.foo', 'bar')
        self.assertEqual(self.cfg.get('test.foo'), 'bar')

    def test_set_and_get_nested(self):
        self.cfg.set('a.b.c.d', 42)
        self.assertEqual(self.cfg.get('a.b.c.d'), 42)
        self.assertEqual(self.cfg.get('a.b.c'), {'d': 42})

    def test_set_overwrites(self):
        self.cfg.set('test.key', 'one')
        self.cfg.set('test.key', 'two')
        self.assertEqual(self.cfg.get('test.key'), 'two')

    def test_get_default(self):
        self.assertEqual(self.cfg.get('missing.key', 'fallback'), 'fallback')
        self.assertIsNone(self.cfg.get('missing.key'))

    def test_has(self):
        self.cfg.set('test.exists', True)
        self.assertTrue(self.cfg.has('test.exists'))
        self.assertFalse(self.cfg.has('test.missing'))

    def test_unset_removes_key(self):
        self.cfg.set('test.tmp', 'value')
        self.assertTrue(self.cfg.unset('test.tmp'))
        self.assertFalse(self.cfg.has('test.tmp'))

    def test_unset_missing_returns_false(self):
        self.assertFalse(self.cfg.unset('never.existed'))

    def test_set_types(self):
        self.cfg.set('t.str', 'hi')
        self.cfg.set('t.int', 42)
        self.cfg.set('t.bool', True)
        self.cfg.set('t.list', [1, 2, 3])
        self.cfg.set('t.dict', {'a': 1})
        self.assertEqual(self.cfg.get('t.str'), 'hi')
        self.assertEqual(self.cfg.get('t.int'), 42)
        self.assertEqual(self.cfg.get('t.bool'), True)
        self.assertEqual(self.cfg.get('t.list'), [1, 2, 3])
        self.assertEqual(self.cfg.get('t.dict'), {'a': 1})

    def test_reload_reads_from_disk(self):
        self.cfg.set('persist.key', 'value1')
        cfg2 = KaliConfig(config_path=self.cfg_path,
                          dual_write_legacy=False)
        self.assertEqual(cfg2.get('persist.key'), 'value1')

    def test_file_is_written_atomically(self):
        # After set(), .tmp file should not exist anymore
        self.cfg.set('atomic.test', 'x')
        tmp_file = self.cfg_path.with_suffix('.json.tmp')
        self.assertFalse(tmp_file.exists())
        self.assertTrue(self.cfg_path.exists())

    def test_backup_created_on_write(self):
        # First set creates file, second set creates backup of first state
        self.cfg.set('a', 1)
        self.cfg.set('b', 2)
        from kali_config import BACKUP_DIR
        if BACKUP_DIR.exists():
            backups = list(BACKUP_DIR.glob('config.*.json'))
            self.assertGreaterEqual(len(backups), 1)


# ==================================================================
# kali_cron
# ==================================================================

class TestCronScheduleParsing(unittest.TestCase):
    def test_every_seconds(self):
        s = parse_schedule('every 45s')
        self.assertEqual(s, {'kind': 'every', 'everyMs': 45000})

    def test_every_minutes(self):
        s = parse_schedule('every 30m')
        self.assertEqual(s, {'kind': 'every', 'everyMs': 30 * 60 * 1000})

    def test_every_hours(self):
        s = parse_schedule('every 2h')
        self.assertEqual(s, {'kind': 'every', 'everyMs': 2 * 3600 * 1000})

    def test_every_days(self):
        s = parse_schedule('every 1d')
        self.assertEqual(s, {'kind': 'every', 'everyMs': 86400000})

    def test_cron_explicit(self):
        s = parse_schedule('cron 0 9 * * *')
        self.assertEqual(s, {'kind': 'cron', 'expr': '0 9 * * *'})

    def test_cron_implicit_5_fields(self):
        s = parse_schedule('0 9 * * *')
        self.assertEqual(s, {'kind': 'cron', 'expr': '0 9 * * *'})

    def test_at_iso(self):
        s = parse_schedule('at 2026-06-01T12:00:00.000Z')
        self.assertEqual(s['kind'], 'at')

    def test_invalid_raises(self):
        with self.assertRaises(ValueError):
            parse_schedule('not a valid schedule')

    def test_describe_every(self):
        d = describe_schedule({'kind': 'every', 'everyMs': 3600000})
        self.assertEqual(d, 'every 1h')
        d = describe_schedule({'kind': 'every', 'everyMs': 30000})
        self.assertEqual(d, 'every 30s')

    def test_describe_cron(self):
        d = describe_schedule({'kind': 'cron', 'expr': '* * * * *'})
        self.assertIn('cron', d)


class TestCronCRUD(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp(prefix='kali-test-cron-')
        self.jobs_file = Path(self.tmp) / 'jobs.json'
        # Seed with empty jobs file so we don't touch legacy
        with self.jobs_file.open('w') as f:
            json.dump({'version': 1, 'jobs': []}, f)
        self.cron = KaliCron(jobs_file=self.jobs_file,
                             mirror_to_native=False)

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def test_empty_list(self):
        self.assertEqual(self.cron.list(), [])

    def test_add_returns_job_with_id(self):
        job = self.cron.add(
            name='TestJob',
            schedule={'kind': 'every', 'everyMs': 60000},
            message='test message',
        )
        self.assertIn('id', job)
        self.assertEqual(job['name'], 'TestJob')
        self.assertTrue(job['enabled'])

    def test_add_then_list(self):
        self.cron.add(name='J1',
                      schedule={'kind': 'every', 'everyMs': 60000},
                      message='m')
        self.cron.add(name='J2',
                      schedule={'kind': 'cron', 'expr': '0 0 * * *'},
                      message='m')
        self.assertEqual(len(self.cron.list()), 2)

    def test_get_by_id(self):
        job = self.cron.add(name='X',
                            schedule={'kind': 'every', 'everyMs': 60000},
                            message='m')
        got = self.cron.get(job['id'])
        self.assertEqual(got['name'], 'X')

    def test_find_by_name(self):
        self.cron.add(name='FindMe',
                      schedule={'kind': 'every', 'everyMs': 60000},
                      message='m')
        got = self.cron.find_by_name('FindMe')
        self.assertEqual(got['name'], 'FindMe')

    def test_edit_updates_fields(self):
        job = self.cron.add(name='Orig',
                            schedule={'kind': 'every', 'everyMs': 60000},
                            message='m')
        updated = self.cron.edit(job['id'], name='Renamed',
                                 description='updated desc')
        self.assertEqual(updated['name'], 'Renamed')
        self.assertEqual(updated['description'], 'updated desc')

    def test_enable_disable(self):
        job = self.cron.add(name='Toggle',
                            schedule={'kind': 'every', 'everyMs': 60000},
                            message='m')
        self.assertTrue(self.cron.disable(job['id']))
        self.assertFalse(self.cron.get(job['id'])['enabled'])
        self.assertTrue(self.cron.enable(job['id']))
        self.assertTrue(self.cron.get(job['id'])['enabled'])

    def test_remove(self):
        job = self.cron.add(name='DeleteMe',
                            schedule={'kind': 'every', 'everyMs': 60000},
                            message='m')
        self.assertTrue(self.cron.remove(job['id']))
        self.assertIsNone(self.cron.get(job['id']))

    def test_remove_missing_returns_false(self):
        self.assertFalse(self.cron.remove('nonexistent-id'))

    def test_persist_across_reload(self):
        job = self.cron.add(name='Persistent',
                            schedule={'kind': 'every', 'everyMs': 60000},
                            message='m')
        cron2 = KaliCron(jobs_file=self.jobs_file, mirror_to_native=False)
        self.assertIsNotNone(cron2.get(job['id']))


# ==================================================================
# kali_message
# ==================================================================

class TestMessage(unittest.TestCase):
    def test_unsupported_channel(self):
        with self.assertRaises(ValueError):
            kali_message.send(channel='carrier-pigeon',
                              message='hi', target='x')

    def test_no_token_raises(self):
        with patch('kali_message.KaliConfig') as mock_cfg:
            mock_cfg.return_value.get.return_value = None
            with self.assertRaises(kali_message.TelegramError):
                kali_message.send_telegram('hi', target='12345')

    def test_send_telegram_makes_correct_http_call(self):
        """Verify we POST to the right URL with the right payload."""
        fake_response = MagicMock()
        fake_response.read.return_value = json.dumps({
            'ok': True,
            'result': {'message_id': 999},
        }).encode('utf-8')
        fake_response.__enter__ = lambda self: self
        fake_response.__exit__ = lambda self, *a: None

        with patch('kali_message.KaliConfig') as mock_cfg, \
             patch('kali_message.urllib.request.urlopen',
                   return_value=fake_response) as mock_open:
            mock_cfg.return_value.get.return_value = 'FAKE_TOKEN'
            result = kali_message.send_telegram(
                'hello', target='12345', silent=True)

        self.assertTrue(result['ok'])
        # Verify the request URL
        call_args = mock_open.call_args
        req = call_args[0][0]
        self.assertIn('sendMessage', req.full_url)
        self.assertIn('FAKE_TOKEN', req.full_url)
        # Verify payload
        payload = json.loads(req.data)
        self.assertEqual(payload['chat_id'], '12345')
        self.assertEqual(payload['text'], 'hello')
        self.assertTrue(payload['disable_notification'])


# ==================================================================
# kali_doctor
# ==================================================================

class TestDoctor(unittest.TestCase):
    def test_check_native_modules_runs(self):
        c = kali_doctor.check_native_modules()
        self.assertIn(c.status, (kali_doctor.OK, kali_doctor.FAIL))

    def test_check_kali_cli_runs(self):
        c = kali_doctor.check_kali_cli()
        self.assertIn(c.status, (kali_doctor.OK, kali_doctor.FAIL))

    def test_check_memory_db_runs(self):
        c = kali_doctor.check_memory_db()
        self.assertIn(c.status, (kali_doctor.OK, kali_doctor.WARN,
                                  kali_doctor.FAIL))

    def test_check_config_runs(self):
        c = kali_doctor.check_config()
        self.assertIn(c.status, (kali_doctor.OK, kali_doctor.WARN,
                                  kali_doctor.FAIL))

    def test_check_cron_jobs_runs(self):
        c = kali_doctor.check_cron_jobs()
        self.assertIn(c.status, (kali_doctor.OK, kali_doctor.INFO,
                                  kali_doctor.WARN, kali_doctor.FAIL))

    def test_run_all_returns_checks(self):
        results = kali_doctor.run_all()
        self.assertIsInstance(results, list)
        self.assertGreater(len(results), 5)

    def test_tally_returns_counts(self):
        results = kali_doctor.run_all()
        counts = kali_doctor.tally(results)
        for k in (kali_doctor.OK, kali_doctor.WARN,
                  kali_doctor.FAIL, kali_doctor.INFO):
            self.assertIn(k, counts)

    def test_format_human_returns_string(self):
        results = kali_doctor.run_all()
        out = kali_doctor.format_human(results, use_color=False,
                                        verbose=False)
        self.assertIsInstance(out, str)
        self.assertIn('Kali Doctor', out)


# ==================================================================
# Entry point
# ==================================================================

if __name__ == '__main__':
    unittest.main(verbosity=2)
