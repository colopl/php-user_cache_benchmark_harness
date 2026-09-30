#!/usr/bin/env python3
"""Count the instructions of one CLI benchmark operation with callgrind.

The CLI read, write and bulk workloads of the standard suite are run by
scripts/cli_instructions_driver.php as a loop of N operations, and the
instructions of one operation are taken from the difference between two
operation counts, so start up, the store before the loop and shut down cancel
out. Instruction counts do not depend on CPU load or placement, so builds can
be compared to fractions of a percent where wall-clock CLI timings swing by
10 to 20 percent between runs.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import datetime
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys

import fpm_instructions

HARNESS_ROOT = Path(__file__).resolve().parents[1]
DRIVER = HARNESS_ROOT / 'scripts/cli_instructions_driver.php'
MODES = {
    'read': {'case_list': 'READ_CASES', 'iterations': (100, 300)},
    'write': {'case_list': 'WRITE_CASES', 'iterations': (100, 300)},
    'bulk': {'cases': ['fetch_multiple_32', 'fetch_loop_32', 'fetch_multiple_128', 'fetch_loop_128'], 'iterations': (50, 150)},
}
BULK_CASE = re.compile(r'^(fetch_multiple|fetch_loop)_[1-9][0-9]*$')
ReplayFailure = fpm_instructions.ReplayFailure


def default_cases(mode, script=HARNESS_ROOT / 'benchmark.sh'):
    spec = MODES[mode]
    if 'cases' in spec:
        return list(spec['cases'])
    if spec['case_list'] == 'WRITE_CASES':
        return fpm_instructions.default_cases('READ_CASES', script)
    return fpm_instructions.default_cases(spec['case_list'], script)


def mode_cases(mode, cases):
    """--cases lists read / write cases and bulk cases together; each mode takes its own kind."""
    if not cases:
        return default_cases(mode)
    bulk = [case for case in cases.split(',') if BULK_CASE.match(case)]
    return bulk if mode == 'bulk' else [case for case in cases.split(',') if case and not BULK_CASE.match(case)]


class Build:
    def __init__(self, label, php, arguments):
        self.label = label
        self.php = str(Path(php).resolve())
        self.arguments = arguments

    def command(self, mode, case, iterations):
        return [self.php, '-n', '-d', 'memory_limit=-1',
                '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=0',
                '-d', 'user_cache.enable=1', '-d', 'user_cache.enable_cli=1',
                '-d', f'user_cache.shm_size={self.arguments.shm_size_mb}M',
                str(DRIVER), mode, case, str(iterations)]

    def measure(self, mode, case, profiles):
        iterations = self.arguments.iterations[mode]
        totals = []
        for count in iterations:
            profile = profiles / f'{self.label}.{mode}.{case}.{count}.callgrind'
            result = subprocess.run([self.arguments.valgrind, '--tool=callgrind', '--callgrind-out-file=' + str(profile),
                                     *self.command(mode, case, count)],
                                    capture_output=True, text=True, timeout=self.arguments.timeout)
            if result.returncode != 0:
                raise ReplayFailure(f'{self.label} {mode} {case}: php exited with {result.returncode}: {result.stderr[-500:]}')
            totals.append(fpm_instructions.callgrind_instructions(profile))
            if not self.arguments.keep_profiles:
                profile.unlink()
        return fpm_instructions.per_request(totals[0], totals[1], iterations)



def parse_arguments(argv):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--php', default=str(HARNESS_ROOT.parent / 'sapi/cli/php'),
                        help='PHP CLI of the build under test. Default: ../sapi/cli/php')
    parser.add_argument('--before', help='PHP CLI of a baseline build to compare against')
    parser.add_argument('--modes', default='read,write,bulk', help='read, write, bulk (comma separated)')
    parser.add_argument('--cases', help='comma separated cases. Default: the CLI case lists of benchmark.sh')
    parser.add_argument('--read-iterations', type=fpm_instructions.parse_requests, default=MODES['read']['iterations'])
    parser.add_argument('--write-iterations', type=fpm_instructions.parse_requests, default=MODES['write']['iterations'])
    parser.add_argument('--bulk-iterations', type=fpm_instructions.parse_requests, default=MODES['bulk']['iterations'])
    parser.add_argument('--shm-size-mb', type=int, default=64)
    parser.add_argument('--jobs', type=int, default=4, help='callgrind processes run at the same time')
    parser.add_argument('--valgrind', default='valgrind')
    parser.add_argument('--timeout', type=int, default=1800, help='seconds per PHP process')
    parser.add_argument('--results-dir', help='Default: results/cli-instructions-<UTC timestamp>')
    parser.add_argument('--keep-profiles', action='store_true', help='keep the callgrind profiles')
    arguments = parser.parse_args(argv)
    arguments.modes = [mode for mode in arguments.modes.split(',') if mode]
    unknown = [mode for mode in arguments.modes if mode not in MODES]
    if unknown:
        parser.error('unknown mode: ' + ', '.join(unknown))
    arguments.iterations = {'read': arguments.read_iterations, 'write': arguments.write_iterations,
                            'bulk': arguments.bulk_iterations}
    return arguments


def main(argv=None):
    arguments = parse_arguments(sys.argv[1:] if argv is None else argv)
    if shutil.which(arguments.valgrind) is None:
        raise ReplayFailure('valgrind is required')
    stamp = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')
    results = Path(arguments.results_dir or HARNESS_ROOT / f'results/cli-instructions-{stamp}').resolve()
    profiles = results / 'profiles'
    profiles.mkdir(parents=True, exist_ok=True)
    jobs = [(mode, case) for mode in arguments.modes for case in mode_cases(mode, arguments.cases)]
    builds = [Build('current', arguments.php, arguments)]
    if arguments.before:
        builds.append(Build('before', arguments.before, arguments))
    tasks = [(build, mode, case) for build in builds for mode, case in jobs]
    measured = {build.label: {} for build in builds}
    with fpm_instructions.benchmark_lock(), ThreadPoolExecutor(max_workers=max(1, arguments.jobs)) as pool:
        for (build, mode, case), ir in zip(tasks, pool.map(lambda task: task[0].measure(task[1], task[2], profiles), tasks)):
            measured[build.label][(mode, case)] = ir
    rows = []
    for mode, case in jobs:
        row = {'mode': mode, 'case': case, 'iterations': list(arguments.iterations[mode]),
               'current_ir': measured['current'][(mode, case)]}
        if 'before' in measured:
            row['before_ir'] = measured['before'][(mode, case)]
            row['delta_percent'] = fpm_instructions.delta_percent(row['before_ir'], row['current_ir'])
        rows.append(row)
    report = {
        'generated_at': stamp,
        'valgrind': subprocess.run([arguments.valgrind, '--version'], capture_output=True, text=True).stdout.strip(),
        'builds': {build.label: {'php': build.php, 'sha256': fpm_instructions.file_sha256(build.php)} for build in builds},
        'shm_size_mb': arguments.shm_size_mb,
        'rows': rows,
    }
    (results / 'cli-instructions.json').write_text(json.dumps(report, indent=2) + '\n')
    if not any(profiles.iterdir()):
        profiles.rmdir()
    print(f"{'mode':5} {'case':32} {'current Ir':>12}" + (f" {'before Ir':>12} {'delta':>8}" if arguments.before else ''))
    for row in rows:
        line = f"{row['mode']:5} {row['case']:32} {row['current_ir']:12.1f}"
        if 'before_ir' in row:
            line += f" {row['before_ir']:12.1f} {row['delta_percent']:+7.2f}%"
        print(line)
    print(f'Results: {results / "cli-instructions.json"}')
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except ReplayFailure as failure:
        print(f'error: {failure}', file=sys.stderr)
        sys.exit(1)
