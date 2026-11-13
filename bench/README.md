# Chatom bench stand

Disposable performance stand of the repository. It measures **this working tree**, not a release: the app image
builds a Laravel 13 skeleton and installs the `packages/*` through path repositories. Nothing here is a published
package; bench code lives in `bench/src` (`Chatom\Bench\`, root `autoload-dev`) and is checked by Pint, PHPStan and Rector.

## Requirements

Docker Engine with `docker compose` v2 and about 12 CPUs / 20 GiB of free capacity (the limits in `compose.yaml` are part
of the measurement contract; the host is recorded in every result). Images are pinned `tag@digest`;
`versions.lock.json` is the single list of digests and `tests/Unit/Bench/VersionsLockTest.php` keeps compose, Dockerfile and
lock in step.

## Stand

| Service | Image | Limits | Role |
|:--|:--|:--|:--|
| `pg` | `postgres:17` | 4 CPU / 8 GiB | `pg_stat_statements`, `track_io_timing`, 300 connections |

GitHub Actions bench jobs use PostgreSQL 18, the version in the support matrix. The `postgres:17` row above is the pinned compose image of the published capture and stays until that capture is replaced.
| `valkey` | `valkey/valkey:8.1.10` | 1 CPU / 1 GiB | queue, cache, presence (`noeviction`) |
| `s3` | SeaweedFS | 1 CPU / 1 GiB | S3-compatible attachment storage |
| `app` | `serversideup/php` fpm-nginx (+ the repo) | 4 CPU / 4 GiB | opcache, static fpm 32 children, port `127.0.0.1:8088` |
| `worker` ×4 / `relay` | app image | 1 CPU / 512 MiB each | queue workers, `chatom:relay` loop |
| `sink` | app image | 1 CPU / 256 MiB | webhook sink; `?mode=fast|slow|fail` |
| `k6` | `grafana/k6:2.3.0` | 4 CPU / 2 GiB | tools profile, started by the HTTP profiles |

Broadcasting is `null` (realtime transport is out of scope), the host app is `production`/no-debug, and the bench
service provider (`CHATOM_BENCH=1`) adds the second space `bench_b` and the header actor `X-Bench-Actor`.

## Use

```bash
make -C bench up                 # build and start (waits until healthy)
make -C bench host-init          # create ignored host.local.json once per machine
make -C bench host-check         # exact CPU/count/memory identity must still match
make -C bench seed TIER=ci       # migrate:fresh + schema of bench_b + deterministic dataset
make -C bench doctor             # chatom:doctor for both spaces; every report must say "ok": true
make -C bench down               # stop and drop volumes
```

`bench:seed` refuses any database whose name does not end in `_bench` or `_test` or whose host is not local
(`Chatom\Bench\Guard\DisposableDatabase`). It writes `bench/results/seed-<tier>.json` (git-ignored): row counts per
`[space][table]` and a digest of the first 1000 ids of every table. Two runs with the same seed produce the same
`manifest_sha256`; the only non-deterministic column is the encrypted webhook secret (random IV), which the digest ignores.

## Profiles

`profiles.json` is the single list of profiles and of their order. **Direct** profiles (`D-*`, `src/Direct/Profiles`) fork workers
inside the app container and call the public contracts of the packages; **HTTP** profiles (`H-*`, `k6/profiles`) drive the
php-fpm app with k6 (open model `constant-arrival-rate`, or closed `constant-vus` for the hot-channel ladder).

```bash
make -C bench direct PROFILE=D-HOT-SEND TIER=ref REPS=3     # waits for a quiet stand first; D-RELAY stops the relay service
make -C bench run PROFILE=H-SEND-MANY TIER=ref REPS=3       # RATE_SCALE=0.1 scales the arrival rates, WARMUP=/DURATION= shorten the windows
make -C bench baseline TIER=ci                              # every profile, summaries in bench/results/baseline-ci (rates x BASELINE_RATE_SCALE)
make -C bench explain TIER=ci                               # natural-choice plans of the owner queries
php bench/bin/direct.php seed mini && php bench/bin/direct.php direct D-SEND-MANY --tier=mini   # Docker-free, Testbench, DB_* must be disposable
```

`host.local.json` is the identity and validation policy of one physical or hosted machine. It and
`baselines/local/<host-id>/` are ignored by Git. Copy `host.example.json`, or let `host-init` record the current CPU model,
CPU count and memory. A baseline or repro comparison is meaningful only within this profile:

```bash
make -C bench baseline-local TIER=ref     # run, assemble and verify the local catalog
make -C bench verify-local TIER=ref       # verify it later on the same machine
make -C bench repro-local                 # H-SEND-MANY + D-HOT-SEND, ±15% against this host
```

Profiles use `"mode": "gate"` by default. A host may record an observed saturation case as a ceiling without changing
its load, for example `"H-HOT-SEND": {"mode": "ceiling", "reason": "closed ladder reaches the local queue ceiling"}`.
Only a configured ceiling may exceed the normal 1% error rule; the errors remain in the result as the finding.

A profile runs 3 repetitions (up to 5 while the p95 of its primary operation varies more than 10%; then the result carries
`"stable": false` and is never quoted as a number). Warm-up/measure windows: `ref` 30 s + 120 s, `ci` 5 s + 20 s.
Per repetition the collector stores the PostgreSQL deltas (`pg_stat_statements` top 20, WAL, buffer hit ratio, deadlocks,
rollbacks), a 250 ms `pg_locks` waiting sample and, for D-RELAY and D-WEBHOOK-FANOUT, the queue lag. The HTTP database deltas
bracket the whole k6 run (warm-up included). Percentiles come from raw samples only (`Results\Percentiles`; k6's summary is
never parsed). `bin/verify-results.php <dir>` checks a baseline directory, `bin/compare.php --gate=repro` the reproducibility.

Why the HTTP rates are scaled in baselines: the app container (4 CPUs, 32 fpm children) saturates far below the design rates
(about 50 sends per second), so a run at the design rate measures a queue, not the service. The scale is recorded in
`profile.params.rate_scale`.

## Single-operation probe

`bench:probe` times one hot-path operation through the public contracts on a seeded dataset: one warm-up call, then N
timed calls in one process (`--iterations`, default 60, `create` 10). It prints p50/p95 latency, statements and database
time per call. Use it for a before/after of a code change on one machine; it is not a load profile and its numbers are
never compared across hosts.

```bash
php bench/bin/direct.php seed ci                                  # DB_* must be disposable; ends with ANALYZE
php bench/bin/direct.php probe history_deep --tier=ci             # send|history|history_deep|channels|total_unread|read|join|create
```

`history_deep` opens the hot channel from a cursor at half its length; `create` seats 50 members.

### Hot-path results of review/v1-perf

Tier `ci`, 8-CPU shared host (other workloads running, so p95 is noisy; statements are exact). Before is `f6c914c1`
(schema freeze), after is the `review/v1-perf` head. PostgreSQL 17, MySQL 8.4, SQLite file database, all `ANALYZE`d after
the seed. Cells are `p50 ms / statements per call`.

| Operation | PostgreSQL before → after | MySQL before → after | SQLite before → after |
|:--|:--|:--|:--|
| send | 30.5 / 27 → 17.1 / 17 | 37.3 / 27 → 17.9 / 17 | 23.5 / 27 → 11.3 / 17 |
| history (first page) | 16.3 / 4 → 13.0 / 3 | 19.1 / 4 → 11.8 / 3 | 20.5 / 4 → 9.2 / 3 |
| history_deep (cursor at 50%) | 32.6 / 4 → 10.9 / 3 | 103.4 / 4 → 94.2 / 3 | 26.8 / 4 → 9.7 / 3 |
| join (roster channel) | 28.9 / 15 → 26.4 / 13 | 21.8 / 15 → 18.7 / 13 | 18.4 / 15 → 12.5 / 13 |
| create (50 members) | 542 / 464 → 136 / 209 | 322 / 464 → 156 / 209 | 212 / 464 → 76 / 209 |
| channels, total_unread, read | unchanged (1 / 1 / 3) | unchanged | unchanged |

Database time per `history_deep` call fell from 11.7 to 1.6 ms on PostgreSQL and from 14.1 to 0.5 ms on SQLite. MySQL kept
about 90 ms: with native prepared statements (Laravel's default) it picks a reverse `ref` scan of
`channel_position_unique` from the newest message even with a one-sided position bound.

### History position window (review/v1-hardening)

A cursor page now reads positions within `(limit + 1) * 4` of the cursor first and falls back to the unbounded query only
when pending or hidden messages thin that window out. Same host and datasets, `bench:probe --iterations=40..60`, cells are
`p50 ms / database ms per call`:

| Operation | PostgreSQL before → after | MySQL before → after | SQLite before → after |
|:--|:--|:--|:--|
| history_deep (cursor at 50%) | 11.4 / 2.2 → 11.5 / 2.2 | 108.7 / 103.3 → 12.8 / 2.5 | 9.9 / 0.5 → 10.2 / 0.8 |
| history (first page) | 11.5 / 2.6 → 10.8 / 1.9 | 10.9 / 2.3 → 14.2 / 2.4 | 9.5 / 0.5 → 12.2 / 0.7 |

The first page has no cursor and runs the same SQL before and after; its differences are host noise. Statements stay at 3
per call. `bench:seed` now runs `ANALYZE` itself, so these numbers need no manual step after a seed.

## Datasets

`mini` (tests, SQLite or PostgreSQL), `ci` (150 000 messages in the first space) and `ref` (5 M messages in the hot
channel). Everything is a function of the tier and the seed (`Dataset\Layout`): ids are UUIDv7-shaped
(`DeterministicId`), positions run 1..N without gaps, `next_message_position`, `last_message_*`, `member_count` and
`reaction_summary` are written final, and `chatom:doctor` must report no error and no drift.

Named entities (`Dataset\Names`): the acting user is user 0; the hot channel is channel 0, the roster channel is channel 1;
the reaction-storm message and the poll message sit in the hot channel at one tenth and one fifth of its length; the
readers `R0…RALL` are users 1–5 with the backlogs of the tier. The second space `bench_b` (prefix `chatom_benchb`) lives in
the same database and seats 64 users in every channel.

## Result format v1

`schema/result.v1.json` (JSON Schema 2020-12, `urn:chatom:bench:result:1`) describes one run: profile, dataset manifest
digest, environment (versions, host, service limits), timing, per-repetition latencies (nearest-rank percentiles,
`Results\Percentiles`), summary with the p95 coefficient of variation, PostgreSQL deltas and optional queue lag.
`Results\ResultFile` validates before it writes. Raw samples and machine-local baselines stay out of Git. The committed
`bench/baselines/ci/` tree is historical/CI-owned evidence and is never treated as a universal hardware baseline.


## Paired policies and deferred qualification

`perf-smoke.sh base head pr` uses `BENCH_POLICY=pr` by default: exactly seven pairs of each of
`D-SEND-MANY D-HISTORY D-REACTION-STORM`, median ratio >=1.20 **and** delta >=5 ms.
A runner calibration may raise the relative threshold. MAD >0.10 gives INCONCLUSIVE; FAIL takes precedence.
`BENCH_SMOKE_PROFILES` supplies a distinct explicit list of direct profiles, forwarded to compare as `--profiles`.
Policy, threshold, profiles, duplicate ids, revisions and harness compatibility are validated before setup.
`BENCH_PREFLIGHT_ONLY=1` runs these read-only checks without measuring.
Preflight needs PHP and Git only, and works before Composer installation on a fresh checkout.

`BENCH_POLICY=qualification BENCH_PR_THRESHOLD=0.05` requires the same seven pairs per selected profile,
but ratio >=1.05 fails regardless of absolute delta. Noise can give INCONCLUSIVE only below this threshold.
This policy does not change the default PR gate. `compare.php --gate=pr --policy=qualification` exposes it directly.
The launcher saves the comparator's actual exit in `comparison-exit.txt`; PR warnings may exit 0 at the launcher.

Release qualification runs after freeze, with a stable Docker host and a ready disposable PostgreSQL service.
Stop the stand before paired comparisons. Use `bash bench/ci/qualify-candidate.sh <full-frozen-SHA> <new-evidence-dir> <base-ref>`
(`BENCH_POLICY=qualification` 5% by default, `BENCH_POLICY=pr` 20% +5 ms); it selects
`D-UNREAD D-REACTION-STORM D-SEND-MANY D-HISTORY`, retains logs, real exits and comparison receipts, and
`check-qualification.php` recomputes verdicts and checks exact profiles/commits/policy/threshold/exit consistency.
A failed series stops qualification; retain it and resolve the finding. Never repeat completed measurements for a green result.
Any source change after freeze invalidates that candidate. Use a controlled host without competing load. Seven pairs and
MAD are the project's operational policy; they do not establish the absence of regressions for other workloads.
Committed historical `ci` remains the documentation source; machine-local `ref` results stay under ignored `baselines/local/`.

For the bounded local Forum fixture, the owner-approved 2026-10-29 contract binds the same fixed 5% policy
to feed latency, creation-to-drain elapsed time, rerank time and durable backlog drain time. First run
`/usr/bin/php8.4 bench/bin/forum-paired.php <base> <base> var/forum-aa calibration`.
Only a passing A/A series permits
`/usr/bin/php8.4 bench/bin/forum-paired.php <base> <frozen-candidate> var/forum-ab qualification var/forum-aa/bundle.json`.
Each series uses seven predeclared AB/BA pairs in fresh SQLite `:memory:` processes, four topics, three warmed
reads at page sizes 1 and 4, rerank chunk 2 and twelve deliveries with both wakeups lost. Latency is the median
of each process's three page-size-4 reads; the other axes are single bounded phase durations per process.
The shared comparator checks the seven process pairs, including both directions for A/A. A/A must pass all
four axes without changing the 5% threshold. Raw outputs, actual exits, hashes, source archives, framework lock,
host and probe identity are retained; qualification requires identical calibration environment and harness.
`timing-result.json` records the recomputed result; FAIL and INCONCLUSIVE exit nonzero. Preserve unsuccessful
series and diagnose them; never retry completed measurements to obtain green. These local fixture timings do
not assert production worker scheduling latency or replace packed-consumer/server qualification. The original
three-pair observation mode and all historical receipts remain valid as observations.

For SeaweedFS cleanup, capture `D-SWEEP` once on the frozen candidate. Before stopping the stand, run
`docker compose -f bench/compose.yaml exec -T app php /repo/bench/bin/check-sweep.php /repo/bench/results/sweep/D-SWEEP.json`.
The checker requires command exit 0, pending 0, healthy cleanup and absence of **every original staging key** in the saved inventory.
Save the actual direct-command and checker exits; a nonzero setup/command/checker/cleanup exit cannot qualify.
Verify that the test bucket is not versioned. Permission, service and timeout errors fail the absence proof.
For a versioned bucket, current-object absence alone cannot prove deletion of prior versions.

Perf-smoke remains advisory. Future required-check promotion needs separate owner authorization and five
distinct A/A jobs on the target runner class, with seven pairs each and actual image/CPU/runtime metadata.
The local `bench/ci/calibrate.sh` loop does not substitute for those target-runner jobs. A future required
aggregate must report non-success for FAIL, INCONCLUSIVE and missing/skipped/cancelled/invalid producer evidence;
the current warning job must not be designated required. Publication requires its own owner gate and verifies
the exact qualified artifact digests without rebuilding.

## Additive cleanup outcome metadata

Result v1 now allows `outcome` at the run level (legacy normalization) and per repetition.
D-SWEEP inputs remain in `profile.params`; outcomes contain `command_exit`, `pending`, `cleanup_status`,
`staging_keys` and `remaining_keys`. The forked command exit is transferred to the parent through a unique local receipt.
The command duration is an observation even if cleanup fails. The direct CLI and comparison report failure separately.
The old D-SWEEP `profile.params.pending_after_last_rep` is normalized **only on read**, never rewritten;
its command exit is unknown and pending rows mean failed cleanup. An unknown exit cannot prove healthy cleanup.
Valid historical evidence is distinct from a successful operation; failed cleanup never yields a successful budget or healthy PASS.
