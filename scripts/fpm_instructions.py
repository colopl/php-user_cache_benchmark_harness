#!/usr/bin/env python3
"""Count the instructions of one FPM benchmark request with callgrind.

The FPM read workloads are replayed through php-cgi: the benchmark endpoint is
run as N sequential requests in one process (-T N), exactly as an FPM worker
would serve them, and the instructions of one request are taken from the
difference between two request counts. Instruction counts do not depend on
CPU load or placement, so builds can be compared to fractions of a percent
where wall-clock FPM timings swing by several percent between sessions.
"""
import argparse
from contextlib import contextmanager
from concurrent.futures import ThreadPoolExecutor
import datetime
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import urllib.parse


HARNESS_ROOT = Path(__file__).resolve().parents[1]
ENDPOINT = HARNESS_ROOT / 'public/user_cache_fpm_read_bench.php'
SHM_DIRECTORY = Path('/dev/shm')
MODES = {
    'once': {'case_list': 'READ_CASES', 'operations': 1, 'requests': (5, 15)},
    'hot': {'case_list': 'FPM_HOT_CASES', 'operations': 100, 'requests': (2, 6)},
}


class ReplayFailure(RuntimeError):
    pass


def default_cases(case_list, script=HARNESS_ROOT / 'benchmark.sh'):
    """Read a case list from benchmark.sh so both runners measure the same workloads."""
    match = re.search(rf'^{case_list}=([A-Za-z0-9_,]+)$', script.read_text(), re.MULTILINE)
    if match is None:
        raise ReplayFailure(f'{case_list} is not defined in {script}')
    return match.group(1).split(',')


def response_body(output):
    """php-cgi prints the Content-Type header even with -q; the JSON starts at the first brace."""
    start = output.find('{')
    if start < 0:
        raise ReplayFailure('response has no JSON body: ' + output[-500:])
    return json.loads(output[start:].splitlines()[0])


def callgrind_instructions(profile):
    for line in Path(profile).read_text().splitlines():
        if line.startswith('summary:'):
            return int(line.split()[1])
    raise ReplayFailure(f'{profile} has no summary line')


def per_request(low, high, requests):
    return (high - low) / (requests[1] - requests[0])


def delta_percent(before, current):
    return (current - before) / before * 100 if before else None


def boundary_segment_name(lock):
    """PUC.<first 12 bytes of sha256(salt, lock id, generation)>, the name ext/user_cache derives for a boundary."""
    try:
        salt = (lock.parent / 'salt').read_bytes()
        with open(lock, 'rb') as handle:
            handle.seek(48)
            generation = handle.read(8)
    except OSError:
        return None
    if len(generation) != 8 or generation == bytes(8):
        return None
    return 'PUC.' + hashlib.sha256(salt + lock.stem.encode() + generation).digest()[:12].hex()


def remove_boundary_segments(lock_root, shm_directory=SHM_DIRECTORY):
    """Boundary segments outlive their processes; the private directory's lock files name them."""
    removed = []
    for lock in Path(lock_root).glob('.PhpUserCacheBnd.*/*.lock'):
        name = boundary_segment_name(lock)
        segment = Path(shm_directory) / name if name is not None else None
        if segment is not None and segment.exists():
            segment.unlink()
            removed.append(segment.name)
    return removed


def file_sha256(path):
    digest = hashlib.sha256()
    with open(path, 'rb') as handle:
        for chunk in iter(lambda: handle.read(1 << 20), b''):
            digest.update(chunk)
    return digest.hexdigest()


@contextmanager
def benchmark_lock():
    """Use the same mkdir/PID contract as the harness shell entry points."""
    lock = Path(os.environ.get('UC_BENCH_LOCK_DIR', str(HARNESS_ROOT / 'runtime/benchmark.lock')))
    if os.environ.get('UC_BENCH_LOCK_HELD') == '1':
        yield
        return
    lock.parent.mkdir(parents=True, exist_ok=True)
    try:
        lock.mkdir()
    except FileExistsError:
        pid = (lock / 'pid').read_text().strip() if (lock / 'pid').is_file() else 'unknown'
        raise ReplayFailure(f'Benchmark lock is already held by PID {pid}: {lock}') from None
    try:
        (lock / 'pid').write_text(str(os.getpid()) + '\n')
        yield
    finally:
        (lock / 'pid').unlink(missing_ok=True)
        lock.rmdir()


class Build:
    def __init__(self, label, php_cgi, arguments):
        self.label = label
        self.php_cgi = str(Path(php_cgi).resolve())
        self.arguments = arguments
        self.lock_root = Path(tempfile.mkdtemp(prefix=f'fpm-instructions-{label}-'))

    def command(self, extra=()):
        return [self.php_cgi, '-c', self.arguments.php_ini,
                '-d', f'user_cache.shm_size={self.arguments.shm_size_mb}M',
                '-d', f'user_cache.lockfile_path={self.lock_root}',
                '-d', 'cgi.force_redirect=0', '-q', *extra]

    def environment(self, query):
        return {'PATH': os.environ.get('PATH', '/usr/bin:/bin'), 'SCRIPT_FILENAME': str(ENDPOINT),
                'REQUEST_METHOD': 'GET', 'DOCUMENT_ROOT': str(ENDPOINT.parent), 'QUERY_STRING': query}

    def request(self, query, extra=(), prefix=()):
        result = subprocess.run([*prefix, *self.command(extra)], env=self.environment(query),
                                capture_output=True, text=True, timeout=self.arguments.timeout)
        if result.returncode != 0:
            raise ReplayFailure(f'{self.label}: php-cgi exited with {result.returncode}: {result.stderr[-500:]}')
        return result.stdout

    def measure(self, mode, case, profiles):
        spec = MODES[mode]
        requests = self.arguments.requests[mode]
        primed = response_body(self.request(urllib.parse.urlencode(
            {'action': 'prime', 'case': case, 'backend': 'user_cache'})))
        if primed.get('ok') is not True:
            raise ReplayFailure(f'{self.label} {case}: prime failed: {primed}')
        query = urllib.parse.urlencode({'action': 'measure', 'case': case, 'backend': 'user_cache',
                                        'operations': spec['operations'], 'expected_digest': primed['digest']})
        totals = []
        for count in requests:
            profile = profiles / f'{self.label}.{mode}.{case}.{count}.callgrind'
            output = self.request(query, ('-T', str(count)),
                                  (self.arguments.valgrind, '--tool=callgrind', '--callgrind-out-file=' + str(profile)))
            answered = output.count('"ok":true')
            if answered != count:
                raise ReplayFailure(f'{self.label} {case}: {answered} of {count} requests succeeded: {output[-500:]}')
            totals.append(callgrind_instructions(profile))
            if not self.arguments.keep_profiles:
                profile.unlink()
        return per_request(totals[0], totals[1], requests)

    def run(self, jobs, profiles):
        try:
            return {(mode, case): self.measure(mode, case, profiles) for mode, case in jobs}
        finally:
            remove_boundary_segments(self.lock_root)
            shutil.rmtree(self.lock_root, ignore_errors=True)


def parse_requests(value):
    low, high = (int(part) for part in value.split(','))
    if not 0 < low < high:
        raise argparse.ArgumentTypeError('expected LOW,HIGH with 0 < LOW < HIGH')
    return low, high


def parse_arguments(argv):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--php-cgi', default=str(HARNESS_ROOT.parent / 'sapi/cgi/php-cgi'),
                        help='php-cgi of the build under test. Default: ../sapi/cgi/php-cgi')
    parser.add_argument('--before', help='php-cgi of a baseline build to compare against')
    parser.add_argument('--modes', default='once,hot', help='once, hot or both (comma separated)')
    parser.add_argument('--cases', help='comma separated cases. Default: the FPM case lists of benchmark.sh')
    parser.add_argument('--once-requests', type=parse_requests, default=MODES['once']['requests'])
    parser.add_argument('--hot-requests', type=parse_requests, default=MODES['hot']['requests'])
    parser.add_argument('--shm-size-mb', type=int, default=128)
    parser.add_argument('--php-ini', default=str(HARNESS_ROOT / 'php.ini'))
    parser.add_argument('--valgrind', default='valgrind')
    parser.add_argument('--timeout', type=int, default=1800, help='seconds per php-cgi process')
    parser.add_argument('--results-dir', help='Default: results/fpm-instructions-<UTC timestamp>')
    parser.add_argument('--keep-profiles', action='store_true', help='keep the callgrind profiles')
    arguments = parser.parse_args(argv)
    arguments.modes = [mode for mode in arguments.modes.split(',') if mode]
    unknown = [mode for mode in arguments.modes if mode not in MODES]
    if unknown:
        parser.error('unknown mode: ' + ', '.join(unknown))
    arguments.requests = {'once': arguments.once_requests, 'hot': arguments.hot_requests}
    return arguments


def main(argv=None):
    arguments = parse_arguments(sys.argv[1:] if argv is None else argv)
    if shutil.which(arguments.valgrind) is None:
        raise ReplayFailure('valgrind is required')
    stamp = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')
    results = Path(arguments.results_dir or HARNESS_ROOT / f'results/fpm-instructions-{stamp}').resolve()
    profiles = results / 'profiles'
    profiles.mkdir(parents=True, exist_ok=True)
    jobs = [(mode, case) for mode in arguments.modes
            for case in (arguments.cases.split(',') if arguments.cases else default_cases(MODES[mode]['case_list']))]
    builds = [Build('current', arguments.php_cgi, arguments)]
    if arguments.before:
        builds.append(Build('before', arguments.before, arguments))
    with benchmark_lock(), ThreadPoolExecutor(max_workers=len(builds)) as pool:
        measured = dict(zip((build.label for build in builds),
                            pool.map(lambda build: build.run(jobs, profiles), builds)))
    rows = []
    for mode, case in jobs:
        row = {'mode': mode, 'case': case, 'operations': MODES[mode]['operations'],
               'requests': list(arguments.requests[mode]), 'current_ir': measured['current'][(mode, case)]}
        if 'before' in measured:
            row['before_ir'] = measured['before'][(mode, case)]
            row['delta_percent'] = delta_percent(row['before_ir'], row['current_ir'])
        rows.append(row)
    report = {
        'generated_at': stamp,
        'valgrind': subprocess.run([arguments.valgrind, '--version'], capture_output=True, text=True).stdout.strip(),
        'builds': {build.label: {'php_cgi': build.php_cgi, 'sha256': file_sha256(build.php_cgi)} for build in builds},
        'shm_size_mb': arguments.shm_size_mb,
        'php_ini': arguments.php_ini,
        'rows': rows,
    }
    (results / 'fpm-instructions.json').write_text(json.dumps(report, indent=2) + '\n')
    if not any(profiles.iterdir()):
        profiles.rmdir()
    print(f"{'mode':5} {'case':32} {'current Ir':>12}" + (f" {'before Ir':>12} {'delta':>8}" if arguments.before else ''))
    for row in rows:
        line = f"{row['mode']:5} {row['case']:32} {row['current_ir']:12.0f}"
        if 'before_ir' in row:
            line += f" {row['before_ir']:12.0f} {row['delta_percent']:+7.2f}%"
        print(line)
    print(f'Results: {results / "fpm-instructions.json"}')
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except ReplayFailure as failure:
        print(f'error: {failure}', file=sys.stderr)
        sys.exit(1)
