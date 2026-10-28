---
title: Measured performance
description: Host-labelled benchmark evidence, regression methodology and local reproduction.
outline: [2, 3]
---

# Measured performance

These observations are **measured, not guaranteed**. Deployment hardware, database settings, package selection and traffic shape determine your capacity. Each machine is its own reference: local configuration and accepted baselines remain outside Git. Failed cleanup rows retain command timing as an observation and have no successful cleanup budget. The historical evidence below describes its named host and revision; it is not a capacity claim for the current release.

## Method

The repository's [benchmark tooling](https://github.com/axiomasoft/chatom/tree/main/bench) uses deterministic, disposable datasets. Direct profiles call package contracts in forked PHP workers; HTTP profiles pass through the Laravel bench application. Latency percentiles use nearest rank over successful raw samples, with the median of repeated percentiles in the published table. Throughput is the median successful operation rate. Warm-up, measurement windows, workers and HTTP rate scaling are recorded per profile below.

PostgreSQL collectors report statement deltas, WAL, buffer hits, deadlocks and waiting locks without resetting statistics. When statement tracking is unavailable in a service-container smoke run, the statement list is empty. Such a run still retains raw latency samples and other database metrics. Timed runs disable profiling. The null broadcast driver includes envelope construction but excludes realtime transport, client delivery and L3 sharding.

## Historical host and capture

<!-- generated:performance-metadata -->
Historical `ci` dataset on **Intel(R) Xeon(R) CPU E5-2683 v4 @ 2.10GHz**, 32 logical CPUs, 31.200 GiB. Manifest commit: `1974767b836fbf1800e651e4faa7fdd0a07938d1`. These measurements precede the current code; dirty rows identify uncommitted changes during capture. Runtime and limits below come from the saved result files.

PHP 8.4.25; Laravel 13.34.0; PostgreSQL 17.11 (Debian 17.11-1.pgdg13+2).

| Service | CPU limit | Memory limit |
| --- | ---: | --- |
| pg | 4 | 8g |
| valkey | 1 | 1g |
| s3 | 1 | 1g |
| app | 4 | 4g |
| worker | 1 | 512m |
| relay | 1 | 512m |
| sink | 1 | 256m |
| k6 | 4 | 2g |

| Profile | Captured at (UTC) | Commit | Dirty | Repetitions | Warm-up s | Window s | Workers | HTTP rate scale |
| --- | --- | --- | --- | ---: | ---: | ---: | ---: | ---: |
| D-SEND-MANY | 2026-10-06T08:49:03Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | no | 3 | 5.000 | 20.000 | 16 | — |
| D-HOT-SEND | 2026-10-06T08:50:24Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | no | 3 | 5.000 | 20.000 | 64 | — |
| D-HISTORY | 2026-10-06T08:54:24Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 16 | — |
| D-UNREAD | 2026-10-06T08:55:45Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 4 | — |
| D-REACTION-STORM | 2026-10-06T09:02:08Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 32 | — |
| D-POLL-VOTE | 2026-10-06T09:03:30Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 32 | — |
| D-JOIN-STORM | 2026-10-06T09:04:53Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 5 | 5.000 | 20.000 | 16 | — |
| D-RELAY | 2026-10-06T09:07:16Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 0.000 | 1.000 | 4 | — |
| D-WEBHOOK-FANOUT | 2026-10-06T09:26:13Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 1 | — |
| D-BOOT | 2026-10-06T09:31:04Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 0.000 | 1.000 | 1 | — |
| D-SWEEP | 2026-10-06T09:31:58Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 0.000 | 1.000 | 1 | — |
| H-SEND-MANY | 2026-10-06T09:33:25Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-HOT-SEND | 2026-10-06T09:37:07Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-HISTORY | 2026-10-06T09:44:28Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-CHANNEL-LIST | 2026-10-06T09:47:05Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-REACTION-STORM | 2026-10-06T09:48:49Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-POLL-VOTE | 2026-10-06T09:50:45Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-PRESENCE-HEARTBEAT | 2026-10-06T09:53:05Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-MIXED | 2026-10-06T09:54:50Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-NOISY-NEIGHBOUR | 2026-10-06T09:56:34Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-LARGE-DOC | 2026-10-06T09:58:26Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
| H-ATTACHMENT-UPLOAD | 2026-10-06T10:00:16Z | `1974767b836fbf1800e651e4faa7fdd0a07938d1` | yes | 3 | 5.000 | 20.000 | 0 | 0.100 |
<!-- /generated:performance-metadata -->

## Observed envelope

The table shows the primary operation of each profile. If any operation remains unstable across its repetitions, the entire profile has no published latency or throughput numbers. Profiles with errors or dropped work are ceiling observations rather than successful-load budgets. Other operations, stage ladders, errors and raw-sample hashes remain in the [source results](https://github.com/axiomasoft/chatom/tree/main/bench/baselines/ci).

<!-- generated:performance -->
| Profile / operation | p50 ms | p95 ms | p99 ms | Operations/s | CV p95 | Observation |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| D-SEND-MANY / send | 125.989 | 183.248 | 193.136 | 114.870 | 0.300% | measured |
| D-HOT-SEND / send:w32 | 1596.942 | 1713.617 | 1766.272 | 19.950 | 8.900% | measured |
| D-HISTORY / history_deep | — | — | — | — | — | unstable |
| D-UNREAD / total_unread:RALL | — | — | — | — | — | unstable |
| D-REACTION-STORM / reaction_remove | 607.694 | 654.232 | 660.976 | 26.290 | 3.950% | measured |
| D-POLL-VOTE / vote | 871.294 | 907.621 | 918.570 | 36.450 | 0.360% | measured |
| D-JOIN-STORM / member_add | — | — | — | — | — | unstable |
| D-RELAY / relay_claim:p2 | 2116.129 | 2206.787 | 2251.465 | 0.950 | 0.700% | measured |
| D-WEBHOOK-FANOUT / send:fast | 111.594 | 130.057 | 135.023 | 8.840 | 2.520% | measured |
| D-BOOT / load:cached | 7.904 | 8.717 | 9.680 | 120.450 | 8.570% | measured |
| D-SWEEP / sweep | 4445.757 | 4445.757 | 4445.757 | 0.220 | 4.180% | failed cleanup / pending 1000 |
| H-SEND-MANY / send | 144.838 | 167.270 | 177.410 | 20.040 | 0.610% | measured |
| H-HOT-SEND / send:v500 | — | — | — | — | — | unstable |
| H-HISTORY / history_deep | 134.410 | 157.688 | 165.008 | 15.030 | 1.010% | measured |
| H-CHANNEL-LIST / channel_list | 74.321 | 88.883 | 95.740 | 20.040 | 0.950% | measured |
| H-REACTION-STORM / reaction_remove | 95.670 | 120.918 | 132.083 | 7.420 | 4.310% | measured |
| H-POLL-VOTE / vote | 4169.426 | 5651.124 | 5788.097 | 23.250 | 1.670% | ceiling / errors or dropped work |
| H-PRESENCE-HEARTBEAT / heartbeat | 32.911 | 40.313 | 48.262 | 100.070 | 0.440% | measured |
| H-MIXED / history | 107.341 | 125.009 | 136.856 | 28.080 | 2.520% | measured |
| H-NOISY-NEIGHBOUR / history_a | 1702.808 | 1765.088 | 1781.625 | 30.080 | 1.610% | measured |
| H-LARGE-DOC / send_large | — | — | — | — | — | unstable |
| H-ATTACHMENT-UPLOAD / upload | 167.043 | 180.492 | 186.764 | 2.050 | 0.530% | measured |
<!-- /generated:performance -->

## Regression budgets

The package footprint gate is separate from the historical load observations below. `tests/Fixtures/Budgets/package-artifacts.json` freezes the measured audit source (`17168c71`), its package source hashes, release archive hashes, tool hashes and dependency lock. The audit archives and accepted implementation (`82af55d5`) were built and loaded on the same PHP/Laravel/dependency lock; this is an artifact-code comparison on that recorded environment, not a historical boot-time claim. The existing five core surface axes remain binding. PHP ZIP and npm tarball compressed bytes, unpacked bytes and file counts are separate axes; routes, graph bytes/contribution counts and actually loaded Chatom classes are measured from the installed archive code. Reflection verifies each counted type's owner path. The core+Forum profile uses the same dependencies, runtime and configuration as core-only, adding only Forum. Reactions, Pins and Mentions remain explicitly included in core's logical tables and footprint.

To reproduce the data, use the existing release builder, then capture a candidate:

```sh
pnpm --dir packages/core build
bash scripts/release/build-archives.sh var/package-budgets/archives
/usr/bin/php8.4 scripts/measure-package-budgets.php --capture=var/package-budgets/archives --output=var/package-budgets/candidate.json
/usr/bin/php8.4 scripts/measure-package-budgets.php --check
```

Capture never updates the committed baseline. Exact semantic surfaces compare as sets/maps; integer bounds start at measured integers without a guessed allowance. A necessary increase requires a named entry in `tests/Fixtures/Budgets/changes.json` binding the immutable base/candidate source fingerprints, profile, axis, before/after values, rationale and review evidence. An entry for Forum cannot authorize core growth. Source/archive hashes and actual archive contents are validated; neither a workspace directory size nor a fabricated receipt is a measurement. The explicit measured deltas from the audit source to the accepted implementation are inputs to the required P5.3 independent review; the executor does not claim that pending review has run. This item adds no shipped PHP surface. Future source pairs cannot reuse those deltas. Decreases do not regenerate or reset the baseline.

The capture interleaves three cold fresh PHP processes for each profile. It records boot milliseconds and peak memory samples separately from deterministic limits. Same-host/runtime/dependency/cache/repeat mismatches or sample dispersion produce `INCONCLUSIVE`; matched samples produce `OBSERVED`. Neither verdict is a performance regression pass. The dispersion check diagnoses noise and is not a latency ceiling. These lightweight bootstrap observations do not claim a Forum latency, backlog, lag or rerank SLA; existing query-count and durability tests continue to bind those runtime paths. Qualification still needs matching owner receipts before the whole T48 obligation can be verified.

`effect-budgets.json` records each delivery family's disabled SQL budget (zero). `RequiredEffectQueryBudgetTest` compares disabled/enabled send at N=1/100/10000, bounds broadcast intents by destination, requires one push parent write, compares roster reads with the disabled path, traps synchronous presence/transport calls and verifies the worker stages at most 100 children. Its send timing/memory pairs are descriptive same-process observations, separately labelled from the fresh-process boot samples. Existing push page/query and hot-path query-count tests remain gates.

Public necessity uses the authoritative per-package `php-api.json` manifests and their frozen accepted `7490e2c2` base. `public-additions.json` covers exact new types, explicit grouped members and new manifest config/route/command/provider identities with caller, owner, alternative, source range and compatibility-test references. API, Call SPI, Implement SPI, Wire and Testing have separate counts. The surface-diff JSON now also exposes `public_additions` and `public_counts`; adding a mandatory method to an existing Implement interface is reported as breaking even if a rationale calls it optional. This tooling change adds no shipped PHP type or member and requires no PHP manifest regeneration.

These derived historical budgets illustrate the nightly rule; they are neither an SLO nor an SLA. Live gates measure an accepted base revision and the candidate on the **same runner, host profile, dataset and runtime configuration**. Cross-host comparisons fail before a verdict. Hosted runners do not regress against the historical table.

<!-- generated:performance-budgets -->
| Profile / operation | Historical p95 × 1.25 (ms) |
| --- | ---: |
| D-SEND-MANY / send | 229.060 |
| D-HOT-SEND / send:w32 | 2142.021 |
| D-HISTORY / history_deep | unstable |
| D-UNREAD / total_unread:RALL | unstable |
| D-REACTION-STORM / reaction_remove | 817.790 |
| D-POLL-VOTE / vote | 1134.526 |
| D-JOIN-STORM / member_add | unstable |
| D-RELAY / relay_claim:p2 | 2758.484 |
| D-WEBHOOK-FANOUT / send:fast | 162.571 |
| D-BOOT / load:cached | 10.896 |
| D-SWEEP / sweep | failed cleanup / pending 1000 |
| H-SEND-MANY / send | 209.088 |
| H-HOT-SEND / send:v500 | unstable |
| H-HISTORY / history_deep | 197.110 |
| H-CHANNEL-LIST / channel_list | 111.104 |
| H-REACTION-STORM / reaction_remove | 151.148 |
| H-POLL-VOTE / vote | ceiling / errors or dropped work |
| H-PRESENCE-HEARTBEAT / heartbeat | 50.391 |
| H-MIXED / history | 156.261 |
| H-NOISY-NEIGHBOUR / history_a | 2206.360 |
| H-LARGE-DOC / send_large | unstable |
| H-ATTACHMENT-UPLOAD / upload | 225.615 |
<!-- /generated:performance-budgets -->

PR smoke compares seven paired runs of the direct send, history and reaction profiles in a fixed balanced order. It fails when the median paired p95 ratio reaches the configured relative threshold **and** the absolute increase reaches the configured floor. Excess ratio dispersion returns INCONCLUSIVE as a warning, without a retry. The dedicated hotspot qualification policy rejects the strict relative limit regardless of the absolute floor; it uses the same paired series and gives FAIL priority over noise. Operators choose the PR relative threshold for their runner with `BENCH_PR_THRESHOLD` or a matching ignored local calibration policy. `bench/ci/calibrate.sh` provides an optional five-experiment A/A procedure; its data and qualification apply only to that host, and completing it is not a release prerequisite. Nightly uses the full catalog, reports unstable series as inconclusive and retains natural-choice owner query plans.

The PR smoke is advisory, not a required check, until five A/A experiments on the target runner class qualify its threshold; the default relative threshold is not calibrated, and an INCONCLUSIVE result is a warning without a retry. `BENCH_SMOKE_PROFILES` selects the direct profiles it compares (unknown or non-direct ids exit with status 2 before any side effect). The job is budgeted at 45 minutes, the measuring step at 32, and the Composer cache is restored before the run. Making the check required is an owner decision taken with the release gate.

The exact gate constants and worked examples are executable in `bench/bin/compare.php` and `tests/Unit/Bench/CompareGateTest.php`. `composer test:perf-envelope` checks these generated tables against their saved evidence; `composer check` includes this gate. Repository owners decide whether the smoke check becomes required.

The ordinary architecture tests read only the committed footprint baseline; fresh artifact enforcement runs through `measure-package-budgets.php --check`. Capture replaces each extraction directory, requires exactly one npm tarball with the current package manifest, complete build files and exports, and compares its bytes with a fresh build of the current source. It cannot reuse a removed PHP file or measure a substituted npm package.

Public-addition references must use the named symbol and member in executable code. A compatibility test using a fixture records an explicit support path; the checker verifies both the symbol reference there and the test's use of that fixture. Disabled-family send measurements cover every registry entry, including the installed Webhooks ledger; runtime SQL injections prove that even constant extra reads are detected.

Actual no-dev, authoritative-classmap consumer observations are recorded in `tests/Consumer/receipts/cell-php84-l13-sqlite-core.json` and `tests/Consumer/receipts/cell-php84-l13-sqlite-forum.json`, under `package_budgets`. These installed Laravel measurements are descriptive receipts, separate from the Testbench capture. They do not qualify unmatched Forum latency, lag, rerank or backlog measurements, which remain `INCONCLUSIVE`.

## Known ceilings

Hot-channel sends serialize to preserve gapless committed positions. Reactions and votes retain channel/message locks and revision ordering; reducing projection work does not remove serialization. Exact unread counts scan eligible positions above a member's watermark, so work grows with unread backlog. Cached definition loading still validates configuration. A retained time-history index has no claimed owner query: available unbalanced write measurements did not justify dropping it. These findings describe measured paths and local limits, with no universal hardware ceiling.

## Reproduce on your host

Run from the repository root with Docker and PHP available. Use the isolated `_bench` stand; the generator refuses ordinary application databases.

```bash
make -C bench host-init HOST_ID=my-machine HOST_LABEL='My machine'
make -C bench up
make -C bench seed TIER=ci
make -C bench baseline-local TIER=ci
make -C bench explain TIER=ci
make -C bench down
```

The ignored `bench/host.local.json` records your machine identity. Accepted results live in `bench/baselines/local/<host-id>/<tier>/`. Explicit local ceiling policies require a reason. Preserve the same profile, runtime and limits when comparing your next run with `bench/bin/compare.php --gate=nightly --host-config=bench/host.local.json --base=<accepted-directory> --head=<candidate-directory>`. Inspect every ceiling, error and unstable result before accepting a baseline.

For Docker-free CI smoke against a disposable PostgreSQL service, provide its `DB_HOST`, `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD`, then run `bash bench/ci/perf-smoke.sh <base-revision> <head-revision> pr`. A/A uses `HEAD HEAD aa` in one working tree and independent databases. Evidence is retained under `var/bench/`; configuration and baselines are local artifacts.

See the [scale contract](/reference/scale-contract) for durable structural guarantees and pagination limits.
