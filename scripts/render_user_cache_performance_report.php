<?php

declare(strict_types=1);

require_once __DIR__ . '/BenchmarkComparison.php';

final class UcPerformanceReport
{
	private const PRIMARY_RIVAL = 'apcu_igbinary';
	private const EMBEDDED_ID = 'embedded-result';
	private const REPORT_SCHEMA = 'user_cache_benchmark_report';
	private const REPORT_SCHEMA_VERSION = 1;
	private const AA_NOISE_LIMIT = 0.02;

	private ?string $cliReadPath = null;
	private ?string $cliWritePath = null;
	private ?string $residentPath = null;
	private array $fpmOncePaths = [];
	private array $fpmHotPaths = [];
	private array $bulkPaths = [];
	private ?string $persistencePath = null;
	private ?string $cpus = null;
	private string $yacLabel = 'Yac';
	private string $output;

	public function __construct()
	{
		$this->output = dirname(__DIR__) . '/BENCH_RESULT.html';
	}

	public function run(array $argv): int
	{
		$this->parse($argv);

		$cliRead = $this->cliReadPath !== null ? $this->readJson($this->cliReadPath) : null;
		$cliWrite = $this->cliWritePath !== null ? $this->readJson($this->cliWritePath) : null;
		$resident = $this->residentPath !== null ? $this->readJson($this->residentPath) : null;
		$fpmOnceRuns = $this->readFpmRuns($this->fpmOncePaths);
		$fpmHotRuns = $this->readFpmRuns($this->fpmHotPaths);
		$bulkRuns = array_map(fn (string $path): array => ['path' => $path, 'data' => $this->readJson($path)], $this->bulkPaths);
		$persistence = $this->persistencePath !== null ? $this->readPersistence($this->persistencePath) : null;

		if ($cliWrite === null && $cliRead !== null && ($cliRead['write'] ?? []) !== []) {
			$cliWrite = $cliRead;
		}

		if ($cliRead === null && $cliWrite === null && $resident === null && $fpmOnceRuns === [] && $fpmHotRuns === [] && $bulkRuns === []) {
			throw new RuntimeException('No benchmark result files were provided');
		}

		/* Links to related reports are relative to the resolved output directory. */
		$dir = dirname($this->output);
		if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
			throw new RuntimeException('Unable to create output directory: ' . $dir);
		}
		$html = $this->render($cliRead, $cliWrite, $resident, $fpmOnceRuns, $fpmHotRuns, $bulkRuns, $persistence);
		file_put_contents($this->output, $html);
		echo 'Wrote HTML report: ' . $this->output . "\n";

		return 0;
	}

	private function parse(array $argv): void
	{
		for ($i = 1; $i < count($argv); $i++) {
			$arg = $argv[$i];
			switch ($arg) {
				case '--cli-read':
					$this->cliReadPath = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--cli-write':
					$this->cliWritePath = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--resident':
					$this->residentPath = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--fpm-once':
					$this->fpmOncePaths[] = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--fpm-hot':
					$this->fpmHotPaths[] = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--bulk':
					$this->bulkPaths[] = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--persistence':
					$this->persistencePath = $this->absolutePath($this->value($argv, ++$i, $arg));
					break;
				case '--cpus':
					$this->cpus = $this->value($argv, ++$i, $arg);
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
		fwrite(STDOUT, "Usage: php scripts/render_user_cache_performance_report.php [--cli-read FILE] [--cli-write FILE] [--resident FILE] [--fpm-once FILE] [--fpm-hot FILE] [--bulk FILE]... [--persistence FILE] [--cpus LIST] [--output FILE]\n"
			. "  --persistence FILE   BENCH_RESULT_PERSISTENCE.html (embedded aggregate JSON) or its result.json; adds a FrankenPHP summary\n"
			. "  --cpus LIST          CPU set the measurements were pinned to\n"
			. "The report embeds its summary and every input file as JSON in <script id=\"" . self::EMBEDDED_ID . "\" type=\"application/json\">.\n");
	}

	private function readFpmRuns(array $paths): array
	{
		$runs = [];
		foreach ($paths as $index => $path) {
			$data = $this->readJson($path);
			$runs[] = [
				'path' => $path,
				'label' => $this->fpmRunLabel($data, $index),
				'data' => $data,
			];
		}

		return $runs;
	}

	private function render(?array $cliRead, ?array $cliWrite, ?array $resident, array $fpmOnceRuns, array $fpmHotRuns, array $bulkRuns, ?array $persistence): string
	{
		$generatedAt = gmdate(DATE_ATOM);
		$environment = $cliRead['environment'] ?? $fpmOnceRuns[0]['data']['environment'] ?? $fpmHotRuns[0]['data']['environment'] ?? [];
		/* Yac 3 has no yac.serializer; older results recorded 'php'. */
		$this->yacLabel = ($environment['ini']['yac.serializer'] ?? false) === 'php' ? 'Yac/php' : 'Yac';
		$aggregation = $this->aggregation($cliRead, $cliWrite, $resident, $fpmOnceRuns, $fpmHotRuns, $bulkRuns);
		$scenarios = $this->scenarios($cliRead, $cliWrite, $fpmOnceRuns, $fpmHotRuns);
		$headToHead = $this->headToHead(self::PRIMARY_RIVAL, $cliRead, $cliWrite, $fpmOnceRuns, $fpmHotRuns);
		$bulk = $this->bulkSummaries($bulkRuns);
		$persistenceSummary = $persistence !== null ? $this->persistenceSummary($persistence) : null;

		$sections = [
			['summary-apcu-igbinary', 'vs ' . $this->backendLabel(self::PRIMARY_RIVAL), $this->headToHeadSection(self::PRIMARY_RIVAL, $headToHead, $bulkRuns)],
			['summary-frankenphp', 'vs FrankenPHP', $this->persistenceSection($persistence, $persistenceSummary)],
			['cli-read', 'CLI read', $this->cliSection('cli-read', 'CLI Repeated Read', $cliRead, 'read', 'mean_operation_us', null)],
			['cli-store', 'CLI store', $this->cliSection('cli-store', 'CLI Store', $cliWrite, 'write', 'mean_store_us', 'store-tradeoff-note')],
			['fpm-once', 'FPM one fetch', $this->fpmSection('fpm-once', 'FPM One Fetch Per Request', $fpmOnceRuns, false)],
			['fpm-hot', 'FPM hot read', $this->fpmSection('fpm-hot', 'FPM Hot Read', $fpmHotRuns, true)],
			['memory', 'Memory', UcBenchComparison::memoryTable($cliRead['read'] ?? [], $this->backendLabel(...), 'memory')],
			['resident', 'Resident probe', $this->residentTable($resident, $cliRead)],
			['bulk-read', 'Bulk read', $this->bulkTables($bulkRuns)],
			['workloads', 'Workloads', $this->workloadsSection($cliRead, $cliWrite, $resident, $fpmOnceRuns, $fpmHotRuns, $bulkRuns)],
			['notes', 'Notes', $this->notesSection()],
			['environment', 'Environment', $this->environmentSection($cliRead, $fpmOnceRuns, $fpmHotRuns)],
			['data', 'Data', $this->dataSection($cliRead, $fpmOnceRuns, $fpmHotRuns, $bulkRuns)],
		];
		$sections = array_values(array_filter($sections, static fn (array $section): bool => $section[2] !== ''));
		$embedded = $this->embeddedData($generatedAt, $aggregation, $scenarios, $headToHead, $bulk, $persistenceSummary, $cliRead, $cliWrite, $resident, $fpmOnceRuns, $fpmHotRuns, $bulkRuns);

		return '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UserCache\Cache Performance Report</title>
<style>
:root {
  color-scheme: light;
  --ink: #17202a;
  --muted: #5f6b7a;
  --line: #d8e0e7;
  --panel: #f7f9fb;
  --accent: #13715f;
  --accent-soft: #dcefe9;
  --warn: #8c5a00;
  --warn-soft: #fff2d8;
}
body {
  margin: 0;
  color: var(--ink);
  background: #fff;
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
}
main {
  max-width: 1220px;
  margin: 0 auto;
  padding: 28px 20px 52px;
}
h1 {
  margin: 0 0 8px;
  font-size: 30px;
  line-height: 1.2;
  letter-spacing: 0;
}
h2 {
  margin: 30px 0 10px;
  font-size: 19px;
  letter-spacing: 0;
}
h3 {
  margin: 16px 0 6px;
  font-size: 15px;
  letter-spacing: 0;
}
p {
  color: var(--muted);
  line-height: 1.55;
}
a {
  color: var(--accent);
}
.toc {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin: 14px 0;
  font-size: 14px;
}
.cards {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
  gap: 12px;
  margin: 18px 0;
}
.card {
  border: 1px solid var(--line);
  border-radius: 8px;
  background: var(--panel);
  padding: 12px 14px;
}
.card strong {
  display: block;
  margin-top: 4px;
  font-size: 22px;
  line-height: 1.25;
  overflow-wrap: anywhere;
  word-break: break-word;
}
.ratio-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 4px 12px;
  margin: 10px 0 0;
  font-variant-numeric: tabular-nums;
}
.ratio-list dt,
.ratio-list dd {
  margin: 0;
}
.ratio-list dt {
  color: var(--muted);
}
.ratio-list dd {
  text-align: right;
  font-weight: 650;
}
.note {
  border: 1px solid var(--line);
  border-radius: 8px;
  background: var(--panel);
  padding: 10px 12px;
}
.note ul {
  margin: 6px 0 0;
  padding-left: 20px;
}
.note li {
  margin: 2px 0;
  line-height: 1.5;
}
.warn {
  border-color: #edc36a;
  background: var(--warn-soft);
  color: var(--warn);
}
.table-wrap {
  overflow-x: auto;
}
table {
  width: 100%;
  border-collapse: collapse;
  margin: 8px 0 20px;
  font-size: 14px;
}
.bulk-table {
  table-layout: fixed;
}
.bulk-table th:first-child {
  width: 42%;
}
th, td {
  border-bottom: 1px solid var(--line);
  padding: 8px 10px;
  text-align: left;
  vertical-align: top;
}
th {
  background: var(--panel);
  font-weight: 650;
}
td.num, th.num {
  text-align: right;
  font-variant-numeric: tabular-nums;
}
td.winner-cell { background: var(--accent-soft); }
td.slower-cell { background: var(--warn-soft); }
.ranking { display: block; white-space: nowrap; }
.memory-best { background: var(--accent-soft); font-weight: 700; }
.winner {
  color: var(--accent);
  font-weight: 700;
}
.muted {
  color: var(--muted);
}
.small {
  display: block;
  margin-top: 2px;
  color: var(--muted);
  font-size: 12px;
}
.note-link {
  display: block;
  margin-top: 4px;
  font-size: 12px;
}
.workload-link {
  color: inherit;
  text-decoration: none;
}
.workload-link:hover,
.workload-link:focus {
  text-decoration: underline;
}
code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 0.94em;
  overflow-wrap: anywhere;
  word-break: break-word;
}
</style>
</head>
<body>
<main>
<h1>UserCache\Cache Performance Report</h1>
' . $this->header($generatedAt, $aggregation, $scenarios) . '
' . $this->relatedReports() . '
' . $this->contents($sections) . '
<div class="cards">' . $this->cards($scenarios, $bulk, $persistenceSummary) . '</div>
' . implode("\n", array_column($sections, 2)) . '
</main>
<script id="' . self::EMBEDDED_ID . '" type="application/json">' . $this->encodeEmbedded($embedded) . '</script>
</body>
</html>
';
	}

	private function header(string $generatedAt, ?string $aggregation, array $scenarios): string
	{
		$rivals = [];
		foreach ($scenarios as $scenario) {
			foreach (array_keys($scenario['geomean_speedup']) as $backend) {
				$rivals[$backend] = $this->backendLabel($backend);
			}
		}
		$compared = $rivals !== [] ? ' with ' . self::h($this->sentenceList(array_values($rivals))) : '';

		return '<p>Compares <code>UserCache\Cache</code>' . $compared . ' on the same machine'
			. ($aggregation !== null ? '. Every value is the ' . self::h($aggregation) : '')
			. ($this->cpus !== null ? ', with all measurements pinned to CPUs ' . self::h($this->cpus) : '')
			. '. Generated at <code>' . self::h($generatedAt) . '</code>.</p>'
			. '<div class="note"><strong>How to read this report</strong><ul>'
			. '<li>Times are microseconds (µs) per operation, or per batch for bulk reads; lower is faster.</li>'
			. '<li><strong>Speedup</strong> is the other backend time divided by the UserCache time: above 1.00x UserCache is faster (green), below 1.00x it is slower (amber).</li>'
			. '<li><strong>Faster</strong> lists the backends from fastest to slowest, each as its time divided by the fastest time; the fastest cell is green, including ties.</li>'
			. '<li>Workload names link to a description of what each workload measures. The data behind this page is embedded as JSON (see <a href="#data">Data</a>).</li>'
			. '</ul></div>';
	}

	private function contents(array $sections): string
	{
		$html = '<nav class="toc" aria-label="Contents"><strong>Contents</strong>';
		foreach ($sections as [$id, $title]) {
			$html .= '<a href="#' . self::h($id) . '">' . self::h($title) . '</a>';
		}

		return $html . '</nav>';
	}

	private function cards(array $scenarios, array $bulk, ?array $persistenceSummary): string
	{
		$cards = [];
		foreach ($scenarios as $scenario) {
			$entries = [];
			foreach ($scenario['geomean_speedup'] as $backend => $speedup) {
				$entries['vs ' . $this->backendLabel($backend)] = $this->fasterText($speedup['geomean']);
			}
			$note = $scenario['key'] === 'cli_store' ? '<a class="note-link" href="#store-tradeoff-note">why stores are slower</a>' : '';
			$cards[] = $this->card($scenario['title'], 'UserCache fastest in ' . $scenario['user_cache_fastest'] . '/' . $scenario['workloads'], 'Geomean across workloads', $entries, $note);
		}

		if ($bulk !== []) {
			$fastest = count(array_filter($bulk, static fn (array $row): bool => $row['user_cache_fastest']));
			$entries = [];
			foreach ($bulk as $row) {
				if ($row['fastest_other'] !== null) {
					$entries[$this->keysLabel($row['keys']) . ' vs ' . $this->backendLabel($row['fastest_other'])] = $this->fasterText($row['speedup_vs_fastest_other']);
				}
			}
			$cards[] = $this->card('Bulk read with fetchMultiple()', 'UserCache fastest at ' . $fastest . '/' . count($bulk) . ' key counts', 'Against the fastest other backend', $entries);
		}

		if ($persistenceSummary !== null && $persistenceSummary['performance_evidence'] && $persistenceSummary['groups'] !== []) {
			$group = $persistenceSummary['groups'][0];
			$cards[] = $this->card('FrankenPHP: ' . $group['title'] . ' vs zval.h reference', 'UserCache faster in ' . $group['user_cache_faster'] . '/' . $group['cases'], 'Paired 95% intervals', [
				'Geomean' => $this->fasterText($group['geomean']),
				'Reference faster' => (string) $group['reference_faster'],
				'Within noise' => (string) $group['within_interval'],
			]);
		}

		return implode('', $cards);
	}

	private function card(string $title, string $headline, string $caption, array $entries, string $extra = ''): string
	{
		$html = '<div class="card">' . self::h($title) . '<strong>' . self::h($headline) . '</strong>';
		if ($entries !== []) {
			$html .= '<span class="small">' . self::h($caption) . '</span><dl class="ratio-list">';
			foreach ($entries as $term => $value) {
				$html .= '<dt>' . self::h((string) $term) . '</dt><dd>' . self::h($value) . '</dd>';
			}
			$html .= '</dl>';
		}

		return $html . $extra . '</div>';
	}

	private function scenarios(?array $cliRead, ?array $cliWrite, array $fpmOnceRuns, array $fpmHotRuns): array
	{
		$scenarios = [];
		if (($cliRead['read'] ?? []) !== []) {
			$scenarios[] = $this->scenario('cli_read', 'CLI repeated read', null, $cliRead['read'], 'median_us');
		}
		if (($cliWrite['write'] ?? []) !== []) {
			$scenarios[] = $this->scenario('cli_store', 'CLI store', null, $cliWrite['write'], 'median_us');
		}
		foreach ($fpmOnceRuns as $run) {
			$scenarios[] = $this->scenario('fpm_read_once', 'FPM one fetch/request (' . $run['label'] . ')', $run['label'], $run['data']['results'] ?? [], 'median_server_us_per_op');
		}
		foreach ($fpmHotRuns as $run) {
			$scenarios[] = $this->scenario('fpm_read_hot', 'FPM hot read (' . $run['label'] . ')', $run['label'], $run['data']['results'] ?? [], 'median_server_us_per_op');
		}

		return $scenarios;
	}

	private function scenario(string $key, string $title, ?string $run, array $rows, string $metric): array
	{
		$groups = $this->groupRows($rows);
		$fastest = 0;
		foreach ($groups as $caseRows) {
			if ($this->bestBackend($caseRows, $metric) === 'user_cache') {
				$fastest++;
			}
		}

		$speedups = [];
		foreach ($this->backendOrderForRows($rows) as $backend) {
			if ($backend === 'user_cache') {
				continue;
			}
			$values = $this->speedups($rows, $metric, $backend);
			if ($values !== []) {
				$speedups[$backend] = ['geomean' => $this->geomean(array_values($values)), 'workloads' => count($values)];
			}
		}
		uasort($speedups, static fn (array $a, array $b): int => $a['geomean'] <=> $b['geomean']);

		return [
			'key' => $key,
			'title' => $title,
			'run' => $run,
			'metric' => $metric,
			'workloads' => count($groups),
			'user_cache_fastest' => $fastest,
			'geomean_speedup' => $speedups,
		];
	}

	private function cliSection(string $id, string $title, ?array $data, string $section, string $secondaryMetric, ?string $lossAnchor): string
	{
		if ($data === null || ($section === 'write' && ($data['write'] ?? []) === [])) {
			return '';
		}

		$options = is_array($data['options'] ?? null) ? $data['options'] : [];
		$operations = $options[$section === 'read' ? 'read_operations' : 'write_operations'] ?? null;
		$intro = $section === 'read'
			? 'A warm CLI process stores each payload once, then times <code>fetch()</code> plus a small access probe on the fetched value.'
			: 'Times <code>store()</code> of each payload' . (isset($options['key_space']) ? ', cycling over ' . self::h($this->number((float) $options['key_space'], 0)) . ' keys' : '') . '. Slower stores are an intentional trade-off for faster reads (<a href="#store-tradeoff-note">note</a>).';
		if ($operations !== null && isset($options['iterations'], $options['warmup'])) {
			$intro .= ' Each run times ' . self::h($this->number((float) $operations, 0)) . ' operations × ' . self::h((string) $options['iterations']) . ' iterations after ' . self::h((string) $options['warmup']) . ' warmup iterations.';
		}

		return '<h2 id="' . self::h($id) . '">' . self::h($title) . '</h2>'
			. '<p>' . $intro . ' Cells show the median µs per operation, with the mean below it.</p>'
			. $this->cacheReadTable($data[$section] ?? [], 'median_us', $secondaryMetric, false, $lossAnchor, 'mean');
	}

	private function fpmSection(string $id, string $title, array $runs, bool $hot): string
	{
		if ($runs === []) {
			return '';
		}

		$options = is_array($runs[0]['data']['options'] ?? null) ? $runs[0]['data']['options'] : [];
		$intro = $hot
			? 'Each HTTP request through nginx and php-fpm fetches the same payload ' . (isset($options['operations']) ? self::h($this->number((float) $options['operations'], 0)) . ' times' : 'repeatedly') . ', so this measures repeated fetches within one request.'
			: 'Each HTTP request through nginx and php-fpm fetches the payload once, so every fetch is the first one in its request.';
		if (isset($options['requests'], $options['warmup'], $options['concurrency'])) {
			$intro .= ' Each backend serves ' . self::h((string) $options['requests']) . ' requests after ' . self::h((string) $options['warmup']) . ' warmup requests, ' . self::h((string) $options['concurrency']) . ' at a time.';
		}
		$html = '<h2 id="' . self::h($id) . '">' . self::h($title) . '</h2>'
			. '<p>' . $intro . ' Time is measured inside PHP per fetch. Cells show the median µs, with the mean and interquartile range below; Workers is the number of php-fpm workers that served the requests.'
			. (count($runs) > 1 ? ' APCu can use one serializer per server, so there is one run per APCu serializer; UserCache and Yac were measured again in each run.' : '')
			. '</p>';
		foreach ($runs as $run) {
			$html .= (count($runs) > 1 ? '<h3>' . self::h($title . ' (' . $run['label'] . ')') . '</h3>' : '')
				. $this->cacheReadTable($run['data']['results'] ?? [], 'median_server_us_per_op', 'mean_server_us_per_op', true, null, 'mean');
		}

		return $html;
	}

	private function environmentSection(?array $cliRead, array $fpmOnceRuns, array $fpmHotRuns): string
	{
		$environment = $cliRead['environment']
			?? $fpmOnceRuns[0]['data']['environment']
			?? $fpmHotRuns[0]['data']['environment']
			?? null;
		if (!is_array($environment)) {
			return '';
		}

		$ini = is_array($environment['ini'] ?? null) ? $environment['ini'] : [];
		$extensions = is_array($environment['loaded_extensions'] ?? null) ? $environment['loaded_extensions'] : [];
		$threadSafety = array_key_exists('php_zts', $environment)
			? (!empty($environment['php_zts']) ? 'ZTS' : 'NTS')
			: (PHP_ZTS ? 'ZTS' : 'NTS');
		$loaded = [];
		foreach ($extensions as $name => $value) {
			if (is_bool($value)) {
				/* Legacy shape: extension name => enabled flag. */
				if ($value) {
					$loaded[] = (string) $name;
				}
			} else {
				/* Current shape: flat list of loaded extension names. */
				$loaded[] = (string) $value;
			}
		}

		$rows = [
			'PHP' => (string) ($environment['php_version'] ?? '') . ' (' . (string) ($environment['php_sapi'] ?? '') . ')',
			'Thread Safety' => $threadSafety,
			'Binary' => (string) ($environment['php_binary'] ?? ''),
			'System' => (string) ($environment['uname'] ?? ''),
			'user_cache.shm_size' => (string) ($ini['user_cache.shm_size'] ?? ''),
			'Loaded extensions' => $loaded !== [] ? implode(', ', $loaded) : 'none',
		];
		$versions = [];
		foreach (is_array($environment['extension_versions'] ?? null) ? $environment['extension_versions'] : [] as $name => $version) {
			if (is_string($version)) {
				$versions[] = $name . ' ' . $version;
			}
		}
		if ($versions !== []) {
			$rows['Extension versions'] = implode(', ', $versions);
		}
		if (isset($cliRead['aggregation'])) {
			$rows['Aggregation'] = (string) $cliRead['aggregation'];
		}
		if ($this->cpus !== null) {
			$rows['CPU affinity'] = $this->cpus;
		}

		foreach (['apc.shm_size', 'yac.serializer', 'yac.compress_threshold', 'yac.keys_memory_size', 'yac.values_memory_size'] as $key) {
			if (isset($ini[$key])) {
				$rows[$key] = (string) $ini[$key];
			}
		}

		$html = '<h2 id="environment">Environment</h2><div class="table-wrap"><table><tbody>';
		foreach ($rows as $key => $value) {
			$html .= '<tr><th>' . self::h($key) . '</th><td><code>' . self::h($value) . '</code></td></tr>';
		}

		return $html . '</tbody></table></div>';
	}

	private function relatedReports(): string
	{
		if ($this->persistencePath === null || !$this->isHtml($this->persistencePath)) {
			return '';
		}

		return '<p class="note">Related report: <a href="' . self::h($this->relativeHref($this->persistencePath)) . '">FrankenPHP persistence comparison</a></p>';
	}

	private function headToHead(string $backend, ?array $cliRead, ?array $cliWrite, array $fpmOnceRuns, array $fpmHotRuns): array
	{
		$sections = [
			'cli_read' => ['CLI repeated read', $this->speedups($cliRead['read'] ?? [], 'median_us', $backend)],
			'fpm_read_once' => ['FPM one fetch/request', $this->fpmSpeedups($fpmOnceRuns, $backend)],
			'fpm_read_hot' => ['FPM hot read', $this->fpmSpeedups($fpmHotRuns, $backend)],
			'cli_store' => ['CLI store', $this->speedups($cliWrite['write'] ?? [], 'median_us', $backend)],
		];

		$summary = [];
		foreach ($sections as $key => [$title, $speedups]) {
			if ($speedups === []) {
				continue;
			}
			$lowest = array_keys($speedups, min($speedups), true)[0];
			$highest = array_keys($speedups, max($speedups), true)[0];
			$summary[$key] = [
				'title' => $title,
				'workloads' => count($speedups),
				'user_cache_faster' => count(array_filter($speedups, static fn (float $speedup): bool => $speedup > 1.0)),
				'geomean_speedup' => $this->geomean(array_values($speedups)),
				'lowest' => ['workload' => (string) $lowest, 'speedup' => $speedups[$lowest]],
				'highest' => ['workload' => (string) $highest, 'speedup' => $speedups[$highest]],
				'speedups' => $speedups,
			];
		}

		return $summary;
	}

	private function headToHeadSection(string $backend, array $summary, array $bulkRuns): string
	{
		$bulk = $this->bulkHeadToHeadRows($bulkRuns, $backend);
		if ($summary === [] && $bulk === '') {
			return '';
		}

		$label = $this->backendLabel($backend);
		$html = '<h2 id="summary-' . self::h(str_replace('_', '-', $backend)) . '">UserCache vs ' . self::h($label) . '</h2>'
			. '<p>Speedup is the ' . self::h($label) . ' median divided by the UserCache median from the same measurement session; above 1.00x UserCache is faster. FPM rows pair UserCache with the run that used the same APCu serializer. The geometric mean weighs every workload equally; Lowest and Highest name the workloads with the smallest and largest speedup.</p>';
		if ($summary !== []) {
			$html .= '<table><thead><tr><th>Section</th><th class="num">Workloads</th><th class="num">UserCache faster</th><th class="num">Geomean speedup</th><th class="num">Lowest</th><th class="num">Highest</th></tr></thead><tbody>';
			foreach ($summary as $key => $section) {
				$note = $key === 'cli_store' ? '<a class="note-link" href="#store-tradeoff-note">store trade-off note</a>' : '';
				$html .= '<tr><td>' . self::h($section['title']) . $note . '</td>'
					. '<td class="num">' . $section['workloads'] . '</td>'
					. '<td class="num">' . $section['user_cache_faster'] . '/' . $section['workloads'] . '</td>'
					. $this->speedupCell($section['geomean_speedup'])
					. '<td class="num">' . self::h($this->speedup($section['lowest']['speedup'])) . '<span class="small">' . $this->ident($section['lowest']['workload']) . '</span></td>'
					. '<td class="num">' . self::h($this->speedup($section['highest']['speedup'])) . '<span class="small">' . $this->ident($section['highest']['workload']) . '</span></td></tr>';
			}
			$html .= '</tbody></table>';

			$cases = [];
			foreach ($summary as $section) {
				$cases += array_fill_keys(array_keys($section['speedups']), true);
			}
			$html .= '<h3>Speedup per workload</h3><div class="table-wrap"><table><thead><tr><th>Workload</th>';
			foreach ($summary as $section) {
				$html .= '<th class="num">' . self::h($section['title']) . '</th>';
			}
			$html .= '</tr></thead><tbody>';
			foreach (array_keys($cases) as $case) {
				$html .= '<tr><td>' . $this->workloadLink((string) $case) . '</td>';
				foreach ($summary as $section) {
					$html .= isset($section['speedups'][$case]) ? $this->speedupCell($section['speedups'][$case]) : '<td class="num"><span class="muted">n/a</span></td>';
				}
				$html .= '</tr>';
			}
			$html .= '</tbody></table></div>';
		}

		return $html . $bulk;
	}

	private function speedups(array $rows, string $metric, string $backend): array
	{
		$speedups = [];
		foreach ($this->groupRows($rows) as $case => $caseRows) {
			$userValue = (float) ($caseRows['user_cache'][$metric] ?? 0.0);
			$backendValue = (float) ($caseRows[$backend][$metric] ?? 0.0);
			if ($userValue > 0.0 && $backendValue > 0.0) {
				$speedups[$case] = $backendValue / $userValue;
			}
		}

		return $speedups;
	}

	private function fpmSpeedups(array $runs, string $backend): array
	{
		$speedups = [];
		foreach ($runs as $run) {
			$speedups += $this->speedups($run['data']['results'] ?? [], 'median_server_us_per_op', $backend);
		}

		return $speedups;
	}

	private function bulkHeadToHeadRows(array $bulkRuns, string $backend): string
	{
		$columns = [
			'user_cache_fetch_multiple',
			'user_cache_fetch_loop',
			$backend . '_fetch_multiple',
			$backend . '_fetch_loop',
		];
		$rows = '';
		foreach ($bulkRuns as $bulkRun) {
			$values = $this->bulkValues($bulkRun);
			if (!isset($values[$columns[0]], $values[$columns[2]])) {
				continue;
			}
			$rows .= '<tr><td>' . self::h((string) ($bulkRun['data']['options']['key_count'] ?? '?')) . '</td>';
			foreach ($columns as $column) {
				$rows .= '<td class="num">' . (isset($values[$column]) ? self::h($this->number($values[$column], 3)) . ' µs' : '<span class="muted">n/a</span>') . '</td>';
			}
			$rows .= $this->speedupCell($values[$columns[2]] / $values[$columns[0]]) . '</tr>';
		}
		if ($rows === '') {
			return '';
		}

		$html = '<h3>Bulk read, median per batch</h3><p>Multi-key reads: UserCache <code>fetchMultiple()</code> against ' . self::h($this->backendLabel($backend)) . ' fetching an array of keys, with per-key loops for reference. Speedup compares the two multi-key calls.</p><div class="table-wrap"><table><thead><tr><th>Keys</th>';
		foreach ($columns as $column) {
			$html .= '<th class="num">' . self::h($this->backendLabel($column)) . '</th>';
		}

		return $html . '<th class="num">Speedup (array vs array)</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
	}

	private function bulkValues(array $bulkRun): array
	{
		$values = [];
		foreach ($bulkRun['data']['rows'] ?? [] as $row) {
			if (isset($row['backend']) && is_numeric($row['median_us_per_batch'] ?? null) && (float) $row['median_us_per_batch'] > 0.0) {
				$values[(string) $row['backend']] = (float) $row['median_us_per_batch'];
			}
		}

		return $values;
	}

	private function bulkSummaries(array $bulkRuns): array
	{
		$summaries = [];
		foreach ($bulkRuns as $bulkRun) {
			$values = $this->bulkValues($bulkRun);
			$userValue = $values['user_cache_fetch_multiple'] ?? null;
			if ($userValue === null) {
				continue;
			}
			$others = array_filter($values, static fn (string $backend): bool => !str_starts_with($backend, 'user_cache'), ARRAY_FILTER_USE_KEY);
			asort($others, SORT_NUMERIC);
			$fastestOther = array_key_first($others);
			$rival = self::PRIMARY_RIVAL . '_fetch_multiple';
			$summaries[] = [
				'keys' => isset($bulkRun['data']['options']['key_count']) ? (int) $bulkRun['data']['options']['key_count'] : null,
				'median_us_per_batch' => $values,
				'user_cache_fastest' => $userValue <= min($values),
				'fastest_other' => $fastestOther,
				'speedup_vs_fastest_other' => $fastestOther !== null ? $others[$fastestOther] / $userValue : null,
				'speedup_vs_' . $rival => isset($values[$rival]) ? $values[$rival] / $userValue : null,
			];
		}

		return $summaries;
	}

	private function persistenceSummary(array $data): array
	{
		$groups = [];
		$micro = [
			'PHP fetch batches' => $data['micro'],
			'Read' => array_values(array_filter($data['micro'], static fn (array $row): bool => !$row['mutate'])),
			'Fetch and mutate' => array_values(array_filter($data['micro'], static fn (array $row): bool => (bool) $row['mutate'])),
		];
		foreach ($micro as $title => $rows) {
			if ($rows !== []) {
				$groups[] = $this->persistenceGroup($title, 'speedup', $rows, 'paired_ratio', true);
			}
		}
		$operations = array_unique(array_map(static fn (array $row): int => (int) $row['operations'], $data['http']));
		rsort($operations);
		foreach ($operations as $ops) {
			$rows = array_values(array_filter($data['http'], static fn (array $row): bool => (int) $row['operations'] === $ops));
			$groups[] = $this->persistenceGroup('HTTP, ' . $ops . ($ops === 1 ? ' op' : ' ops') . '/request', 'throughput_ratio', $rows, 'paired_throughput_ratio', false);
		}
		$aa = array_map(static fn (array $row): float => (float) $row['paired_ratio']['median'], $data['aa']);

		return [
			'source' => $this->persistencePath !== null ? $this->sourcePath($this->persistencePath) : null,
			'embedded_id' => self::EMBEDDED_ID,
			'status' => $data['status'],
			'smoke_only' => $data['smoke_only'],
			'performance_evidence' => $data['smoke_only'] === false && $data['status'] === 'complete',
			'measured_at' => $data['created_at'] ?? null,
			'mode' => $data['configuration']['mode'] ?? 'worker',
			'groups' => $groups,
			'aa_median_range' => $aa !== [] ? [min($aa), max($aa)] : null,
		];
	}

	private function persistenceGroup(string $title, string $metric, array $rows, string $ratioKey, bool $lowerIsBetter): array
	{
		$counts = ['user_cache_faster' => 0, 'within_interval' => 0, 'reference_faster' => 0];
		$values = [];
		foreach ($rows as $row) {
			$counts[match ($this->persistenceWinner($row['median_ratio_ci95'] ?? null, $lowerIsBetter)) {
				'user_cache' => 'user_cache_faster',
				'reference' => 'reference_faster',
				default => 'within_interval',
			}]++;
			$ratio = (float) $row[$ratioKey]['median'];
			$values[] = $lowerIsBetter ? 1.0 / $ratio : $ratio;
		}

		return ['title' => $title, 'metric' => $metric, 'cases' => count($rows)] + $counts + ['geomean' => $this->geomean($values)];
	}

	private function persistenceSection(?array $data, ?array $summary): string
	{
		if ($data === null || $summary === null) {
			return '';
		}

		$config = is_array($data['configuration'] ?? null) ? $data['configuration'] : [];
		$aaRatios = [];
		foreach ($data['aa'] as $row) {
			$aaRatios[$this->persistenceCaseKey($row)] = (float) $row['paired_ratio']['median'];
		}
		$pairs = (string) ($config['pairs'] ?? '?') . ' pairs × ' . (string) ($config['sessions'] ?? '?') . ' sessions';
		$conditions = [
			'Mode ' . (string) ($config['mode'] ?? 'worker'),
			'micro ' . $pairs,
			'A/A ' . (string) ($data['aa'][0]['pairs'] ?? '?') . ' pairs',
			'HTTP ' . (string) ($config['rounds'] ?? '?') . ' rounds × ' . (string) ($config['seconds'] ?? '?') . ' s',
			'CPUs ' . (string) ($config['cpus'] ?? 'all'),
			'FrankenPHP ' . substr((string) ($data['build_manifest']['inputs']['frankenphp_revision'] ?? '?'), 0, 12),
			'measured ' . preg_replace('/\.\d+/', '', (string) ($data['created_at'] ?? '?')),
		];

		$html = '<h2 id="summary-frankenphp">UserCache vs FrankenPHP zval.h reference</h2>';
		if (!$summary['performance_evidence']) {
			$html .= '<p class="note warn">This persistence result is ' . ($data['smoke_only'] !== false ? 'a smoke run' : 'incomplete') . ' and is not performance evidence.</p>';
		}
		$html .= '<p>UserCache compared with a reference cache built on the official FrankenPHP zval.h helpers, running in the same persistent FrankenPHP worker threads. PHP fetch batches show the <strong>speedup</strong>, reference time ÷ UserCache time; HTTP rows show the <strong>throughput ratio</strong>, UserCache ÷ reference. Above 1.00x UserCache is faster in both. Each value comes from randomized matched pairs; a case counts, and its cell is colored, only when the paired bootstrap 95% interval excludes 1.00x.'
			. ($this->persistencePath !== null && $this->isHtml($this->persistencePath) ? ' Per-case timings, memory, A/A noise and provenance are in the <a href="' . self::h($this->relativeHref($this->persistencePath)) . '">FrankenPHP persistence report</a>.' : '')
			. '</p><p class="note"><code>' . self::h(implode(' · ', $conditions)) . '</code></p>';

		$html .= '<table><thead><tr><th>Cases</th><th class="num">Count</th><th class="num">UserCache faster</th><th class="num">Within interval</th><th class="num">Reference faster</th><th class="num">Geomean speedup</th></tr></thead><tbody>';
		foreach ($summary['groups'] as $group) {
			$html .= '<tr><td>' . self::h($group['title'] . ($group['metric'] === 'throughput_ratio' ? ' (throughput)' : '')) . '</td>'
				. '<td class="num">' . $group['cases'] . '</td>'
				. '<td class="num">' . $group['user_cache_faster'] . '</td>'
				. '<td class="num">' . $group['within_interval'] . '</td>'
				. '<td class="num">' . $group['reference_faster'] . '</td>'
				. '<td class="num' . ($group['geomean'] > 1.0 ? ' winner-cell' : '') . '">' . self::h($this->number($group['geomean'], 3)) . 'x</td></tr>';
		}
		$html .= '</tbody></table>';
		if ($aaRatios !== []) {
			$noisy = array_filter($aaRatios, static fn (float $ratio): bool => abs($ratio - 1.0) > self::AA_NOISE_LIMIT);
			$html .= '<p>A/A runs (the reference measured against itself) show the noise floor: their medians range from ' . self::h($this->number(min($aaRatios), 3) . 'x to ' . $this->number(max($aaRatios), 3) . 'x')
				. ($noisy !== [] ? '. Cases marked † have A/A noise above ±2%, so differences of that size are not meaningful there.' : '.') . '</p>';
		}

		return $html . $this->persistenceMicroMatrix($data['micro'], $aaRatios, is_array($config['payloads'] ?? null) ? $config['payloads'] : []) . $this->persistenceHttpMatrix($data['http']);
	}

	private function persistenceWinner(?array $interval, bool $lowerIsBetter): string
	{
		if ($interval === null || count($interval) !== 2) {
			return 'inconclusive';
		}
		if ((float) $interval[1] < 1.0) {
			return $lowerIsBetter ? 'user_cache' : 'reference';
		}
		if ((float) $interval[0] > 1.0) {
			return $lowerIsBetter ? 'reference' : 'user_cache';
		}

		return 'inconclusive';
	}

	private function persistenceMicroMatrix(array $rows, array $aaRatios, array $payloadOrder): string
	{
		if ($rows === []) {
			return '';
		}

		$shapes = [];
		$payloads = array_fill_keys(array_map('strval', $payloadOrder), []);
		foreach ($rows as $row) {
			$shape = [(int) $row['keys'], $row['temperature'] === 'warm' ? 0 : 1, (int) (bool) $row['mutate'], (int) $row['ttl']];
			$shapes[implode('|', $shape)] = $shape;
			$payloads[(string) $row['payload']][implode('|', $shape)] = $row;
		}
		$payloads = array_filter($payloads, static fn (array $cells): bool => $cells !== []);
		uasort($shapes, static fn (array $a, array $b): int => $a <=> $b);

		$html = '<h3>PHP fetch batches, speedup (reference time ÷ UserCache time)</h3><div class="table-wrap"><table><thead><tr><th>Payload</th>';
		foreach ($shapes as $shape) {
			$html .= '<th class="num">' . self::h($this->number($shape[0], 0) . ($shape[0] === 1 ? ' key' : ' keys') . ', ' . ($shape[1] === 0 ? 'warm' : 'cold') . ', ' . ($shape[2] === 1 ? 'mutate' : 'read') . ($shape[3] > 0 ? ', TTL ' . $shape[3] : '')) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ($payloads as $payload => $cells) {
			$html .= '<tr><td><code>' . self::h((string) $payload) . '</code></td>';
			foreach (array_keys($shapes) as $shapeKey) {
				if (!isset($cells[$shapeKey])) {
					$html .= '<td class="num"><span class="muted">-</span></td>';
					continue;
				}
				$row = $cells[$shapeKey];
				$noise = $aaRatios[$this->persistenceCaseKey($row)] ?? null;
				$html .= $this->persistenceRatioCell($row['paired_ratio']['median'], $row['median_ratio_ci95'] ?? null, true, $noise !== null && abs($noise - 1.0) > self::AA_NOISE_LIMIT);
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table></div>';
	}

	private function persistenceHttpMatrix(array $rows): string
	{
		if ($rows === []) {
			return '';
		}

		$shapes = [];
		$kinds = [];
		foreach ($rows as $row) {
			$shape = [(int) $row['workers'], (int) $row['operations']];
			$shapes[implode('|', $shape)] = $shape;
			$kinds[(string) $row['kind'] . ' / ' . ($row['mixed'] ? '99% read + 1% store' : 'read')][implode('|', $shape)] = $row;
		}
		uasort($shapes, static fn (array $a, array $b): int => [-$a[1], $a[0]] <=> [-$b[1], $b[0]]);

		$html = '<h3>HTTP worker scaling, throughput ratio (UserCache ÷ reference)</h3>'
			. '<p>The Go HTTP client and FrankenPHP workers share the pinned CPU set, so intervals widen as workers grow. With one operation per request, the cache call is a small part of each request.</p>'
			. '<div class="table-wrap"><table><thead><tr><th>Fixture / mix</th>';
		foreach ($shapes as $shape) {
			$html .= '<th class="num">' . self::h($shape[0] . ($shape[0] === 1 ? ' worker' : ' workers') . ', ' . $shape[1] . ($shape[1] === 1 ? ' op/request' : ' ops/request')) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ($kinds as $kind => $cells) {
			$html .= '<tr><td>' . self::h($kind) . '</td>';
			foreach (array_keys($shapes) as $shapeKey) {
				$html .= isset($cells[$shapeKey])
					? $this->persistenceRatioCell($cells[$shapeKey]['paired_throughput_ratio']['median'], $cells[$shapeKey]['median_ratio_ci95'] ?? null, false, false)
					: '<td class="num"><span class="muted">-</span></td>';
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table></div>';
	}

	private function persistenceRatioCell(float|int $ratio, ?array $interval, bool $lowerIsBetter, bool $noisy): string
	{
		$class = match ($this->persistenceWinner($interval, $lowerIsBetter)) {
			'user_cache' => ' winner-cell',
			'reference' => ' slower-cell',
			default => '',
		};
		$value = $lowerIsBetter ? 1.0 / (float) $ratio : (float) $ratio;
		$range = '';
		if ($interval !== null && count($interval) === 2) {
			[$low, $high] = $lowerIsBetter ? [1.0 / (float) $interval[1], 1.0 / (float) $interval[0]] : [(float) $interval[0], (float) $interval[1]];
			$range = '<span class="small">' . self::h($this->number($low, 3) . '–' . $this->number($high, 3)) . '</span>';
		}

		return '<td class="num' . $class . '">' . self::h($this->number($value, 3) . 'x' . ($noisy ? ' †' : '')) . $range . '</td>';
	}

	private function persistenceCaseKey(array $row): string
	{
		return implode('|', [(string) $row['payload'], (string) $row['keys'], (string) $row['temperature'], $row['mutate'] ? '1' : '0', (string) $row['ttl']]);
	}

	private function speedupCell(float $speedup): string
	{
		$class = $speedup > 1.0 ? ' winner-cell' : ($speedup < 1.0 ? ' slower-cell' : '');

		return '<td class="num' . $class . '">' . self::h($this->speedup($speedup)) . '</td>';
	}

	private function cacheReadTable(array $rows, string $metric, string $secondaryMetric, bool $showWorkers = false, ?string $apcuLossAnchor = null, string $secondaryLabel = 'median'): string
	{
		$groups = $this->groupRows($rows);
		if ($groups === []) {
			return '<p class="note">No rows measured.</p>';
		}

		$backendNames = $this->backendOrderForRows($rows);
		$html = '<div class="table-wrap"><table><thead><tr><th>Workload</th>';
		foreach ($backendNames as $backendName) {
			$html .= '<th class="num">' . self::h($this->backendLabel($backendName)) . '</th>';
		}
		$html .= '<th class="num">Faster</th>'
			. ($showWorkers ? '<th class="num">Workers</th>' : '')
			. '</tr></thead><tbody>';

		foreach ($groups as $case => $caseRows) {
			$bestBackend = $this->bestBackend($caseRows, $metric);
			$workers = isset($caseRows['user_cache']['worker_count']) ? (string) $caseRows['user_cache']['worker_count'] : '';
			$bestValue = $bestBackend !== null && isset($caseRows[$bestBackend][$metric]) ? (float) $caseRows[$bestBackend][$metric] : null;
			$noteLink = $apcuLossAnchor !== null && $bestBackend !== null && $bestBackend !== 'user_cache'
				? '<a class="note-link" href="#' . self::h($apcuLossAnchor) . '">store trade-off note</a>'
				: '';
			$html .= '<tr><td>' . $this->workloadLink((string) $case) . $noteLink . '</td>';
			foreach ($backendNames as $backendName) {
				$html .= $this->metricCell($caseRows[$backendName] ?? null, $metric, $secondaryMetric, $secondaryLabel, isset($caseRows[$backendName][$metric]) && $bestValue !== null && (float) $caseRows[$backendName][$metric] === $bestValue);
			}
			$html .= '<td class="num">' . UcBenchComparison::fasterCell($caseRows, $metric, $this->backendLabel(...)) . '</td>'
				. ($showWorkers ? '<td class="num">' . self::h($workers) . '</td>' : '')
				. '</tr>';
		}

		return $html . '</tbody></table></div>';
	}

	private function metricCell(?array $row, string $metric, string $secondaryMetric, string $secondaryLabel, bool $winner): string
	{
		if ($row === null || !isset($row[$metric])) {
			return '<td class="num"><span class="muted">n/a</span></td>';
		}

		$class = $winner ? ' class="winner"' : '';
		$secondary = isset($row[$secondaryMetric]) ? (float) $row[$secondaryMetric] : null;
		$interquartile = isset($row['p25_server_us_per_op'], $row['p75_server_us_per_op'])
			? 'p25-p75 ' . $this->number((float) $row['p25_server_us_per_op'], 3) . '-' . $this->number((float) $row['p75_server_us_per_op'], 3)
			: null;

		return '<td class="num' . ($winner ? ' winner-cell' : '') . '"><span' . $class . '>' . self::h($this->number((float) $row[$metric], 3)) . ' µs</span>'
			. ($secondary !== null ? '<span class="small">' . self::h($secondaryLabel . ' ' . $this->number($secondary, 3)) . '</span>' : '')
			. ($interquartile !== null ? '<span class="small">' . self::h($interquartile) . '</span>' : '')
			. '</td>';
	}

	private function residentTable(?array $resident, ?array $cliRead): string
	{
		if ($resident === null) {
			return '';
		}

		$cliRows = $cliRead !== null ? $this->groupRows($cliRead['read'] ?? []) : [];
		$html = '<h2 id="resident">Resident Payload Probe</h2>'
			. '<p>How close a UserCache fetch gets to data that is already in the request. Resident direct access runs only the access probe on a payload that already exists in the request; UserCache fetch + access is the CLI repeated read time. The difference estimates what the fetch itself costs (<a href="#resident-baseline-note">note</a>).</p>'
			. '<div class="table-wrap"><table><thead><tr><th>Workload</th><th class="num">Resident direct access</th><th class="num">UserCache fetch + access</th><th class="num">Estimated fetch overhead</th><th class="num">Resident / UserCache</th></tr></thead><tbody>';
		foreach (($resident['rows'] ?? []) as $row) {
			$case = (string) $row['case'];
			$residentUs = (float) $row['median_us'];
			$userUs = isset($cliRows[$case]['user_cache']) ? (float) $cliRows[$case]['user_cache']['median_us'] : null;
			$ratio = $userUs !== null && $userUs > 0.0 ? $residentUs / $userUs : null;
			$overhead = $userUs !== null ? $userUs - $residentUs : null;
			$noteLink = $ratio !== null && $ratio < 1.0
				? '<a class="note-link" href="#resident-baseline-note">resident baseline note</a>'
				: '';
			$html .= '<tr><td>' . $this->workloadLink($case) . $noteLink . '</td>'
				. '<td class="num">' . self::h($this->number($residentUs, 3)) . ' µs</td>'
				. '<td class="num">' . ($userUs !== null ? self::h($this->number($userUs, 3) . ' µs') : '<span class="muted">n/a</span>') . '</td>'
				. '<td class="num">' . ($overhead !== null ? self::h($this->number($overhead, 3) . ' µs') : '<span class="muted">n/a</span>') . '</td>'
				. '<td class="num">' . ($ratio !== null ? self::h($this->number($ratio, 2) . 'x') : '<span class="muted">n/a</span>') . '</td></tr>';
		}

		return $html . '</tbody></table></div>';
	}

	private function bulkTables(array $bulkRuns): string
	{
		if ($bulkRuns === []) {
			return '';
		}

		$html = '<h2 id="bulk-read">Bulk Read</h2><p>Each run primes the key set, then times fetching all keys as one batch: a multi-key call (UserCache <code>fetchMultiple()</code>, APCu <code>apcu_fetch(array)</code>, Yac <code>get(array)</code>) and a per-key loop. Times are µs per batch; the fastest median is green.</p>';
		foreach ($bulkRuns as $bulkRun) {
			$data = $bulkRun['data'];
			$keyCount = (string) ($data['options']['key_count'] ?? '?');
			$html .= '<h3><a class="workload-link" href="#' . self::h($this->bulkWorkloadId($keyCount)) . '">Bulk Read: ' . self::h($keyCount) . ' Keys</a></h3><div class="table-wrap"><table class="bulk-table"><thead><tr><th>Backend</th><th class="num">Median/batch</th><th class="num">Mean/batch</th><th class="num">Mean/key</th></tr></thead><tbody>';
			$rows = $data['rows'] ?? [];
			$values = UcBenchComparison::metricValues($rows, 'median_us_per_batch');
			foreach ($rows as $row) {
				$winner = $values !== [] && (float) $row['median_us_per_batch'] === reset($values);
				$html .= '<tr><td><code>' . $this->ident((string) $row['backend']) . '</code><span class="small">' . self::h($this->backendLabel((string) $row['backend'])) . '</span></td>'
					. '<td class="num' . ($winner ? ' winner winner-cell' : '') . '">' . self::h($this->number((float) $row['median_us_per_batch'], 3)) . ' µs</td>'
					. '<td class="num">' . self::h($this->number((float) $row['mean_us_per_batch'], 3)) . ' µs</td>'
					. '<td class="num">' . self::h($this->number((float) $row['mean_us_per_key'], 3)) . ' µs</td></tr>';
			}
			$html .= '</tbody></table></div>';
		}

		return $html;
	}

	private function dataSection(?array $cliRead, array $fpmOnceRuns, array $fpmHotRuns, array $bulkRuns): string
	{
		$sources = [
			['results.cli_read', 'CLI repeated read', $this->cliReadPath],
			['results.cli_write', 'CLI store', $this->cliWritePath],
			['results.resident', 'Resident payload probe', $this->residentPath],
		];
		foreach ($fpmOnceRuns as $index => $run) {
			$sources[] = ['results.fpm_read_once[' . $index . ']', 'FPM one fetch/request (' . $run['label'] . ')', $run['path']];
		}
		foreach ($fpmHotRuns as $index => $run) {
			$sources[] = ['results.fpm_read_hot[' . $index . ']', 'FPM hot read (' . $run['label'] . ')', $run['path']];
		}
		foreach ($bulkRuns as $index => $run) {
			$sources[] = ['results.bulk_read[' . $index . ']', 'Bulk read: ' . (string) ($run['data']['options']['key_count'] ?? '?') . ' keys', $run['path']];
		}
		$sources[] = ['summary.frankenphp', 'FrankenPHP persistence summary (the full aggregate is embedded in that report)', $this->persistencePath];

		$html = '<h2 id="data">Data</h2>'
			. '<p>The numbers on this page are embedded in it as JSON, in <code>&lt;script id="' . self::EMBEDDED_ID . '" type="application/json"&gt;</code> (schema <code>' . self::REPORT_SCHEMA . '</code>, version ' . self::REPORT_SCHEMA_VERSION . '). <code>summary</code> holds the values behind the cards and summary tables; <code>results</code> holds each input file below, unchanged. When <code>results.cli_write</code> is null, the store rows are in <code>results.cli_read.data.write</code>. Source paths are relative to the benchmark harness repository.</p>'
			. '<p class="note"><code>JSON.parse(document.getElementById(\'' . self::EMBEDDED_ID . '\').textContent)</code></p>'
			. '<div class="table-wrap"><table><thead><tr><th>JSON key</th><th>Input</th><th>Source file</th></tr></thead><tbody>';
		foreach ($sources as [$key, $label, $path]) {
			if ($path === null) {
				continue;
			}
			$html .= '<tr><td><code>' . self::h($key) . '</code></td><td>' . self::h($label) . '</td><td><code>' . self::h($this->sourcePath($path)) . '</code></td></tr>';
		}

		return $html . '</tbody></table></div>';
	}

	private function embeddedData(string $generatedAt, ?string $aggregation, array $scenarios, array $headToHead, array $bulk, ?array $persistenceSummary, ?array $cliRead, ?array $cliWrite, ?array $resident, array $fpmOnceRuns, array $fpmHotRuns, array $bulkRuns): array
	{
		$backends = [];
		foreach ($scenarios as $scenario) {
			foreach (array_merge(['user_cache'], array_keys($scenario['geomean_speedup'])) as $backend) {
				$backends[$backend] = $this->backendLabel($backend);
			}
		}
		foreach ($bulk as $row) {
			foreach (array_keys($row['median_us_per_batch']) as $backend) {
				$backends[$backend] = $this->backendLabel($backend);
			}
		}
		$source = fn (?string $path, ?array $data): ?array => $path !== null && $data !== null ? ['source' => $this->sourcePath($path), 'data' => $data] : null;
		$runs = fn (array $runs): array => array_map(fn (array $run): array => ['label' => $run['label'] ?? null, 'source' => $this->sourcePath($run['path']), 'data' => $run['data']], $runs);

		return [
			'schema' => self::REPORT_SCHEMA,
			'schema_version' => self::REPORT_SCHEMA_VERSION,
			'generated_at' => $generatedAt,
			'aggregation' => $aggregation,
			'cpu_affinity' => $this->cpus,
			'units' => ['time' => 'microseconds per operation; bulk read per batch', 'memory' => 'bytes'],
			'conventions' => [
				'speedup' => 'other backend median time / UserCache median time; above 1 means UserCache is faster',
				'user_cache_fastest' => 'workloads where UserCache has the lowest median time of all measured backends',
				'geomean_speedup' => 'geometric mean of per-workload speedups, every workload weighted equally',
				'frankenphp_speedup' => 'reference time / UserCache time, the reciprocal of the median paired time ratio in the FrankenPHP report; above 1 means UserCache is faster',
				'frankenphp_throughput_ratio' => 'UserCache throughput / reference throughput, the median paired ratio; above 1 means UserCache is faster',
				'frankenphp_counts' => 'a FrankenPHP case counts as faster only when its paired bootstrap 95% interval excludes 1',
			],
			'backends' => (object) $backends,
			'summary' => [
				'scenarios' => array_map(static fn (array $scenario): array => ['geomean_speedup' => (object) $scenario['geomean_speedup']] + $scenario, $scenarios),
				'vs_' . self::PRIMARY_RIVAL => array_map(static fn (array $section): array => ['speedups' => (object) $section['speedups']] + $section, $headToHead),
				'bulk_read' => array_map(static fn (array $row): array => ['median_us_per_batch' => (object) $row['median_us_per_batch']] + $row, $bulk),
				'frankenphp' => $persistenceSummary,
			],
			'results' => [
				'cli_read' => $source($this->cliReadPath, $cliRead),
				'cli_write' => $source($this->cliWritePath, $cliWrite),
				'resident' => $source($this->residentPath, $resident),
				'fpm_read_once' => $runs($fpmOnceRuns),
				'fpm_read_hot' => $runs($fpmHotRuns),
				'bulk_read' => $runs($bulkRuns),
			],
		];
	}

	private function encodeEmbedded(array $data): string
	{
		/* JSON_HEX_TAG keeps '</script>' inside a label from ending the element; JSON decoding restores it. */
		return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
	}

	private function aggregation(?array ...$inputs): ?string
	{
		foreach ($inputs as $input) {
			if ($input === null) {
				continue;
			}
			foreach (array_is_list($input) ? array_column($input, 'data') : [$input] as $data) {
				if (isset($data['aggregation']) && is_string($data['aggregation'])) {
					return $data['aggregation'];
				}
			}
		}

		return null;
	}

	private function workloadsSection(?array $cliRead, ?array $cliWrite, ?array $resident, array $fpmOnceRuns, array $fpmHotRuns, array $bulkRuns): string
	{
		$workloads = [];

		$this->mergeCaseMetadata($workloads, $cliRead['cases'] ?? []);
		$this->mergeCaseMetadata($workloads, $cliWrite['cases'] ?? []);
		foreach ($fpmOnceRuns as $run) {
			$this->mergeCaseMetadata($workloads, $run['data']['cases'] ?? []);
		}
		foreach ($fpmHotRuns as $run) {
			$this->mergeCaseMetadata($workloads, $run['data']['cases'] ?? []);
		}
		$this->mergeRows($workloads, $cliRead['read'] ?? [], 'CLI repeated read');
		$this->mergeRows($workloads, $cliWrite['write'] ?? [], 'CLI store');
		$this->mergeRows($workloads, $resident['rows'] ?? [], 'Resident direct access');
		foreach ($fpmOnceRuns as $run) {
			$this->mergeRows($workloads, $run['data']['results'] ?? [], 'FPM one fetch/request');
		}
		foreach ($fpmHotRuns as $run) {
			$this->mergeRows($workloads, $run['data']['results'] ?? [], 'FPM hot read');
		}

		if ($workloads === [] && $bulkRuns === []) {
			return '';
		}

		$html = '<h2 id="workloads">Workloads</h2>'
			. '<p>What each workload stores and reads. Workload names in the result tables link here.</p>'
			. '<div class="table-wrap"><table><thead><tr><th>Workload</th><th>What It Measures</th><th>Measured In</th></tr></thead><tbody>';

		foreach ($workloads as $case => $workload) {
			$label = $workload['label'] !== null ? '<span class="small">' . self::h($workload['label']) . '</span>' : '';
			$description = $workload['description'] ?? 'No workload description was recorded in the benchmark JSON.';
			$mutates = $workload['mutates_after_fetch'];
			$mutation = $mutates === null ? '' : '<span class="small">Mutates fetched copy: ' . ($mutates ? 'yes' : 'no') . '</span>';
			$sections = implode(', ', array_keys($workload['sections']));

			$html .= '<tr id="' . self::h($this->workloadId((string) $case)) . '"><td><code>' . $this->ident((string) $case) . '</code>' . $label . '</td>'
				. '<td>' . self::h($description) . $mutation . '</td>'
				. '<td>' . self::h($sections) . '</td></tr>';
		}

		foreach ($bulkRuns as $bulkRun) {
			$data = $bulkRun['data'];
			$keyCount = (string) ($data['options']['key_count'] ?? '?');
			$operations = (string) ($data['options']['operations'] ?? '?');
			$description = 'Uses the multi-key config payload, primes ' . $keyCount . ' keys before timing, then repeatedly fetches all keys as a batch. UserCache is measured with fetchMultiple() and with a per-key fetch() loop; APCu is measured with apcu_fetch(array) and with a per-key loop, once per serializer (php and, when igbinary is available, igbinary); Yac is measured with get(array) and with a per-key loop.';
			$html .= '<tr id="' . self::h($this->bulkWorkloadId($keyCount)) . '"><td><code>bulk_read_' . self::h($keyCount) . '_keys</code><span class="small">Bulk Read: ' . self::h($keyCount) . ' Keys</span></td>'
				. '<td>' . self::h($description) . '<span class="small">Measured batches per iteration: ' . self::h($operations) . '</span></td>'
				. '<td>Bulk read</td></tr>';
		}

		return $html . '</tbody></table></div>';
	}

	private function notesSection(): string
	{
		return '<h2 id="notes">Notes</h2>'
			. '<h3 id="resident-baseline-note">Already-resident data is a baseline</h3>'
			. '<p class="note warn">The resident table does not include UserCache store time. It compares direct access to an already-resident payload with fetching a previously stored UserCache entry and running the same access probe. The difference estimates fetch and materialization overhead after the value has already been stored. The primary comparison for UserCache is against APCu/php and APCu/igbinary when reconstructing object-heavy payloads, not against literals already resident in the request.</p>'
			. '<h3 id="store-tradeoff-note">Slower stores are an expected trade-off for faster reads</h3>'
			. '<p class="note warn">Store workloads are shown to make the write-side cost explicit. APCu-style shared caches are usually used for read-heavy paths, where a stored value is read many times. Store throughput is an intentional trade-off in this design, not the metric it is optimized for.</p>';
	}

	private function groupRows(array $rows): array
	{
		$groups = [];
		foreach ($rows as $row) {
			if (!isset($row['case'], $row['backend'])) {
				continue;
			}
			$groups[(string) $row['case']][(string) $row['backend']] = $row;
		}

		return $groups;
	}

	private function backendOrderForRows(array $rows): array
	{
		$preferred = ['user_cache', 'apcu', 'apcu_igbinary', 'yac'];
		$seen = [];
		foreach ($rows as $row) {
			if (isset($row['backend'])) {
				$seen[(string) $row['backend']] = true;
			}
		}

		$ordered = [];
		foreach ($preferred as $backendName) {
			if (isset($seen[$backendName])) {
				$ordered[] = $backendName;
				unset($seen[$backendName]);
			}
		}
		foreach (array_keys($seen) as $backendName) {
			$ordered[] = $backendName;
		}

		return $ordered;
	}

	private function backendLabel(string $backend): string
	{
		return match ($backend) {
			'user_cache' => 'UserCache',
			'apcu' => 'APCu/php',
			'apcu_igbinary' => 'APCu/igbinary',
			'yac' => $this->yacLabel,
			'yac_fetch_multiple' => 'Yac get array',
			'yac_fetch_loop' => 'Yac get loop',
			'user_cache_fetch_multiple' => 'UserCache fetchMultiple',
			'user_cache_fetch_loop' => 'UserCache fetch loop',
			'apcu_fetch_multiple' => 'APCu/php fetch array',
			'apcu_fetch_loop' => 'APCu/php fetch loop',
			'apcu_igbinary_fetch_multiple' => 'APCu/igbinary fetch array',
			'apcu_igbinary_fetch_loop' => 'APCu/igbinary fetch loop',
			default => $backend,
		};
	}

	private function fpmRunLabel(array $data, int $index): string
	{
		$backends = is_array($data['options']['backends'] ?? null) ? $data['options']['backends'] : [];
		$hasPhpSerializer = in_array('apcu', $backends, true);
		$hasIgbinarySerializer = in_array('apcu_igbinary', $backends, true);

		if ($hasPhpSerializer && $hasIgbinarySerializer) {
			return 'combined APCu serializers';
		}
		if ($hasIgbinarySerializer) {
			return 'APCu serializer=igbinary';
		}
		if ($hasPhpSerializer) {
			return 'APCu serializer=php';
		}

		return 'run ' . (string) ($index + 1);
	}

	private function mergeCaseMetadata(array &$workloads, array $cases): void
	{
		foreach ($cases as $case => $metadata) {
			if (!is_string($case) || !is_array($metadata)) {
				continue;
			}
			$this->ensureWorkload($workloads, $case);
			$workloads[$case]['label'] = isset($metadata['label']) ? (string) $metadata['label'] : $workloads[$case]['label'];
			$workloads[$case]['description'] = isset($metadata['description']) ? (string) $metadata['description'] : $workloads[$case]['description'];
			if (isset($metadata['mutates_after_fetch'])) {
				$workloads[$case]['mutates_after_fetch'] = (bool) $metadata['mutates_after_fetch'];
			}
		}
	}

	private function mergeRows(array &$workloads, array $rows, string $section): void
	{
		foreach ($rows as $row) {
			if (!isset($row['case'])) {
				continue;
			}
			$case = (string) $row['case'];
			$this->ensureWorkload($workloads, $case);
			if (isset($row['case_label']) && $workloads[$case]['label'] === null) {
				$workloads[$case]['label'] = (string) $row['case_label'];
			}
			if (isset($row['mutates_after_fetch'])) {
				$workloads[$case]['mutates_after_fetch'] = (bool) $row['mutates_after_fetch'];
			}
			$workloads[$case]['sections'][$section] = true;
		}
	}

	private function ensureWorkload(array &$workloads, string $case): void
	{
		if (isset($workloads[$case])) {
			return;
		}

		$workloads[$case] = [
			'label' => null,
			'description' => null,
			'mutates_after_fetch' => null,
			'sections' => [],
		];
	}

	private function bestBackend(array $rowsByBackend, string $metric): ?string
	{
		$values = UcBenchComparison::metricValues($rowsByBackend, $metric);
		return array_key_first($values);
	}

	private function readJson(string $path): array
	{
		$json = file_get_contents($path);
		if ($json === false) {
			throw new RuntimeException('Unable to read JSON file: ' . $path);
		}
		$data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($data)) {
			throw new RuntimeException('JSON file did not decode to an object: ' . $path);
		}

		return $data;
	}

	private function readPersistence(string $path): array
	{
		if (!$this->isHtml($path)) {
			$data = $this->readJson($path);
		} else {
			$contents = file_get_contents($path);
			if ($contents === false) {
				throw new RuntimeException('Unable to read persistence report: ' . $path);
			}
			/* The persistence report escapes '<' inside its embedded JSON, so the first closing tag ends it. */
			if (!preg_match('#<script id="' . self::EMBEDDED_ID . '" type="application/json">(.*?)</script>#s', $contents, $match)) {
				throw new RuntimeException('Persistence report has no embedded aggregate JSON: ' . $path);
			}
			$data = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
		}
		if (!is_array($data) || ($data['schema_version'] ?? null) !== 1 || !is_bool($data['smoke_only'] ?? null) || !isset($data['status'])) {
			throw new RuntimeException('Unsupported persistence result schema: ' . $path);
		}
		foreach (['micro', 'aa', 'http'] as $section) {
			if (!is_array($data[$section] ?? null)) {
				throw new RuntimeException('Persistence result is missing section ' . $section . ': ' . $path);
			}
		}

		return $data;
	}

	private function isHtml(string $path): bool
	{
		return preg_match('/\.html?$/i', $path) === 1;
	}

	private function relativeHref(string $target): string
	{
		$split = static fn (string $path): array => array_values(array_filter(explode('/', (realpath($path) ?: $path)), static fn (string $part): bool => $part !== ''));
		$from = $split(dirname($this->output));
		$to = $split($target);
		$common = 0;
		while ($common < count($from) && $common < count($to) - 1 && $from[$common] === $to[$common]) {
			$common++;
		}
		$parts = array_merge(array_fill(0, count($from) - $common, '..'), array_slice($to, $common));

		return implode('/', array_map('rawurlencode', $parts));
	}

	private function sourcePath(string $path): string
	{
		$root = (realpath(dirname(__DIR__)) ?: dirname(__DIR__)) . '/';
		$resolved = realpath($path) ?: $path;

		return str_starts_with($resolved, $root) ? substr($resolved, strlen($root)) : basename($resolved);
	}

	private function value(array $argv, int $offset, string $option): string
	{
		if (!isset($argv[$offset]) || str_starts_with($argv[$offset], '--')) {
			throw new InvalidArgumentException($option . ' requires a value');
		}

		return $argv[$offset];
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

	private function number(float $value, int $decimals): string
	{
		return number_format($value, $decimals, '.', ',');
	}

	private function speedup(float $value): string
	{
		return $this->number($value, $value >= 100.0 ? 0 : ($value >= 10.0 ? 1 : 2)) . 'x';
	}

	private function fasterText(float $speedup): string
	{
		return $speedup >= 1.0 ? $this->speedup($speedup) . ' faster' : $this->speedup(1.0 / $speedup) . ' slower';
	}

	private function keysLabel(?int $keys): string
	{
		return $keys === null ? '? keys' : $this->number((float) $keys, 0) . ($keys === 1 ? ' key' : ' keys');
	}

	private function sentenceList(array $items): string
	{
		if (count($items) < 2) {
			return implode('', $items);
		}

		return implode(', ', array_slice($items, 0, -1)) . ' and ' . end($items);
	}

	private function geomean(array $values): float
	{
		return exp(array_sum(array_map(static fn (float $value): float => log($value), $values)) / count($values));
	}

	private static function h(string $value): string
	{
		return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	private function ident(string $value): string
	{
		return str_replace('_', '_<wbr>', self::h($value));
	}

	private function workloadLink(string $case): string
	{
		return '<a class="workload-link" href="#' . self::h($this->workloadId($case)) . '"><code>' . $this->ident($case) . '</code></a>';
	}

	private function workloadId(string $case): string
	{
		$id = preg_replace('/[^a-z0-9_-]+/', '-', strtolower($case));
		if ($id === null || $id === '') {
			$id = 'unknown';
		}

		return 'workload-' . $id;
	}

	private function bulkWorkloadId(string $keyCount): string
	{
		$id = preg_replace('/[^a-z0-9_-]+/', '-', strtolower($keyCount));
		if ($id === null || $id === '') {
			$id = 'unknown';
		}

		return 'workload-bulk-read-' . $id;
	}
}

try {
	exit((new UcPerformanceReport())->run($argv));
} catch (Throwable $throwable) {
	fwrite(STDERR, 'Report failed: ' . $throwable->getMessage() . "\n");
	exit(1);
}
