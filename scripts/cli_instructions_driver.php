<?php

declare(strict_types=1);
require_once __DIR__ . '/UserCacheBenchmark.php';

/*
 * One CLI benchmark loop for scripts/cli_instructions.py: the same work per
 * iteration as the standard suite (UcBenchRunner::readSample() / writeSample()
 * and the bulk benchmark), run a given number of times without timing.
 */

const UC_CLI_INSTRUCTIONS_KEY_SPACE = 32;

function uc_cli_instructions_fail(string $message): never
{
	fwrite(STDERR, $message . PHP_EOL);
	exit(1);
}

function uc_cli_instructions_backend(string $scope): UcBenchUserCacheBackend
{
	$backend = new UcBenchUserCacheBackend($scope);
	if (!$backend->available()) {
		uc_cli_instructions_fail('UserCache\Cache is unavailable: ' . ($backend->unavailableReason() ?? 'unknown reason'));
	}
	$backend->clear();

	return $backend;
}

function uc_cli_instructions_read(string $caseName, int $iterations): void
{
	$case = UcBenchPayloadFactory::select([$caseName])[$caseName];
	$backend = uc_cli_instructions_backend('cli-instructions');
	$key = 'read.' . $caseName;
	$payload = $case['build']();
	$expectedDigest = $case['digest']($payload);

	$backend->store($key, $payload);
	$payload = null;
	gc_collect_cycles();

	$value = $backend->fetch($key);
	if ($case['digest']($value) !== $expectedDigest) {
		uc_cli_instructions_fail('Digest mismatch for ' . $caseName);
	}
	$value = $backend->fetch($key);
	$value = null;
	gc_collect_cycles();

	$mutate = $case['mutate'];
	$probe = $case['probe'];
	$gcWasEnabled = $case['collect_cycles_after_fetch'] && gc_enabled();
	$readScore = 0;

	if ($gcWasEnabled) {
		gc_disable();
	}
	for ($i = 0; $i < $iterations; $i++) {
		$value = $backend->fetch($key);
		if ($probe !== null) {
			$readScore ^= $probe($value, $i);
		}
		if ($mutate !== null) {
			$mutate($value, $i);
		}
	}
	if ($gcWasEnabled) {
		gc_enable();
	}

	if ($case['digest']($backend->fetch($key)) !== $expectedDigest || $readScore === PHP_INT_MIN) {
		uc_cli_instructions_fail('Digest mismatch after the loop for ' . $caseName);
	}
}

function uc_cli_instructions_write(string $caseName, int $iterations): void
{
	$case = UcBenchPayloadFactory::select([$caseName])[$caseName];
	$backend = uc_cli_instructions_backend('cli-instructions');
	$baseKey = 'write.' . $caseName;
	$payload = $case['build']();

	for ($i = 0; $i < $iterations; $i++) {
		$backend->store($baseKey . '.' . ($i % UC_CLI_INSTRUCTIONS_KEY_SPACE), $payload);
	}
}

function uc_cli_instructions_bulk_values(int $keyCount): array
{
	$case = UcBenchPayloadFactory::select(['multi_key_config_read'])['multi_key_config_read'];
	$entries = array_values($case['build']()['entries']);
	$values = [];
	for ($i = 0; $i < $keyCount; $i++) {
		$entry = $entries[$i % count($entries)];
		$entry['name'] = 'bulk_config_' . $i;
		$entry['limits']['items'] += $i;
		$values['bulk:' . $i] = $entry;
	}

	return $values;
}

function uc_cli_instructions_bulk(string $caseName, int $iterations): void
{
	if (preg_match('/^(fetch_multiple|fetch_loop)_(\d+)$/', $caseName, $match) !== 1) {
		uc_cli_instructions_fail('Unknown bulk case: ' . $caseName);
	}

	$values = uc_cli_instructions_bulk_values((int) $match[2]);
	$keys = array_keys($values);
	$cache = UserCache\Cache::getPool('cli-instructions-bulk');
	if (!$cache->clear() || !$cache->storeMultiple($values)) {
		uc_cli_instructions_fail('UserCache\Cache::storeMultiple() failed');
	}

	$last = [];
	for ($i = 0; $i < $iterations; $i++) {
		if ($match[1] === 'fetch_multiple') {
			$last = $cache->fetchMultiple($keys);
			continue;
		}
		$last = [];
		foreach ($keys as $key) {
			$last[$key] = $cache->fetch($key);
		}
	}

	if ($iterations > 0 && $last !== $values) {
		uc_cli_instructions_fail('Bulk fetch returned different values for ' . $caseName);
	}
}

[, $mode, $caseName, $iterations] = $argv + [null, null, null, null];
if (!is_string($mode) || !is_string($caseName) || !is_string($iterations) || !ctype_digit($iterations)) {
	uc_cli_instructions_fail('Usage: php cli_instructions_driver.php read|write|bulk CASE ITERATIONS');
}

match ($mode) {
	'read' => uc_cli_instructions_read($caseName, (int) $iterations),
	'write' => uc_cli_instructions_write($caseName, (int) $iterations),
	'bulk' => uc_cli_instructions_bulk($caseName, (int) $iterations),
	default => uc_cli_instructions_fail('Unknown mode: ' . $mode),
};
