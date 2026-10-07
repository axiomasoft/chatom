---
title: Measured performance
description: Host-labelled benchmark evidence, regression methodology and local reproduction.
outline: [2, 3]
---

# Measured performance

These observations are **measured, not guaranteed**. Deployment hardware, database settings, package selection and traffic shape determine your capacity. Each machine is its own reference: local configuration and accepted baselines remain outside Git. Failed cleanup rows retain command timing as an observation and have no successful cleanup budget. The historical evidence below describes its named host and revision; it is not a capacity claim for the current release.

## Method

The repository's [benchmark tooling](https://github.com/axioma-studio/chatom/tree/main/bench) uses deterministic, disposable datasets. Direct profiles call package contracts in forked PHP workers; HTTP profiles pass through the Laravel bench application. Latency percentiles use nearest rank over successful raw samples, with the median of repeated percentiles in the published table. Throughput is the median successful operation rate. Warm-up, measurement windows, workers and HTTP rate scaling are recorded per profile below.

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

The table shows the primary operation of each profile. If any operation remains unstable across its repetitions, the entire profile has no published latency or throughput numbers. Profiles with errors or dropped work are ceiling observations rather than successful-load budgets. Other operations, stage ladders, errors and raw-sample hashes remain in the [source results](https://github.com/axioma-studio/chatom/tree/main/bench/baselines/ci).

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

The PR smoke is advisory, not a required check, until five A/A experiments on the target runner class qualify its threshold (D26 §6); the default relative threshold is not calibrated, and an INCONCLUSIVE result is a warning without a retry. `BENCH_SMOKE_PROFILES` selects the direct profiles it compares (unknown or non-direct ids exit with status 2 before any side effect). The job is budgeted at 45 minutes, the measuring step at 32, and the Composer cache is restored before the run. Making the check required is an owner decision taken with the release gate.

The exact gate constants and worked examples are executable in `bench/bin/compare.php` and `tests/Unit/Bench/CompareGateTest.php`. `composer test:perf-envelope` checks these generated tables against their saved evidence; `composer check` includes this gate. Repository owners decide whether the smoke check becomes required.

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
