# Chatom bench stand

Disposable performance stand of the repository (D26). It measures **this working tree**, not a release: the app image
builds a Laravel 13 skeleton and installs the `packages/*` through path repositories. Nothing here is a published
package; bench code lives in `bench/src` (`Chatom\Bench\`, root `autoload-dev`) and is checked by Pint, PHPStan and Rector.

## Requirements

Docker Engine with `docker compose` v2 and about 12 CPUs / 20 GiB of free capacity (the limits in `compose.yaml` are part
of the measurement contract; the reference host is recorded in every result). Images are pinned `tag@digest`;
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
make -C bench seed TIER=ci       # migrate:fresh + schema of bench_b + deterministic dataset
make -C bench doctor             # chatom:doctor for both spaces; every report must say "ok": true
make -C bench down               # stop and drop volumes
```

`bench:seed` refuses any database whose name does not end in `_bench` or `_test` or whose host is not local
(`Chatom\Bench\Guard\DisposableDatabase`). It writes `bench/results/seed-<tier>.json` (git-ignored): row counts per
`[space][table]` and a digest of the first 1000 ids of every table. Two runs with the same seed produce the same
`manifest_sha256`; the only non-deterministic column is the encrypted webhook secret (random IV), which the digest ignores.

Targets `run`, `direct`, `baseline` and `explain` call commands that arrive with P11.2.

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
`Results\ResultFile` validates before it writes. Raw samples stay out of git; only summaries are committed under
`bench/baselines/<tier>/`.
