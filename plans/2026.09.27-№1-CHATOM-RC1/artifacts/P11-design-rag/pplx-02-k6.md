# pplx-02 — Grafana k6 2.x

**Tool:** perplexity-web search, 2026-10-06. Two queries:
1. "Grafana k6 latest stable version 2026, official docker image grafana/k6 tag, handleSummary vs --summary-export, k6
   scenarios constant-arrival-rate and per-vu-iterations, exporting raw metrics JSON output"
2. "Grafana k6 2.x release notes 2026: breaking changes from k6 v1 to v2, handleSummary and textSummary from jslib,
   --summary-export, JSON output (--out json) format, scenarios executors constant-arrival-rate ramping-vus, thresholds abortOnFail"

## Answer (condensed)

- Latest stable as of 2026-10-06: **k6 v2.3.0**; image `grafana/k6:2.3.0` (`latest` moving, `master` = dev build).
- v2.0.0 removed: `--summary-mode=legacy`, `--no-summary`, executor `externally-controlled`, old OTel options,
  `K6_BINARY_PROVISIONING`, `K6_ENABLE_COMMUNITY_EXTENSIONS`. Not removed: `handleSummary()`, `--summary-export`,
  `constant-arrival-rate`, `ramping-vus`, `abortOnFail`.
- The machine-readable summary schema introduced opt-in in v1.5.0 was announced to become default in v2; the v2.0.0 release
  notes do not list it as a breaking change → **do not infer the `handleSummary(data)` shape from the major version**;
  first dump `summary-raw.json` from the pinned binary and parse that.
- When `handleSummary()` is exported the built-in summary is not printed; return `stdout` explicitly if needed.
  `handleSummaryTimeout` option exists since v2.2.0.
- `--out json=file` writes line-delimited JSON: records `{"type":"Metric",...}` and `{"type":"Point","metric":...,
  "data":{"time":...,"value":...,"tags":{...}}}`; parse line by line; it is raw samples, not aggregates.
- `constant-arrival-rate` controls iteration starts (rate/timeUnit), needs `preAllocatedVUs`/`maxVUs`; insufficient VUs →
  `dropped_iterations`. Since v2.1.0 a standalone `--vus N` CLI flag replaces script scenarios with shared-iterations —
  never pass `--vus` to scenario scripts.

Sources: github.com/grafana/k6/releases · grafana.com/docs/k6/latest/release-notes/v2.0.0 ·
grafana.com/docs/k6/latest/get-started/migrating-to-v2 · …/results-output/end-of-test/custom-summary ·
…/results-output/real-time/json · …/using-k6/scenarios/executors/constant-arrival-rate

## Impact

D26 §3: k6 image pinned `grafana/k6:2.3.0` (re-verify at execution); the result writer computes p50/p95/p99 itself from
`--out json` Point samples (own parser, stable format), uses `handleSummary` only for a raw dump kept as an artifact;
scripts never rely on `--vus`; open-model profiles use `constant-arrival-rate` and record `dropped_iterations` as an error metric.
