#!/usr/bin/env python3
"""Helpers of scripts/fpm_instructions.py; no PHP build or valgrind needed."""
import importlib.util
from pathlib import Path
import tempfile
import unittest
import urllib.parse

HELPER = Path(__file__).resolve().parents[1] / 'scripts/fpm_instructions.py'
spec = importlib.util.spec_from_file_location('fpm_instructions', HELPER)
fpm_instructions = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fpm_instructions)


class FpmInstructionsTest(unittest.TestCase):
    def test_default_cases_follow_benchmark_sh(self):
        once = fpm_instructions.default_cases('READ_CASES')
        hot = fpm_instructions.default_cases('FPM_HOT_CASES')
        self.assertIn('constant_array', once)
        self.assertNotIn('constant_array', hot)
        self.assertTrue(set(hot) <= set(once))

    def test_unknown_case_list_is_an_error(self):
        with self.assertRaises(fpm_instructions.ReplayFailure):
            fpm_instructions.default_cases('NO_SUCH_CASES')

    def test_response_body_skips_the_cgi_header(self):
        output = 'Content-Type: application/json\n\n{"ok":true,"digest":"App\\\\Service\\\\A:1"}\n'
        body = fpm_instructions.response_body(output)
        self.assertEqual(body['digest'], 'App\\Service\\A:1')
        query = urllib.parse.urlencode({'expected_digest': body['digest']})
        self.assertEqual(urllib.parse.parse_qs(query)['expected_digest'], ['App\\Service\\A:1'])

    def test_response_without_json_is_an_error(self):
        with self.assertRaises(fpm_instructions.ReplayFailure):
            fpm_instructions.response_body('Status: 500 Internal Server Error\n\n')

    def test_per_request_instructions_cancel_startup(self):
        with tempfile.TemporaryDirectory() as directory:
            low = Path(directory) / 'low'
            high = Path(directory) / 'high'
            low.write_text('version: 1\nevents: Ir\nsummary: 1500\ntotals: 1500\n')
            high.write_text('version: 1\nevents: Ir\nsummary: 3500\ntotals: 3500\n')
            per_request = fpm_instructions.per_request(
                fpm_instructions.callgrind_instructions(low),
                fpm_instructions.callgrind_instructions(high),
                (5, 15),
            )
        self.assertEqual(per_request, 200)
        self.assertAlmostEqual(fpm_instructions.delta_percent(200, 201), 0.5)

    def test_profile_without_summary_is_an_error(self):
        with tempfile.TemporaryDirectory() as directory:
            profile = Path(directory) / 'profile'
            profile.write_text('version: 1\nevents: Ir\n')
            with self.assertRaises(fpm_instructions.ReplayFailure):
                fpm_instructions.callgrind_instructions(profile)

    def test_boundary_segments_named_by_lock_files_are_removed(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            private = root / 'locks/.PhpUserCacheBnd.1000'
            shm = root / 'shm'
            private.mkdir(parents=True)
            shm.mkdir()
            (private / '0123456789abcdef01234567.lock').write_text('')
            (shm / 'PUC.0123456789abcdef01234567').write_text('segment')
            (shm / 'PUC.unrelated').write_text('segment')
            removed = fpm_instructions.remove_boundary_segments(root / 'locks', shm)
            self.assertEqual(removed, ['PUC.0123456789abcdef01234567'])
            self.assertEqual(sorted(path.name for path in shm.iterdir()), ['PUC.unrelated'])

    def test_request_counts_must_increase(self):
        self.assertEqual(fpm_instructions.parse_requests('5,15'), (5, 15))
        for value in ('15,5', '0,5', '5,5'):
            with self.assertRaises(Exception):
                fpm_instructions.parse_requests(value)


if __name__ == '__main__':
    unittest.main()
