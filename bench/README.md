# Chatom bench stand

Disposable performance stand of the repository (D26). It measures **this working tree**, not a release: the app image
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

P14.6 runs **after freeze and before readiness**, with a stable Docker host and a ready disposable PostgreSQL service.
Stop the stand before paired comparisons. Use `bash bench/ci/qualify-candidate.sh <full-frozen-SHA> <new-evidence-dir>`:
first `be3ca2c3 -> 9278991e` with qualification 5%, then `2fe9b154 -> frozen candidate` with PR 20% +5ms;
both select `D-UNREAD D-REACTION-STORM D-SEND-MANY D-HISTORY`. It retains logs, real exits and comparison receipts;
`check-qualification.php` recomputes verdicts and checks exact profiles/commits/policy/threshold/exit consistency.
A failed series stops qualification; retain it and resolve the finding. Never repeat completed measurements for a green result.
Any source change after freeze invalidates that candidate.
Record host/CPU/image, runtime, resolved dependencies, dataset and raw-pair fingerprints against the frozen
manifest. Use a controlled host without competing load. Seven pairs and MAD are the project's operational
policy; they do not establish the absence of regressions for other workloads.

Before freeze, original Xeon ref files were archived byte-for-byte under ignored
`baselines/local/vostrikov-home/`, with `ref-inventory.json` naming the archive and SHA-256 of every file.
Run `python3 scripts/verify-legacy-ref.py` from the repository root to verify preservation.
P14.6 only verifies this prepared evidence: no moves, manifest regeneration or tracked deletions after freeze.
Its Xeon identity is historical; do not create a profile of another host and assign these results to it.
Committed historical `ci` remains the documentation source; legacy `baselines/ref/` is ignored.

For SeaweedFS cleanup, capture `D-SWEEP` once on the frozen candidate. Before stopping the stand, run
`docker compose -f bench/compose.yaml exec -T app php /repo/bench/bin/check-sweep.php /repo/bench/results/p14-6-sweep/D-SWEEP.json`.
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
