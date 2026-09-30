#!/usr/bin/env python3
"""Helpers of scripts/cli_instructions.py; no PHP build or valgrind needed."""
import importlib.util
from pathlib import Path
import sys
import unittest

SCRIPTS = Path(__file__).resolve().parents[1] / 'scripts'
sys.path.insert(0, str(SCRIPTS))
spec = importlib.util.spec_from_file_location('cli_instructions', SCRIPTS / 'cli_instructions.py')
cli_instructions = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cli_instructions)


class CliInstructionsTest(unittest.TestCase):
    def test_read_and_write_cases_follow_benchmark_sh(self):
        read = cli_instructions.default_cases('read')
        write = cli_instructions.default_cases('write')
        self.assertIn('constant_array', read)
        self.assertEqual(read, write)

    def test_bulk_cases_cover_both_key_counts_and_loops(self):
        bulk = cli_instructions.default_cases('bulk')
        self.assertEqual(sorted(bulk), ['fetch_loop_128', 'fetch_loop_32', 'fetch_multiple_128', 'fetch_multiple_32'])

    def test_case_list_is_split_between_modes(self):
        cases = 'constant_array,fetch_multiple_32,large_string,fetch_loop_128'
        self.assertEqual(cli_instructions.mode_cases('read', cases), ['constant_array', 'large_string'])
        self.assertEqual(cli_instructions.mode_cases('write', cases), ['constant_array', 'large_string'])
        self.assertEqual(cli_instructions.mode_cases('bulk', cases), ['fetch_multiple_32', 'fetch_loop_128'])
        self.assertEqual(cli_instructions.mode_cases('bulk', 'fetch_multiple_0,fetch_all_32'), [])

    def test_modes_are_validated(self):
        arguments = cli_instructions.parse_arguments(['--modes', 'bulk,read'])
        self.assertEqual(arguments.modes, ['bulk', 'read'])
        self.assertEqual(arguments.iterations['bulk'], cli_instructions.MODES['bulk']['iterations'])
        with self.assertRaises(SystemExit):
            cli_instructions.parse_arguments(['--modes', 'read,hot'])

    def test_php_command_runs_the_driver_with_the_benchmark_settings(self):
        arguments = cli_instructions.parse_arguments(['--shm-size-mb', '32'])
        command = cli_instructions.Build('current', '/usr/bin/php', arguments).command('read', 'constant_array', 100)
        self.assertEqual(command[:2], [str(Path('/usr/bin/php').resolve()), '-n'])
        self.assertIn('user_cache.shm_size=32M', command)
        self.assertIn('opcache.jit=0', command)
        self.assertEqual(command[-4:], [str(cli_instructions.DRIVER), 'read', 'constant_array', '100'])


if __name__ == '__main__':
    unittest.main()
