<?php

declare(strict_types=1);

require_once __DIR__ . '/UserCacheBenchmark.php';

/**
 * LRU eviction pressure probe.
 *
 * Fills each backend with distinct keys of one payload until it reports
 * capacity pressure (UserCache: LRU eviction or full-clear expunge count
 * grows; APCu: an expunge wipes the segment), then measures new-key stores
 * and hot-key fetches while the cache stays at capacity. APCu serializer
 * variants are INI_SYSTEM settings and allocator state carries across
 * clear(), so every (backend, case) pair is measured in its own worker
 * process and the rows are merged into one JSON file.
 */
interface UcEvictionBackend
{
	public function name(): string;
	public function label(): string;
	public function available(): bool;
	public function unavailableReason(): ?string;
	public function clear(): void;
	public function store(string $key, mixed $value): bool;
	/** True when the key was found; a miss is not an error here. */
	public function fetch(string $key): bool;
	/** Existence probe that must not refresh recency. */
	public function has(string $key): bool;
	/** LRU eviction and full-clear counters, used bytes and entry count from one cheap status read. */
	public function snapshot(): array;
	public function segmentBytes(): ?int;
}

abstract class UcEvictionAbstractBackend implements UcEvictionBackend
{
	protected bool $available = true;
	protected ?string $unavailableReason = null;

	public function available(): bool
	{
		return $this->available;
	}

	public function unavailableReason(): ?string
	{
		return $this->unavailableReason;
	}

	protected function unavailable(string $reason): void
	{
		$this->available = false;
		$this->unavailableReason = $reason;
	}
}

final class UcEvictionUserCacheBackend extends UcEvictionAbstractBackend
{
	private ?UserCache\Cache $cache = null;
	private static ?stdClass $default = null;

	public function __construct()
	{
		if (!class_exists('UserCache\Cache')) {
			$this->unavailable('UserCache\Cache class is not available');
			return;
		}

		$this->cache = UserCache\Cache::getPool('eviction-probe');
		[$available, $reason] = uc_bench_user_cache_status();
		if (!$available) {
			$this->unavailable($reason ?? 'UserCache\Cache is unavailable');
		}
	}

	public function name(): string
	{
		return 'user_cache';
	}

	public function label(): string
	{
		return 'UserCache\Cache store/fetch under LRU eviction';
	}

	public function clear(): void
	{
		if ($this->cache === null || !$this->cache->clear()) {
			throw new RuntimeException('UserCache\Cache::clear() failed');
		}
	}

	public function store(string $key, mixed $value): bool
	{
		return $this->cache->store($key, $value);
	}

	public function fetch(string $key): bool
	{
		$default = self::$default ??= new stdClass();

		return $this->cache->fetch($key, $default) !== $default;
	}

	public function has(string $key): bool
	{
		return $this->cache->has($key);
	}

	public function snapshot(): array
	{
		$status = UserCache\Cache::getStatus();

		return [
			'evictions' => $status->getEvictionCount(),
			'expunges' => method_exists($status, 'getExpungeCount') ? $status->getExpungeCount() : 0,
			'used' => $status->getUsedMemory(),
			'entries' => $status->getEntryCount(),
		];
	}

	public function segmentBytes(): ?int
	{
		return UserCache\Cache::getStatus()->getSharedMemorySize();
	}
}

final class UcEvictionApcuBackend extends UcEvictionAbstractBackend
{
	public function __construct(
		private readonly string $backendName,
		private readonly string $backendLabel,
		private readonly string $expectedSerializer,
		private readonly bool $requiresIgbinary,
	) {
		if (!function_exists('apcu_fetch') || !function_exists('apcu_store') || !function_exists('apcu_clear_cache')) {
			$this->unavailable('APCu extension is not loaded');
			return;
		}
		if (function_exists('apcu_enabled') && !apcu_enabled()) {
			$this->unavailable('APCu is loaded but disabled; use apc.enable_cli=1 for CLI runs');
			return;
		}
		$actualSerializer = (string) ini_get('apc.serializer');
		if ($actualSerializer !== $this->expectedSerializer) {
			$this->unavailable('APCu serializer is ' . $actualSerializer . '; expected ' . $this->expectedSerializer);
			return;
		}
		if ($this->requiresIgbinary && (!function_exists('igbinary_serialize') || !function_exists('igbinary_unserialize'))) {
			$this->unavailable('igbinary extension is not loaded');
		}
	}

	public function name(): string
	{
		return $this->backendName;
	}

	public function label(): string
	{
		return $this->backendLabel;
	}

	public function clear(): void
	{
		if (!apcu_clear_cache()) {
			throw new RuntimeException('apcu_clear_cache() failed for ' . $this->backendName);
		}
	}

	public function store(string $key, mixed $value): bool
	{
		return apcu_store($key, $value) === true;
	}

	public function fetch(string $key): bool
	{
		$success = false;
		apcu_fetch($key, $success);

		return $success;
	}

	public function has(string $key): bool
	{
		return apcu_exists($key) === true;
	}

	public function snapshot(): array
	{
		$info = apcu_cache_info(true);
		$sma = apcu_sma_info(true);

		/* APCu has no per-entry eviction; running out of room wipes the segment. */
		return [
			'evictions' => 0,
			'expunges' => (int) ($info['expunges'] ?? 0),
			'used' => (int) ($sma['seg_size'] ?? 0) - (int) ($sma['avail_mem'] ?? 0),
			'entries' => (int) ($info['num_entries'] ?? 0),
		];
	}

	public function segmentBytes(): ?int
	{
		$sma = apcu_sma_info(true);

		return isset($sma['seg_size']) ? (int) $sma['seg_size'] : null;
	}
}

final class UcEvictionProbeRunner
{
	private const BACKEND_ORDER = ['user_cache', 'apcu', 'apcu_igbinary'];
	private const BACKEND_PHP_ARGS = [
		'user_cache' => [],
		'apcu' => ['-d', 'apc.serializer=php'],
		'apcu_igbinary' => ['-d', 'apc.serializer=igbinary'],
	];
	/* Guard against a backend that never reports pressure. */
	private const FILL_ENTRY_CAP = 4000000;

	private array $cases = ['constant_array', 'metadata_object_read', 'large_string'];
	private array $backends = self::BACKEND_ORDER;
	private int $storeOperations = 2000;
	private int $hotKeys = 64;
	private int $iterations = 5;
	private int $warmup = 1;
	private string $shmSize = '128M';
	private ?string $apcuSo = null;
	private ?string $igbinarySo = null;
	private bool $isolate = true;
	private ?string $workerOutput = null;
	private string $output;
	private int $keySerial = 0;

	public function __construct()
	{
		$this->output = dirname(__DIR__) . '/results/eviction-probe-' . gmdate('Ymd\THis\Z') . '.json';
	}

	public function run(array $argv): int
	{
		$this->parse($argv);

		if ($this->workerOutput !== null) {
			$this->writeJson($this->workerOutput, $this->measureAll());

			return 0;
		}

		$result = $this->isolate ? $this->coordinate() : $this->measureAll();
		$result = [
			'generated_at' => gmdate(DATE_ATOM),
			'options' => [
				'cases' => $this->cases,
				'backends' => $this->backends,
				'store_operations' => $this->storeOperations,
				'hot_keys' => $this->hotKeys,
				'iterations' => $this->iterations,
				'warmup' => $this->warmup,
				'shm_size' => $this->shmSize,
				'isolate' => $this->isolate,
			],
		] + $result;

		$this->writeJson($this->output, $result);
		$this->printSummary($result);

		return $result['rows'] === [] ? 1 : 0;
	}

	private function parse(array $argv): void
	{
		for ($i = 1; $i < count($argv); $i++) {
			$arg = $argv[$i];
			switch ($arg) {
				case '--cases':
					$this->cases = $this->csv($this->value($argv, ++$i, $arg));
					break;
				case '--backends':
					$this->backends = $this->csv($this->value($argv, ++$i, $arg));
					foreach ($this->backends as $backend) {
						if (!isset(self::BACKEND_PHP_ARGS[$backend])) {
							throw new InvalidArgumentException('Unknown backend: ' . $backend);
						}
					}
					break;
				case '--store-operations':
					$this->storeOperations = $this->positiveInt($this->value($argv, ++$i, $arg), $arg);
					break;
				case '--hot-keys':
					$this->hotKeys = $this->positiveInt($this->value($argv, ++$i, $arg), $arg);
					break;
				case '--iterations':
					$this->iterations = $this->positiveInt($this->value($argv, ++$i, $arg), $arg);
					break;
				case '--warmup':
					$this->warmup = $this->nonNegativeInt($this->value($argv, ++$i, $arg), $arg);
					break;
				case '--shm-size':
					$this->shmSize = $this->value($argv, ++$i, $arg);
					break;
				case '--apcu-so':
					$this->apcuSo = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--igbinary-so':
					$this->igbinarySo = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--no-isolate':
					$this->isolate = false;
					break;
				case '--worker-output':
					$this->workerOutput = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--output':
					$this->output = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '-h':
				case '--help':
					$this->usage();
					exit(0);
				default:
					throw new InvalidArgumentException('Unknown argument: ' . $arg);
			}
		}
	}

	private function usage(): void
	{
		fwrite(STDOUT, "Usage: php scripts/benchmark_user_cache_eviction_probe.php [--cases a,b] [--backends a,b] [--store-operations N] [--hot-keys N] [--iterations N] [--warmup N] [--shm-size SIZE] [--apcu-so FILE] [--igbinary-so FILE] [--no-isolate] [--output FILE]\n"
			. "  By default one worker process per (backend, case) is spawned with the shared-cache INI settings\n"
			. "  (user_cache.shm_size and apc.shm_size both set to --shm-size) plus the backend's apc.serializer.\n"
			. "  --no-isolate measures in the current process; load the extensions and INI settings yourself.\n");
	}

	/**
	 * Spawn one worker per (backend, case): APCu serializer variants need
	 * their own INI_SYSTEM settings and a fresh segment keeps one payload's
	 * fragmentation from changing how many entries of the next one fit.
	 */
	private function coordinate(): array
	{
		$result = [
			'environment' => null,
			'backends' => [],
			'cases' => [],
			'rows' => [],
			'failures' => [],
		];
		$phpArgs = $this->workerPhpArgs();
		uc_bench_ensure_dir(dirname($this->output));
		echo 'Worker PHP args: ' . implode(' ', $phpArgs) . "\n";

		foreach ($this->backends as $backendName) {
			foreach ($this->cases as $caseName) {
				$workerOutput = tempnam(dirname($this->output), 'uc-eviction-worker-');
				if ($workerOutput === false) {
					throw new RuntimeException('Unable to create worker result file in: ' . dirname($this->output));
				}

				try {
					$this->mergeWorkerResult($result, $this->runWorker($phpArgs, $backendName, $caseName, $workerOutput));
				} catch (Throwable $throwable) {
					$result['failures'][] = [
						'case' => $caseName,
						'backend' => $backendName,
						'error_class' => $throwable::class,
						'error' => $throwable->getMessage(),
					];
				} finally {
					if (is_file($workerOutput)) {
						unlink($workerOutput);
					}
				}
			}
		}

		$result['environment'] ??= $this->environment();

		return $result;
	}

	private function runWorker(array $phpArgs, string $backendName, string $caseName, string $workerOutput): array
	{
		$command = array_merge(
			[PHP_BINARY],
			$phpArgs,
			self::BACKEND_PHP_ARGS[$backendName],
			[
				__FILE__,
				'--worker-output',
				$workerOutput,
				'--backends',
				$backendName,
				'--cases',
				$caseName,
				'--store-operations',
				(string) $this->storeOperations,
				'--hot-keys',
				(string) $this->hotKeys,
				'--iterations',
				(string) $this->iterations,
				'--warmup',
				(string) $this->warmup,
			],
		);
		echo 'Worker ' . $backendName . '/' . $caseName . ' ' . implode(' ', self::BACKEND_PHP_ARGS[$backendName]) . "\n";
		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__));
		if (!is_resource($process)) {
			throw new RuntimeException('Failed to start worker for ' . $backendName . '/' . $caseName);
		}
		fclose($pipes[0]);
		$exitCode = proc_close($process);
		if ($exitCode !== 0) {
			throw new RuntimeException('Worker for ' . $backendName . '/' . $caseName . ' exited with status ' . $exitCode);
		}

		$json = file_get_contents($workerOutput);
		$workerResult = $json === false ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($workerResult)) {
			throw new RuntimeException('Worker for ' . $backendName . '/' . $caseName . ' produced no result');
		}

		return $workerResult;
	}

	private function mergeWorkerResult(array &$result, array $workerResult): void
	{
		$result['environment'] ??= $workerResult['environment'] ?? null;
		$result['backends'] += $workerResult['backends'] ?? [];
		$result['cases'] += $workerResult['cases'] ?? [];
		array_push($result['rows'], ...($workerResult['rows'] ?? []));
		array_push($result['failures'], ...($workerResult['failures'] ?? []));
	}

	private function workerPhpArgs(): array
	{
		$args = [
			'-d', 'opcache.enable=1',
			'-d', 'opcache.enable_cli=1',
			'-d', 'opcache.jit=0',
			'-d', 'user_cache.enable=1',
			'-d', 'user_cache.enable_cli=1',
			'-d', 'user_cache.shm_size=' . $this->shmSize,
			'-d', 'apc.enable_cli=1',
			'-d', 'apc.shm_size=' . $this->shmSize,
		];
		/* igbinary registers its APCu serializer at MINIT; load it first. */
		if ($this->igbinarySo !== null) {
			array_push($args, '-d', 'extension=' . $this->igbinarySo);
		}
		if ($this->apcuSo !== null) {
			array_push($args, '-d', 'extension=' . $this->apcuSo);
		}

		return $args;
	}

	private function measureAll(): array
	{
		$cases = UcBenchPayloadFactory::select($this->cases);
		$backends = $this->selectBackends();
		$backendInfo = [];
		$rows = [];
		$failures = [];

		foreach ($backends as $backend) {
			$backendInfo[$backend->name()] = [
				'label' => $backend->label(),
				'available' => $backend->available(),
				'unavailable_reason' => $backend->unavailableReason(),
			];
			if (!$backend->available()) {
				$failures[] = [
					'case' => null,
					'backend' => $backend->name(),
					'error_class' => null,
					'error' => $backend->unavailableReason(),
				];
				continue;
			}

			foreach ($cases as $caseName => $case) {
				try {
					$rows[] = $this->measure($backend, $caseName, $case);
				} catch (Throwable $throwable) {
					$failures[] = [
						'case' => $caseName,
						'backend' => $backend->name(),
						'error_class' => $throwable::class,
						'error' => $throwable->getMessage(),
					];
				}
			}
		}

		return [
			'environment' => $this->environment(),
			'backends' => $backendInfo,
			'cases' => array_map(
				static fn (array $case): array => [
					'label' => $case['label'],
					'description' => $case['description'],
				],
				$cases,
			),
			'rows' => $rows,
			'failures' => $failures,
		];
	}

	private function selectBackends(): array
	{
		$all = [
			'user_cache' => static fn (): UcEvictionBackend => new UcEvictionUserCacheBackend(),
			'apcu' => static fn (): UcEvictionBackend => new UcEvictionApcuBackend('apcu', 'APCu/php store/fetch under expunge', 'php', false),
			'apcu_igbinary' => static fn (): UcEvictionBackend => new UcEvictionApcuBackend('apcu_igbinary', 'APCu/igbinary store/fetch under expunge', 'igbinary', true),
		];

		$selected = [];
		foreach ($this->backends as $name) {
			$selected[] = $all[$name]();
		}

		return $selected;
	}

	private function measure(UcEvictionBackend $backend, string $caseName, array $case): array
	{
		$payload = $case['build']();
		$prefix = 'eviction:' . $caseName . ':';
		$calibration = $this->calibrate($backend, $payload, $prefix);
		$capacity = $calibration['fill_entries'];
		if ($capacity < 2) {
			throw new RuntimeException('Cache holds fewer than two entries of this payload (' . $calibration['fill_stop_reason'] . ')');
		}

		/* Small caches cannot take N stores without pressure: clamp the
		 * no-pressure phase to what fits and keep the hot set at most half
		 * of the capacity so new-key stores still have fill keys to evict. */
		$roomOperations = min($this->storeOperations, $capacity);
		$hotKeys = min($this->hotKeys, max(1, intdiv($capacity, 2)));

		for ($i = 0; $i < $this->warmup; $i++) {
			$this->iteration($backend, $payload, $prefix, $capacity, $roomOperations, $hotKeys);
		}
		$samples = [];
		for ($i = 0; $i < $this->iterations; $i++) {
			$samples[] = $this->iteration($backend, $payload, $prefix, $capacity, $roomOperations, $hotKeys);
		}

		$storeRoom = array_column($samples, 'store_room_us');
		$storePressure = array_column($samples, 'store_pressure_us');
		$fetchHot = array_column($samples, 'fetch_hot_pressure_us');
		$storeRoomUs = $this->median($storeRoom);
		$storePressureUs = $this->median($storePressure);

		return [
			'case' => $caseName,
			'case_label' => $case['label'],
			'backend' => $backend->name(),
			'segment_bytes' => $backend->segmentBytes(),
			'store_operations' => $this->storeOperations,
			'room_operations' => $roomOperations,
			'hot_keys' => $hotKeys,
			'iterations' => $this->iterations,
			'fill_entries' => $capacity,
			'fill_entry_count' => $calibration['fill_entry_count'],
			'fill_used_bytes' => $calibration['fill_used_bytes'],
			'fill_stop_reason' => $calibration['fill_stop_reason'],
			'store_room_us' => $storeRoomUs,
			'store_room_samples_us' => $storeRoom,
			'store_pressure_us' => $storePressureUs,
			'store_pressure_samples_us' => $storePressure,
			'store_pressure_max_op_us' => max(array_column($samples, 'store_pressure_max_op_us')),
			'store_pressure_evictions' => $this->median(array_column($samples, 'store_pressure_evictions')),
			'store_pressure_expunges' => $this->median(array_column($samples, 'store_pressure_expunges')),
			'store_pressure_failures' => array_sum(array_column($samples, 'store_pressure_failures')),
			'pressure_room_ratio' => $storeRoomUs > 0.0 ? $storePressureUs / $storeRoomUs : null,
			'fetch_hot_pressure_us' => $this->median($fetchHot),
			'fetch_hot_pressure_samples_us' => $fetchHot,
			'hot_hit_ratio' => $this->median(array_column($samples, 'hot_hit_ratio')),
			'hot_retained_ratio' => $this->median(array_column($samples, 'hot_retained_ratio')),
			'recent_retained_ratio' => $this->median(array_column($samples, 'recent_retained_ratio')),
			'prepare_early_pressure_count' => array_sum(array_column($samples, 'prepare_early_pressure_count')),
		];
	}

	/**
	 * Fill a cleared cache with distinct keys until the backend reports
	 * pressure. Returns the number of entries that fit before the signal and
	 * the used bytes / entry count observed right before the triggering store.
	 */
	private function calibrate(UcEvictionBackend $backend, mixed $payload, string $prefix): array
	{
		$backend->clear();
		$this->assertEmpty($backend);
		$previous = $backend->snapshot();
		$base = $previous;
		$stored = 0;
		$reason = 'cap';

		while ($stored < self::FILL_ENTRY_CAP) {
			if (!$backend->store($this->nextKey($prefix), $payload)) {
				$reason = 'store_failed';
				break;
			}
			$stored++;
			$current = $backend->snapshot();
			$reason = self::pressureReason($base, $current, $previous);
			if ($reason !== null) {
				break;
			}
			$reason = 'cap';
			$previous = $current;
		}

		return [
			'fill_entries' => $reason === 'cap' ? $stored : $stored - ($reason === 'store_failed' ? 0 : 1),
			'fill_entry_count' => $previous['entries'],
			'fill_used_bytes' => $previous['used'],
			'fill_stop_reason' => $reason,
		];
	}

	private function iteration(UcEvictionBackend $backend, mixed $payload, string $prefix, int $capacity, int $roomOperations, int $hotKeys): array
	{
		$operations = $this->storeOperations;

		/* Phase 1: new-key stores into a cleared cache, no pressure. */
		$backend->clear();
		$this->assertEmpty($backend);
		$keys = $this->keys($prefix, $roomOperations);
		$failed = 0;
		$started = hrtime(true);
		foreach ($keys as $key) {
			if (!$backend->store($key, $payload)) {
				$failed++;
			}
		}
		$roomUs = ((hrtime(true) - $started) / 1000) / $roomOperations;
		if ($failed > 0) {
			throw new RuntimeException($backend->name() . ' rejected ' . $failed . ' stores while the cache had room');
		}

		/* Phase 2: new-key stores while at capacity; every store must make room. */
		$prepareHits = 0;
		$this->prepareAtCapacity($backend, $payload, $prefix, $capacity, $hotKeys, $prepareHits);
		$before = $backend->snapshot();
		$keys = $this->keys($prefix, $operations);
		$failed = 0;
		$total = 0;
		$maxOp = 0;
		foreach ($keys as $key) {
			$started = hrtime(true);
			$ok = $backend->store($key, $payload);
			$elapsed = hrtime(true) - $started;
			$total += $elapsed;
			if ($elapsed > $maxOp) {
				$maxOp = $elapsed;
			}
			if (!$ok) {
				$failed++;
			}
		}
		$after = $backend->snapshot();
		$pressureUs = ($total / 1000) / $operations;
		$pressureEvictions = $after['evictions'] - $before['evictions'];
		$pressureExpunges = $after['expunges'] - $before['expunges'];

		/* Phase 3: hot-key fetches interleaved with new-key stores at capacity.
		 * The hot set is stored first, then touched once so it is recent when
		 * the pressure starts. */
		$hot = $this->prepareAtCapacity($backend, $payload, $prefix, $capacity, $hotKeys, $prepareHits);
		foreach ($hot as $key) {
			$backend->fetch($key);
		}
		$keys = $this->keys($prefix, $operations);
		$hits = 0;
		$total = 0;
		$index = 0;
		foreach ($keys as $key) {
			$backend->store($key, $payload);
			$hotKey = $hot[$index % $hotKeys];
			$index++;
			$started = hrtime(true);
			$hit = $backend->fetch($hotKey);
			$total += hrtime(true) - $started;
			if ($hit) {
				$hits++;
			}
		}
		$hotFetchUs = ($total / 1000) / $operations;

		return [
			'store_room_us' => $roomUs,
			'store_pressure_us' => $pressureUs,
			'store_pressure_max_op_us' => $maxOp / 1000,
			'store_pressure_evictions' => $pressureEvictions,
			'store_pressure_expunges' => $pressureExpunges,
			'store_pressure_failures' => $failed,
			'fetch_hot_pressure_us' => $hotFetchUs,
			'hot_hit_ratio' => $hits / $operations,
			'hot_retained_ratio' => $this->presentRatio($backend, $hot),
			'recent_retained_ratio' => $this->presentRatio($backend, $keys),
			'prepare_early_pressure_count' => $prepareHits,
		];
	}

	/**
	 * Clear, store the hot set first, then fill up to the calibrated capacity
	 * so the next new-key store has to evict. Returns the hot keys. Allocator
	 * drift can trigger pressure early; that is counted, not treated as an error.
	 */
	private function prepareAtCapacity(UcEvictionBackend $backend, mixed $payload, string $prefix, int $capacity, int $hotKeys, int &$prepareHits): array
	{
		$backend->clear();
		$this->assertEmpty($backend);
		$hot = $this->keys($prefix, $hotKeys);
		foreach ($hot as $key) {
			if (!$backend->store($key, $payload)) {
				throw new RuntimeException($backend->name() . ' rejected a hot-set store into an empty cache');
			}
		}

		$base = $backend->snapshot();
		$previous = $base;
		$remaining = $capacity - $hotKeys;
		for ($i = 0; $i < $remaining; $i++) {
			if (!$backend->store($this->nextKey($prefix), $payload)) {
				$prepareHits++;
				break;
			}
			$current = $backend->snapshot();
			if (self::pressureReason($base, $current, $previous) !== null) {
				$prepareHits++;
				break;
			}
			$previous = $current;
		}

		return $hot;
	}

	/** Name of the pressure signal that fired between two snapshots, or null. */
	private static function pressureReason(array $base, array $current, array $previous): ?string
	{
		if ($current['evictions'] > $base['evictions']) {
			return 'eviction';
		}
		if ($current['expunges'] > $base['expunges']) {
			return 'expunge';
		}
		if ($current['entries'] < $previous['entries']) {
			return 'entry_drop';
		}

		return null;
	}

	private function presentRatio(UcEvictionBackend $backend, array $keys): float
	{
		$present = 0;
		foreach ($keys as $key) {
			if ($backend->has($key)) {
				$present++;
			}
		}

		return $present / max(1, count($keys));
	}

	private function assertEmpty(UcEvictionBackend $backend): void
	{
		$entries = $backend->snapshot()['entries'];
		if ($entries !== 0) {
			throw new RuntimeException($backend->name() . ' still reports ' . $entries . ' entries after clear()');
		}
	}

	private function keys(string $prefix, int $count): array
	{
		$keys = [];
		for ($i = 0; $i < $count; $i++) {
			$keys[] = $this->nextKey($prefix);
		}

		return $keys;
	}

	/* Fixed-width serials keep key length, and therefore capacity, constant across fills. */
	private function nextKey(string $prefix): string
	{
		return sprintf('%s%010d', $prefix, $this->keySerial++);
	}

	private function environment(): array
	{
		return [
			'php_version' => PHP_VERSION,
			'php_sapi' => PHP_SAPI,
			'php_binary' => PHP_BINARY,
			'opcache_enable_cli' => ini_get('opcache.enable_cli'),
			'opcache_jit' => ini_get('opcache.jit'),
			'user_cache_shm_size' => ini_get('user_cache.shm_size'),
			'user_cache_eviction_policy' => ini_get('user_cache.eviction_policy'),
			'apc_shm_size' => ini_get('apc.shm_size'),
			'apcu' => extension_loaded('apcu'),
			'igbinary' => extension_loaded('igbinary'),
		];
	}

	private function printSummary(array $result): void
	{
		echo 'Output: ' . $this->output . "\n";
		echo "case\tbackend\tfill_entries\tfill_used_mib\tstop\troom_us/op\tpressure_us/op\tpressure/room\tevictions\texpunges\thot_fetch_us\thot_hit\thot_retained\trecent_retained\n";
		foreach ($result['rows'] as $row) {
			printf(
				"%s\t%s\t%d\t%.2f\t%s\t%.3f\t%.3f\t%.2fx\t%.0f\t%.0f\t%.3f\t%.3f\t%.3f\t%.3f\n",
				$row['case'],
				$row['backend'],
				$row['fill_entries'],
				$row['fill_used_bytes'] / 1048576,
				$row['fill_stop_reason'],
				$row['store_room_us'],
				$row['store_pressure_us'],
				$row['pressure_room_ratio'] ?? 0.0,
				$row['store_pressure_evictions'],
				$row['store_pressure_expunges'],
				$row['fetch_hot_pressure_us'],
				$row['hot_hit_ratio'],
				$row['hot_retained_ratio'],
				$row['recent_retained_ratio'],
			);
		}
		foreach ($result['failures'] as $failure) {
			fprintf(STDERR, "FAIL %s/%s: %s\n", $failure['case'] ?? '-', $failure['backend'] ?? '-', $failure['error']);
		}
	}

	private function writeJson(string $path, array $payload): void
	{
		$dir = dirname($path);
		if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
			throw new RuntimeException('Unable to create output directory: ' . $dir);
		}
		file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
	}

	private function value(array $argv, int $offset, string $option): string
	{
		if (!isset($argv[$offset]) || str_starts_with($argv[$offset], '--')) {
			throw new InvalidArgumentException($option . ' requires a value');
		}

		return $argv[$offset];
	}

	private function csv(string $value): array
	{
		$items = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== ''));
		if ($items === []) {
			throw new InvalidArgumentException('CSV option must not be empty');
		}

		return $items;
	}

	private function positiveInt(string $value, string $option): int
	{
		if (!preg_match('/^[1-9][0-9]*$/', $value)) {
			throw new InvalidArgumentException($option . ' must be a positive integer');
		}

		return (int) $value;
	}

	private function nonNegativeInt(string $value, string $option): int
	{
		if (!preg_match('/^(0|[1-9][0-9]*)$/', $value)) {
			throw new InvalidArgumentException($option . ' must be a non-negative integer');
		}

		return (int) $value;
	}

	private function absolutePath(string $path): string
	{
		if ($path === '') {
			throw new InvalidArgumentException('Path must not be empty');
		}
		if ($path[0] === '/') {
			return $path;
		}

		return getcwd() . '/' . $path;
	}

	private function median(array $values): float
	{
		sort($values, SORT_NUMERIC);
		$count = count($values);
		$middle = intdiv($count, 2);
		if ($count % 2 === 1) {
			return (float) $values[$middle];
		}

		return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2.0;
	}
}

try {
	exit((new UcEvictionProbeRunner())->run($argv));
} catch (Throwable $throwable) {
	fwrite(STDERR, 'Benchmark failed: ' . $throwable->getMessage() . "\n");
	exit(1);
}
