#!/usr/bin/env python3
"""Render a validated persistence result.json without rerunning measurements."""
from __future__ import annotations

import argparse
import html
import json
import math
from pathlib import Path
import re
import statistics
import sys

ROOT = Path(__file__).resolve().parent.parent
PUBLISHED_NAME = "BENCH_RESULT_PERSISTENCE.html"
MAIN_REPORT = "BENCH_RESULT.html"
USER_CACHE = "UserCache"
REFERENCE = "zval.h reference"
AA_NOISE_LIMIT = 0.02
NAV_TITLES = {"errors": "Run errors", "summary": "Summary", "micro": "PHP fetch batches", "http": "HTTP scaling", "memory": "Memory",
              "aa": "A/A noise", "raw-helper": "Raw helper", "environment": "Environment", "provenance": "Data and provenance", "notes": "Notes"}
CSS = """:root {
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
.toc {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin: 14px 0;
  font-size: 14px;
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
a {
  color: var(--accent);
}
details {
  margin: 12px 0 20px;
}
summary {
  cursor: pointer;
  font-weight: 650;
}
pre {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  background: var(--panel);
  padding: 12px;
  font-size: 12px;
}
code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 0.94em;
  overflow-wrap: anywhere;
  word-break: break-word;
}
"""


def esc(value):
    return html.escape(str(value), quote=True)


def fmt(value, digits=1):
    if not isinstance(value, (float, int)) or isinstance(value, bool) or not math.isfinite(value):
        raise ValueError("missing or invalid report metric")
    return f"{value:,.{digits}f}"


def size(value):
    fmt(value, 0)
    if abs(value) >= 1048576:
        return fmt(value / 1048576, 2) + " MiB"
    if abs(value) >= 1024:
        return fmt(value / 1024, 1) + " KiB"
    return fmt(value, 0) + " B"


def median(row, backend, field):
    return row["backends"][backend][field]["median"]


def batch_ratio(row):
    return median(row, "user_cache", "batch_ns_per_operation") / median(row, "reference", "batch_ns_per_operation")


def speedup_value(ratio, lower_is_better):
    return 1.0 / ratio if lower_is_better else ratio


def relative_text(value, better, worse):
    return fmt(value, 2) + "x " + better if value >= 1.0 else fmt(1.0 / value, 2) + "x " + worse


def geomean(values):
    return math.exp(sum(math.log(value) for value in values) / len(values))


def verdict(interval, lower_is_better):
    if not interval or len(interval) != 2:
        return "inconclusive"
    if interval[1] < 1.0:
        return "user_cache" if lower_is_better else "reference"
    if interval[0] > 1.0:
        return "reference" if lower_is_better else "user_cache"
    return "inconclusive"


def plural(count, word):
    return f"{count:,} {word}" + ("" if count == 1 else "s")


def mutation_label(row):
    if not row["mutate"]:
        return "read"
    if row["payload"] in ("null", "bool", "int", "double"):
        return "mutate flag (scalar no-op)"
    return "mutate"


def case_shape(row):
    shape = plural(row["keys"], "key") + " · " + row["temperature"] + " · " + mutation_label(row)
    return shape + (f' · TTL {row["ttl"]}' if row["ttl"] else "")


def case_label(row):
    return f'{row["payload"]} / {case_shape(row)}'


def case_key(row):
    return tuple(row[k] for k in ("payload", "keys", "temperature", "mutate", "ttl"))


def shape_key(row):
    return (row["keys"], 0 if row["temperature"] == "warm" else 1, int(bool(row["mutate"])), row["ttl"])


def http_fixture_key(row):
    return (row["kind"], bool(row["mixed"]))


def http_fixture(row):
    return f'{row["kind"]} / {"99% read + 1% store" if row["mixed"] else "read"}'


def http_shape(row):
    return plural(row["workers"], "worker") + " · " + plural(row["operations"], "op") + "/request"


def sorted_micro(rows, payloads):
    order = {payload: index for index, payload in enumerate(payloads)}
    return sorted(rows, key=lambda row: (order.get(row["payload"], len(order)), str(row["payload"]), shape_key(row)))


def sorted_http(rows):
    return sorted(rows, key=lambda row: (-row["operations"], row["kind"], row["mixed"], row["workers"]))


def cell(content, classes=""):
    return '<td' + (f' class="{classes}"' if classes else "") + '>' + content + '</td>'


def muted_cell(text="-"):
    return cell('<span class="muted">' + esc(text) + '</span>', "num")


def table(headers, rows, numeric_from=1):
    if not rows:
        return '<p class="muted">Not measured in this selection.</p>'
    head = "".join('<th' + (' class="num"' if index >= numeric_from else "") + '>' + esc(header) + '</th>' for index, header in enumerate(headers))
    return '<div class="table-wrap"><table><thead><tr>' + head + '</tr></thead><tbody>' + "".join('<tr>' + "".join(row) + '</tr>' for row in rows) + '</tbody></table></div>'


def ratio_cell(ratio, interval, lower_is_better, noisy=False, extra=""):
    classes = {"user_cache": "num winner-cell", "reference": "num slower-cell"}.get(verdict(interval, lower_is_better), "num")
    value = speedup_value(ratio, lower_is_better)
    text = fmt(value, 3) + "x" + (" †" if noisy else "")
    if interval:
        low, high = (1.0 / interval[1], 1.0 / interval[0]) if lower_is_better else (interval[0], interval[1])
        detail = f'<span class="small">{fmt(low, 3)}–{fmt(high, 3)}</span>'
    else:
        detail = '<span class="small">one pair</span>'
    return cell(esc(text) + detail + extra, classes)


def ranking(uc_time_ratio, interval_verdict):
    if uc_time_ratio <= 1.0:
        entries = [(USER_CACHE, 1.0), (REFERENCE, 1.0 / uc_time_ratio)]
    else:
        entries = [(REFERENCE, 1.0), (USER_CACHE, uc_time_ratio)]
    text = "".join('<span class="ranking">' + esc(name) + ' ' + fmt(value, 2) + 'x</span>' for name, value in entries)
    if interval_verdict == "inconclusive":
        text += '<span class="small">interval includes 1.00x</span>'
    return cell(text, "num")


def value_cell(main, smalls, winner):
    content = '<span' + (' class="winner"' if winner else "") + '>' + esc(main) + '</span>'
    content += "".join('<span class="small">' + esc(small) + '</span>' for small in smalls)
    return cell(content, "num winner-cell" if winner else "num")


def card(title, headline, caption, entries):
    return ('<div class="card">' + esc(title) + '<strong>' + esc(headline) + '</strong><span class="small">' + esc(caption) + '</span><dl class="ratio-list">'
            + "".join('<dt>' + esc(term) + '</dt><dd>' + esc(value) + '</dd>' for term, value in entries) + '</dl></div>')


def counts(rows, lower_is_better):
    result = {"user_cache": 0, "inconclusive": 0, "reference": 0}
    for row in rows:
        result[verdict(row.get("median_ratio_ci95"), lower_is_better)] += 1
    return result


def micro_groups(data):
    return [("PHP fetch batches", data["micro"]),
            ("Read fetches", [row for row in data["micro"] if not row["mutate"]]),
            ("Fetch and mutate", [row for row in data["micro"] if row["mutate"]])]


def http_groups(data):
    operations = sorted({row["operations"] for row in data["http"]}, reverse=True)
    return [("HTTP, " + plural(ops, "op") + "/request", [row for row in data["http"] if row["operations"] == ops]) for ops in operations]


def memory_sets(data, payloads):
    sets = {}
    for row in sorted_micro(data["micro"], payloads):
        sets.setdefault((row["payload"], row["keys"]), row)
    result = []
    for (payload, keys), row in sets.items():
        empty = median(row, "reference", "shared_used")
        result.append(dict(payload=payload, keys=keys, row=row, empty_segment=empty,
                           user_cache_data=median(row, "user_cache", "shared_used") - empty,
                           reference_data=median(row, "reference", "reference_persistent_after_seed"),
                           user_cache_heap=median(row, "user_cache", "php_heap_after") - median(row, "user_cache", "php_heap_after_reset"),
                           reference_heap=median(row, "reference", "php_heap_after") - median(row, "reference", "php_heap_after_reset"),
                           user_cache_peak=median(row, "user_cache", "php_peak_heap") - median(row, "user_cache", "php_heap_after_reset"),
                           reference_peak=median(row, "reference", "php_peak_heap") - median(row, "reference", "php_heap_after_reset")))
    return result


def speed_card(title, rows, ratio_key, lower_is_better):
    tally = counts(rows, lower_is_better)
    mean = geomean([speedup_value(row[ratio_key]["median"], lower_is_better) for row in rows])
    better, worse = ("faster", "slower") if lower_is_better else ("higher", "lower")
    entries = [("Geomean" if lower_is_better else "Geomean throughput", relative_text(mean, better, worse)),
               ("Reference faster", f'{tally["reference"]}'), ("Within interval", f'{tally["inconclusive"]}')]
    if not lower_is_better:
        entries.append(("PHP batch time, median", relative_text(statistics.median(1.0 / batch_ratio(row) for row in rows), "faster", "slower")))
    return card(title, f'{USER_CACHE} faster in {tally["user_cache"]}/{len(rows)}', "Counts use paired 95% intervals", entries)


def memory_card(sets):
    smaller = sum(1 for item in sets if item["user_cache_data"] <= item["reference_data"])
    ratios = [item["reference_data"] / item["user_cache_data"] for item in sets if item["user_cache_data"] > 0]
    heap = [item["user_cache_heap"] - item["reference_heap"] for item in sets]
    entries = []
    if ratios:
        entries.append(("Median", fmt(statistics.median(ratios), 2) + "x smaller"))
    entries.append((USER_CACHE + " empty segment", size(statistics.median(item["empty_segment"] for item in sets))))
    entries.append(("Extra PHP heap in " + USER_CACHE, size(min(heap)) + " to " + size(max(heap))))
    return card("Cached data size", f"{USER_CACHE} smaller in {smaller}/{len(sets)}", "Shared memory vs reference persistent bytes", entries)


def header_section(data, mode, output):
    config = data.get("configuration", {})
    if data["smoke_only"]:
        status = "SMOKE ONLY — not performance evidence"
    else:
        status = "Measured run"
    if data["status"] != "complete":
        status = "INCOMPLETE / FAILED — " + status
    else:
        status += " — all selected samples validated"
    conditions = [status, f"mode {mode}", f'micro {config.get("pairs", "?")} pairs × {config.get("sessions", "?")} sessions']
    if data["aa"]:
        conditions.append(f'A/A {data["aa"][0]["pairs"]} pairs')
    if data["http"]:
        conditions.append(f'HTTP {config.get("rounds", "?")} rounds × {config.get("seconds", "?")} s')
    conditions.append(f'CPUs {config.get("cpus", "all")}')
    revision = str(data.get("build_manifest", {}).get("inputs", {}).get("frankenphp_revision", ""))
    if revision:
        conditions.append("FrankenPHP " + revision[:12])
    warn = data["smoke_only"] or data["status"] != "complete"
    parts = ['<h1>UserCache vs FrankenPHP zval.h Reference</h1>',
             '<p>Compares <code>UserCache\\Cache</code> with a benchmark reference cache built on the official FrankenPHP zval.h helpers, both running in the same persistent FrankenPHP worker threads. The reference is not a public native FrankenPHP cache API. Measured at <code>' + esc(data.get("created_at", "unknown")) + '</code>.</p>',
             '<div class="note"><strong>How to read this report</strong><ul>'
             '<li>PHP fetch batch times are nanoseconds (ns) per fetch; lower is faster.</li>'
             '<li><strong>Speedup</strong> is the reference time divided by the UserCache time, and the <strong>throughput ratio</strong> is the UserCache throughput divided by the reference throughput. In both, above 1.00x UserCache is faster.</li>'
             '<li>Every value is the median of randomized matched pairs. A case counts as faster only when its paired bootstrap 95% interval (the small range under each value) excludes 1.00x: then the faster side is green, and amber marks a case the reference wins.</li>'
             '<li>A/A runs measure the reference against itself; they show how much the numbers move by noise alone.</li>'
             '</ul></div>',
             '<p class="note' + (' warn' if warn else '') + '"><code>' + esc(" · ".join(conditions)) + '</code></p>']
    if output.name == PUBLISHED_NAME:
        parts.append('<p class="note">Related report: <a href="' + MAIN_REPORT + '">UserCache\\Cache performance report (APCu and Yac)</a></p>')
    if data["errors"]:
        parts.append('<h2 id="errors">Run errors</h2><ul class="note warn">' + "".join('<li>' + esc(error) + '</li>' for error in data["errors"]) + '</ul>')
    return parts


def cards_section(data, payloads):
    cards = [speed_card(title, rows, "paired_ratio", True) for title, rows in micro_groups(data) if rows]
    cards += [speed_card(title, rows, "paired_throughput_ratio", False) for title, rows in http_groups(data)]
    sets = memory_sets(data, payloads)
    if sets:
        cards.append(memory_card(sets))
    return ['<div class="cards">' + "".join(cards) + '</div>']


def summary_row(title, rows, ratio_key, lower_is_better):
    tally = counts(rows, lower_is_better)
    mean = geomean([speedup_value(row[ratio_key]["median"], lower_is_better) for row in rows])
    return [cell(esc(title)), cell(fmt(len(rows), 0), "num"), cell(fmt(tally["user_cache"], 0), "num"), cell(fmt(tally["inconclusive"], 0), "num"),
            cell(fmt(tally["reference"], 0), "num"), cell(fmt(mean, 3) + "x", "num winner-cell" if mean > 1.0 else "num")]


def micro_matrix(data, payloads, aa_ratios):
    shapes = sorted({shape_key(row) for row in data["micro"]})
    cells = {}
    for row in data["micro"]:
        cells.setdefault(row["payload"], {})[shape_key(row)] = row
    rows = []
    for payload in [p for p in payloads if p in cells] + sorted(p for p in cells if p not in payloads):
        line = [cell('<code>' + esc(payload) + '</code>')]
        for shape in shapes:
            row = cells[payload].get(shape)
            if row is None:
                line.append(muted_cell())
                continue
            noise = aa_ratios.get(case_key(row))
            line.append(ratio_cell(row["paired_ratio"]["median"], row.get("median_ratio_ci95"), True, noise is not None and abs(noise - 1.0) > AA_NOISE_LIMIT))
        rows.append(line)
    headers = ["Payload"] + [plural(keys, "key") + ", " + ("warm" if cold == 0 else "cold") + ", " + ("mutate" if mutate else "read") + (f", TTL {ttl}" if ttl else "") for keys, cold, mutate, ttl in shapes]
    return '<h3>PHP fetch batches, speedup (reference time ÷ UserCache time)</h3>' + table(headers, rows)


def http_matrix(data):
    shapes = sorted({(row["workers"], row["operations"]) for row in data["http"]}, key=lambda shape: (-shape[1], shape[0]))
    cells = {}
    for row in sorted(data["http"], key=http_fixture_key):
        cells.setdefault(http_fixture(row), {})[(row["workers"], row["operations"])] = row
    rows = []
    for fixture in cells:
        line = [cell(esc(fixture))]
        for shape in shapes:
            row = cells[fixture].get(shape)
            line.append(ratio_cell(row["paired_throughput_ratio"]["median"], row.get("median_ratio_ci95"), False) if row else muted_cell())
        rows.append(line)
    headers = ["Fixture / mix"] + [plural(workers, "worker") + ", " + plural(ops, "op") + "/request" for workers, ops in shapes]
    return '<h3>HTTP worker scaling, throughput ratio (UserCache ÷ reference)</h3>' + table(headers, rows)


def summary_section(data, payloads, aa_ratios):
    parts = ['<h2 id="summary">Summary</h2>',
             '<p>PHP fetch batch rows compare time inside one PHP execution as a speedup; HTTP rows compare end-to-end throughput. Above 1.00x UserCache is faster in both. Counts use the paired bootstrap 95% interval of each case; the geometric mean weighs every case equally.<a class="note-link" href="#note-statistics">pairing and statistics note</a></p>']
    rows = [summary_row(title, rows, "paired_ratio", True) for title, rows in micro_groups(data) if rows]
    rows += [summary_row(title + " (throughput)", rows, "paired_throughput_ratio", False) for title, rows in http_groups(data)]
    parts.append(table(["Cases", "Count", "UserCache faster", "Within interval", "Reference faster", "Geomean speedup"], rows))
    if aa_ratios:
        noisy = [ratio for ratio in aa_ratios.values() if abs(ratio - 1.0) > AA_NOISE_LIMIT]
        parts.append('<p>A/A runs (the reference measured against itself) show the noise floor: their medians range from ' + fmt(min(aa_ratios.values()), 3) + 'x to ' + fmt(max(aa_ratios.values()), 3) + 'x'
                     + ('. Cases marked † have A/A noise above ±2%, so differences of that size are not meaningful there.' if noisy else '.') + '</p>')
    if data["micro"]:
        parts.append(micro_matrix(data, payloads, aa_ratios))
    if data["http"]:
        parts.append(http_matrix(data))
    return parts


def micro_section(data, payloads, mode, aa_ratios):
    rows = []
    for row in sorted_micro(data["micro"], payloads):
        ratio = row["paired_ratio"]["median"]
        interval = row.get("median_ratio_ci95")
        winner = verdict(interval, True)
        noise = aa_ratios.get(case_key(row))
        sessions = " · ".join("s" + str(session) + " " + fmt(speedup_value(value["median"], True), 3) + "x" for session, value in row["session_ratios"].items())
        rows.append([cell('<code>' + esc(row["payload"]) + '</code><span class="small">' + esc(case_shape(row)) + '</span>'),
                     value_cell(fmt(median(row, "user_cache", "ns_per_operation")) + " ns", ["CPU " + fmt(median(row, "user_cache", "cpu_ns_per_operation")) + " ns"], winner == "user_cache"),
                     value_cell(fmt(median(row, "reference", "ns_per_operation")) + " ns", ["CPU " + fmt(median(row, "reference", "cpu_ns_per_operation")) + " ns"], winner == "reference"),
                     ratio_cell(ratio, interval, True, noise is not None and abs(noise - 1.0) > AA_NOISE_LIMIT, '<span class="small">' + esc(sessions) + '</span>'),
                     ranking(ratio, winner),
                     cell("±" + fmt(abs(noise - 1.0) * 100) + "%", "num") if noise is not None else muted_cell("not measured"),
                     cell(fmt(row["pairs"], 0), "num")])
    return ['<h2 id="micro">PHP fetch batches — ' + esc(mode) + ' mode</h2>',
            '<p>Median time per fetch in a timed batch, including the common PHP fetch loop and observation or mutation. Seed, setup and warmup stay outside the batch. The speedup cell shows its 95% interval and the speedup of each session; A/A noise is how far the same case measured reference against reference moved from 1.00x.<a class="note-link" href="#note-workloads">workload note</a></p>',
            table(["Case", USER_CACHE, REFERENCE, "Speedup", "Faster", "A/A noise", "Pairs"], rows)]


def http_section(data):
    throughput = []
    batch = []
    for row in sorted_http(data["http"]):
        ratio = row["paired_throughput_ratio"]["median"]
        interval = row.get("median_ratio_ci95")
        winner = verdict(interval, False)
        label = cell(esc(http_fixture(row)) + '<span class="small">' + esc(http_shape(row) + f' · TTL {row["ttl"]}') + '</span>')

        def throughput_cell(backend):
            return value_cell(fmt(median(row, backend, "requests_per_second"), 0) + " req/s",
                              [fmt(median(row, backend, "operations_per_second"), 0) + " ops/s",
                               "p50 " + fmt(median(row, backend, "http_p50_ns") / 1000) + " µs · p99 " + fmt(median(row, backend, "http_p99_ns") / 1000) + " µs"],
                              winner == backend)

        throughput.append([label, throughput_cell("user_cache"), throughput_cell("reference"), ratio_cell(ratio, interval, False), ranking(1.0 / ratio, winner), cell(fmt(row["rounds"], 0), "num")])
        uc_batch = median(row, "user_cache", "batch_ns_per_operation")
        reference_batch = median(row, "reference", "batch_ns_per_operation")

        def batch_cell(backend, value, other):
            content = '<span' + (' class="winner"' if value < other else "") + '>' + esc(fmt(value) + " ns/op") + '</span>'
            return cell(content + '<span class="small">' + esc("PHP thread CPU " + fmt(median(row, backend, "cpu_ns_per_operation")) + " ns/op") + '</span>', "num")

        batch_speedup = 1.0 / batch_ratio(row)
        batch.append([label, batch_cell("user_cache", uc_batch, reference_batch), batch_cell("reference", reference_batch, uc_batch), cell(fmt(batch_speedup, 3) + "x", "num")])
    return ['<h2 id="http">HTTP worker scaling</h2>',
            '<p>Real HTTP requests to FrankenPHP workers. Throughput ratio is the UserCache throughput divided by the reference throughput; above 1.00x UserCache is faster. Closed-loop clients equal twice the worker count, with all workers warmed before timing. The array fixture has TTL 3600; the scalar fixture has TTL 0. Both share 32 keys.<a class="note-link" href="#note-http">HTTP scope note</a></p>',
            '<h3>Throughput</h3>',
            table(["Case", USER_CACHE, REFERENCE, "Throughput ratio", "Faster", "Rounds"], throughput),
            '<h3>Time inside PHP</h3>',
            '<p>Median PHP batch time per cache operation within each request, with the PHP thread CPU per operation for the whole request. Speedup is the reference median divided by the UserCache median. These medians have no paired interval, so they are not colored; the lower median is in green text. With one operation per request, each batch is the first fetch of its request and includes per-request setup, and the cache call is a small part of the request (compare the thread CPU with the HTTP latency above), so throughput mostly reflects HTTP and client overhead.</p>',
            table(["Case", USER_CACHE, REFERENCE, "Speedup of medians"], batch)]


def memory_best(label, value, other):
    return '<span class="small' + (' memory-best' if value <= other else "") + '">' + esc(label + " " + size(value)) + '</span>'


def memory_section(data, payloads):
    sets = memory_sets(data, payloads)
    parts = ['<h2 id="memory">Memory usage</h2>',
             '<p class="note">The supplied micro host configures UserCache SHM capacity at 256 MiB, entries_hint at 65,536 and PHP memory_limit at 768 MiB. The HTTP host configures SHM at 32 MiB and memory_limit at 256 MiB, leaving entries_hint at the extension default. These are configured capacities/limits, separate from the measured used-byte snapshots below; neither is process RSS.</p>',
             '<p class="note"><strong>cached data</strong>: for UserCache, shared memory used above the empty segment (the empty segment already holds the entry tables sized by entries_hint; the reference sample of the same host shows it), including keys and allocator overhead; for the reference, requested persistent helper allocations, excluding allocator rounding and some wrapper metadata. <strong>PHP heap</strong>: sampled worker PHP heap after the reads, above the heap after reset, including warm prototypes and bookkeeping such as UserCache per-key records. <strong>PHP peak</strong>: peak heap above the heap after reset. Fetched values are released each iteration. These categories cannot be added as if they described equal allocations. The smaller value of each category is highlighted, including ties.</p>']
    rows = []
    for item in sets:
        rows.append([cell('<code>' + esc(item["payload"]) + '</code><span class="small">' + esc(plural(item["keys"], "key")) + '</span>'),
                     cell(memory_best("cached data", item["user_cache_data"], item["reference_data"]) + memory_best("PHP heap", item["user_cache_heap"], item["reference_heap"]) + memory_best("PHP peak", item["user_cache_peak"], item["reference_peak"]), "num"),
                     cell(memory_best("cached data", item["reference_data"], item["user_cache_data"]) + memory_best("PHP heap", item["reference_heap"], item["user_cache_heap"]) + memory_best("PHP peak", item["reference_peak"], item["user_cache_peak"]), "num")])
    parts += ['<h3>PHP fetch batch data sets</h3>', table(["Data set", USER_CACHE, REFERENCE], rows)]
    fixtures = {}
    for row in data["http"]:
        fixtures.setdefault(row["kind"], []).append(row)
    rows = []
    for kind in sorted(fixtures):
        group = fixtures[kind]
        uc_data = statistics.median(median(row, "user_cache", "status_shared_used") - median(row, "reference", "status_shared_used") for row in group)
        reference_data = statistics.median(median(row, "reference", "status_reference_persistent_bytes") for row in group)
        uc_heap = statistics.median(median(row, "user_cache", "status_php_heap") for row in group)
        reference_heap = statistics.median(median(row, "reference", "status_php_heap") for row in group)
        rows.append([cell(esc(kind) + '<span class="small">32 keys · median of ' + esc(plural(len(group), "case")) + '</span>'),
                     cell(memory_best("cached data", uc_data, reference_data) + memory_best("worker PHP heap", uc_heap, reference_heap), "num"),
                     cell(memory_best("cached data", reference_data, uc_data) + memory_best("worker PHP heap", reference_heap, uc_heap), "num")])
    if rows:
        parts += ['<h3>HTTP fixtures at the end of each case</h3>',
                  '<p>HTTP end status samples one worker PHP heap; it is not total heap across all workers or process RSS. Shared/persistent stores are process-wide.</p>',
                  table(["Fixture", USER_CACHE, REFERENCE], rows)]
    detail_rows = []
    for row in sorted_micro(data["micro"], payloads):
        for backend, label in (("user_cache", USER_CACHE), ("reference", REFERENCE)):
            detail_rows.append([cell(esc(case_label(row))), cell(esc(label))] + [cell(fmt(median(row, backend, key), 0), "num") for key in ("shared_used", "reference_persistent_after_seed", "php_heap_after_reset", "php_heap_after_seed", "php_heap_after_warm", "php_heap_after", "php_peak_heap")]
                               + [cell(fmt(median(row, backend, "graph_pins"), 0), "num") if "graph_pins" in row["backends"][backend] else muted_cell("raw samples only")])
    http_rows = []
    for row in sorted_http(data["http"]):
        for backend, label in (("user_cache", USER_CACHE), ("reference", REFERENCE)):
            http_rows.append([cell(esc(http_fixture(row) + " · " + http_shape(row))), cell(esc(label))] + [cell(fmt(median(row, backend, field), 0), "num") for field in ("status_shared_used", "status_reference_persistent_bytes", "status_php_heap")])
    parts.append('<details><summary>All memory snapshots (bytes, medians of absolute values)</summary>'
                 + '<p>The inactive backend still exists in the host, so the UserCache shared used bytes of a reference sample show the empty segment. Peak is reset per case. In-request graph pins are recorded for each sample.</p>'
                 + table(["Case", "Backend", "Shared used B", "Reference persistent B", "PHP reset B", "PHP seed B", "PHP warm B", "PHP after B", "PHP peak B", "In-request graph pins"], detail_rows, 2)
                 + (table(["HTTP case", "Backend", "Shared used B", "Reference persistent B", "Sampled worker PHP heap B"], http_rows, 2) if http_rows else "")
                 + '</details>')
    return parts


def aa_section(data, payloads):
    rows = []
    for row in sorted_micro(data["aa"], payloads):
        dist = row["paired_ratio"]
        interval = row.get("median_ratio_ci95")
        noisy = abs(dist["median"] - 1.0) > AA_NOISE_LIMIT
        rows.append([cell('<code>' + esc(row["payload"]) + '</code><span class="small">' + esc(case_shape(row)) + '</span>'),
                     cell(fmt(dist["median"], 3) + "x" + (" †" if noisy else ""), "num slower-cell" if noisy else "num"),
                     cell(fmt(dist["min"], 3) + "–" + fmt(dist["max"], 3), "num"), cell(fmt(dist["p25"], 3) + "–" + fmt(dist["p75"], 3), "num"),
                     cell(f"{fmt(interval[0], 3)}–{fmt(interval[1], 3)}" if interval else "one pair", "num"), cell(fmt(row["pairs"], 0), "num")])
    return ['<h2 id="aa">A/A measurement noise</h2>',
            '<p>The same reference wrapper measured against itself with the same pairing, as second run time ÷ first run time. A UserCache speedup closer to 1.00x than this spread is not a difference; A/A medians beyond ±2% are marked †.</p>',
            table(["Case", "Second / first median", "Observed pair range", "Pair p25–p75", "Median 95% interval", "Pairs"], rows)]


def raw_section(data, payloads):
    rows = [[cell(esc(case_label(row))), cell(fmt(row["ns_per_operation"]["median"]), "num"), cell(fmt(row["cpu_ns_per_operation"]["median"]), "num"), cell(fmt(row["ns_per_operation"]["n"], 0), "num")]
            for row in sorted_micro(data["raw_helper"], payloads)]
    return ['<h2 id="raw-helper">Raw helper diagnostic — no cache speed ratio</h2>',
            '<p>Reads call persistent_zval_to_request from an already persisted value. They do not persist/free per iteration, perform key lookup, implement TTL or share the warm wrapper prototype cache. The 32,768-key label records the surrounding workload shape; the raw helper still has one source value. This is an allocation/copy lower-level diagnostic, not a public FrankenPHP cache comparison, and never enters the rankings above.</p>',
            '<details><summary>Raw helper timings</summary>' + table(["Case shape", "Raw helper ns/op", "Raw helper CPU ns/op", "Samples"], rows) + '</details>']


def environment_section(data, mode):
    config = data.get("configuration", {})
    environment = data.get("environment", {})
    inputs = data.get("build_manifest", {}).get("inputs", {})
    entries = [("Measured", f'{data.get("created_at", "unknown")} to {data.get("finished_at", "unknown")}'),
               ("Micro and A/A mode", mode),
               ("Micro pairs", f'{config.get("pairs", "?")} pairs × {config.get("sessions", "?")} sessions'),
               ("HTTP rounds", f'{config.get("rounds", "?")} rounds × {config.get("seconds", "?")} s'),
               ("CPU affinity", config.get("cpus", "all")),
               ("Platform", environment.get("platform", "unknown")),
               ("CPU count", environment.get("cpu_count", "unknown"))]
    if inputs:
        entries += [("FrankenPHP revision", inputs.get("frankenphp_revision", "unknown")),
                    ("Go", inputs.get("go_environment", {}).get("GOVERSION", "unknown")),
                    ("Compiler", inputs.get("cc", "unknown")),
                    ("PHP configure", " ".join(inputs.get("configure", [])))]
    if data.get("source_archive"):
        archive = data["source_archive"]
        entries.append(("Verified source inputs", fmt(archive["bytes"], 0) + " bytes · SHA-256 " + archive["sha256"]))
    rows = "".join('<tr><th>' + esc(key) + '</th><td><code>' + esc(value) + '</code></td></tr>' for key, value in entries)
    parts = ['<h2 id="environment">Environment</h2>', '<div class="table-wrap"><table><tbody>' + rows + '</tbody></table></div>']
    if data.get("source_archive"):
        parts.append('<p>The source inputs archive includes the exact PHP input tree, harness assets, built source/config files and measurement producer snapshots, and stays in the local measurement workspace. The aggregate result, including provenance and the build manifest, is embedded in this HTML; raw JSONL samples and logs are not published.</p>')
    else:
        parts.append('<p>The aggregate result, including provenance and the build manifest, is embedded in this HTML; raw JSONL samples and logs stay in the local measurement workspace and are not published.</p>')
    return parts


def provenance_section(data):
    rows = [[cell(esc(execution["label"])), cell("validated" if execution.get("validated") else "FAILED / incomplete"), cell(esc(execution.get("returncode", "not completed")), "num")]
            for execution in data["executions"]]
    return ['<h2 id="provenance">Data and provenance</h2>',
            '<p>The aggregate <code>result.json</code> is embedded in this page unchanged, in <code>&lt;script id="embedded-result" type="application/json"&gt;</code> (<code>schema_version</code> 1). Its ratios keep the measured direction: <code>micro[]</code> and <code>aa[]</code> rows hold <code>paired_ratio</code> as UserCache time ÷ reference time (this page shows its reciprocal as the speedup) with <code>median_ratio_ci95</code>, and <code>http[]</code> rows hold <code>paired_throughput_ratio</code> as UserCache ÷ reference. Per-backend medians are under <code>backends.user_cache</code> and <code>backends.reference</code>.</p>',
            '<p class="note"><code>JSON.parse(document.getElementById(\'embedded-result\').textContent)</code></p>',
            '<p>Official helper: <a href="' + esc(data.get("upstream_helper", "")) + '">pinned FrankenPHP zval.h</a>. Build manifest and binary/library/fixture SHA-256 values are stored in the aggregate JSON.</p>',
            '<details><summary>Configuration and environment</summary><pre>' + esc(json.dumps({"created_at": data.get("created_at"), "configuration": data.get("configuration"), "environment": data.get("environment"), "binaries": data.get("binaries"), "php_libraries": data.get("php_libraries")}, indent=2)) + '</pre></details>',
            '<details><summary>' + esc(plural(len(rows), "execution")) + ', ' + esc(f'{sum(1 for execution in data["executions"] if execution.get("validated"))} validated') + '</summary>'
            + table(["Execution", "Sample validation", "Exit"], rows, 2) + '</details>']


def notes_section(mode):
    notes = [("note-contract", "Measurement contract",
              ['Micro/A/A execution mode: <strong>' + esc(mode) + '</strong>. Worker mode retains the PHP execution between HTTP requests; classic mode starts a fresh PHP request for each micro/A/A HTTP sample. Each sample performs its seed and warmup in that same PHP execution. HTTP scaling always uses persistent workers, independently of this option.',
               'Worker-mode samples must have zero outstanding graph pins. Classic samples record a nonnegative pin count during the PHP request, when borrowed shared values may legitimately remain pinned; this observation does not verify their release after request shutdown.']),
             ("note-workloads", "Workloads",
              ['Dynamic payloads are created at runtime, with OPcache and JIT disabled. Seed/persist, setup and warmup are outside the timed fetch batch. Both cache wrappers include lookup, generation/TTL invalidation and warm PHP-heap COW caching; the raw helper reads an already persisted source and excludes cache lookup. Cold means the first fetch after store, including any store-time string COW seeding; there is no cold one-key row. The retained integer mutate-flag case does not mutate integers.',
               'Common cases cover null, boolean, integer, double, strings and nested arrays; object hooks, references, aliases/cycles and UserCache-specific native object support are outside this reference comparison. Mutation checks verify the cached source remains unchanged. Fetched values are released each iteration: these memory figures do not measure retaining an unbounded list of returned values. Stores in the mixed HTTP workload are reported together with reads; this is not an isolated store benchmark.']),
             ("note-statistics", "Pairing and statistics",
              ['Independent hosts run sequentially. Micro samples use randomized paired backend order; HTTP pairs alternate order within each case. A/A runs use the same reference wrapper twice to expose local noise. Every case stays visible, including cases within the interval and cases the reference wins. Raw scalar/immutable-pointer helpers can be lower bounds that a full cache cannot beat. The supplied fixtures are dynamic; OPcache-immutable fixtures are not mixed into these results.',
               'Timing tables use per-backend medians. Ratios are medians of matched pairs, not ratios of pooled means; intervals are a paired bootstrap 95% interval for the median when at least two pairs exist. Intervals from very few pairs are exploratory. Lower latency/CPU is better; higher HTTP throughput is better.']),
             ("note-http", "HTTP scope",
              ['Request and operation rates are separate; all individual response samples and status/pin checks are retained.',
               'The loopback HTTP client and server run in the same Go process and share its CPU affinity. HTTP throughput includes client, server and networking overhead; it is not an isolated remote-client server-capacity result. Thread CPU measurements cover the PHP thread only, not total Go host/client CPU. With more workers, the client and the workers compete for the same CPUs and intervals widen.'])]
    parts = ['<h2 id="notes">Notes</h2>']
    for anchor, title, paragraphs in notes:
        parts.append(f'<h3 id="{anchor}">{esc(title)}</h3>' + "".join('<p class="note">' + paragraph + '</p>' for paragraph in paragraphs))
    return parts


def contents(parts):
    anchors = re.findall(r'<h2 id="([^"]+)"', "".join(parts))
    return ('<nav class="toc" aria-label="Contents"><strong>Contents</strong>'
            + "".join('<a href="#' + esc(anchor) + '">' + esc(NAV_TITLES.get(anchor, anchor)) + '</a>' for anchor in anchors) + '</nav>')


def validate_report(data):
    if data.get("schema_version") != 1 or data.get("status") not in ("complete", "failed", "running"):
        raise ValueError("unsupported or missing result schema/status")
    if not isinstance(data.get("smoke_only"), bool):
        raise ValueError("missing smoke/measurement distinction")
    for key in ("executions", "micro", "aa", "raw_helper", "http", "errors"):
        if not isinstance(data.get(key), list):
            raise ValueError(f"missing report section: {key}")
    if data["status"] == "complete":
        if data["errors"] or not data["executions"]:
            raise ValueError("complete report contains errors or no executions")
        if any(row.get("validated") is not True or row.get("returncode") != 0 for row in data["executions"]):
            raise ValueError("complete report contains an unvalidated/failed execution")
        stage = data.get("configuration", {}).get("stage")
        sections = {"all": ("micro", "aa", "raw_helper", "http"), "micro": ("micro", "raw_helper"), "aa": ("aa",), "http": ("http",)}.get(stage)
        if sections is None or any(not data[key] for key in sections):
            raise ValueError("complete report is missing requested measurements")
    return data


def render(data, source, output):
    validate_report(data)
    mode = data.get("configuration", {}).get("mode", "worker")
    if mode not in ("worker", "classic"):
        raise ValueError("invalid micro execution mode")
    payloads = [str(payload) for payload in data.get("configuration", {}).get("payloads", [])]
    aa_ratios = {case_key(row): row["paired_ratio"]["median"] for row in data["aa"]}
    header = header_section(data, mode, Path(output))
    body = summary_section(data, payloads, aa_ratios)
    body += micro_section(data, payloads, mode, aa_ratios)
    body += http_section(data)
    body += memory_section(data, payloads)
    body += aa_section(data, payloads)
    body += raw_section(data, payloads)
    body += environment_section(data, mode)
    body += provenance_section(data)
    body += notes_section(mode)
    parts = header + [contents(header + body)] + cards_section(data, payloads) + body
    # A JSON script element is raw text in HTML: escape '<' so labels containing
    # '</script>' cannot terminate it. JSON decoding restores the original data.
    embedded = json.dumps(data, ensure_ascii=False, allow_nan=False, separators=(",", ":"))
    embedded = embedded.replace("&", "\\u0026").replace("<", "\\u003c").replace(">", "\\u003e").replace("\u2028", "\\u2028").replace("\u2029", "\\u2029")
    archive = '<script id="embedded-result" type="application/json">' + embedded + '</script>'
    return ('<!doctype html>\n<html lang="en">\n<head>\n<meta charset="utf-8">\n<meta name="viewport" content="width=device-width, initial-scale=1">\n'
            '<title>UserCache vs FrankenPHP zval.h Reference</title>\n<style>\n' + CSS + '</style>\n</head>\n<body>\n<main>\n'
            + '\n'.join(parts) + '\n</main>\n' + archive + '\n</body>\n</html>\n')


def render_file(source, output):
    source, output = Path(source).resolve(), Path(output).resolve()
    data = json.loads(source.read_text(encoding="utf-8"))
    contents = render(data, source, output)
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(contents, encoding="utf-8")


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("result", type=Path)
    parser.add_argument("--output", type=Path, default=ROOT / PUBLISHED_NAME)
    args = parser.parse_args(argv)
    try:
        render_file(args.result, args.output)
    except (ValueError, KeyError, TypeError, OSError) as exc:
        print(f"persistence report: {exc}", file=sys.stderr)
        return 1
    print(f"Wrote HTML report: {args.output}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
