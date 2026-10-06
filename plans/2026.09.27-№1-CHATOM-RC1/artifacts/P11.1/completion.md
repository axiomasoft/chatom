# P11.1 — Completion notes

Окружение, датасеты, формат результатов. Executor: anthropic/claude-sonnet-5-5/high, session `5f886fa1-1bb8-4501-afe6-6561126ec93e`, 2026-10-06.

## Checks (all GREEN)

| Check | Command (as run) | Result |
|:--|:--|:--|
| V1 | `php8.4 composer install && composer dump-autoload && php8.4 vendor/bin/pest tests/Unit/Bench tests/Integration/Bench` | exit 0, 50 passed / 108 assertions (SQLite) |
| V2 | `source scripts/db-test-env.sh … db_use pgsql && PHP84 php vendor/bin/pest tests/Integration/Bench` | exit 0, 9 passed / 39 assertions (PostgreSQL 17, COPY path) |
| V3 | `docker compose -f bench/compose.yaml config -q && make -C bench up && make -C bench seed TIER=ci && … chatom:doctor --format=json && … --space=bench_b … && manifest check` | exit 0; both doctor reports `"ok":true`, no `error` finding |
| V4 | `vendor/bin/pint --test bench tests/Unit/Bench tests/Integration/Bench tests/TestCase.php && php8.4 vendor/bin/phpstan analyse --memory-limit=1G && php8.4 vendor/bin/rector process --dry-run` | exit 0 |

Host note: the default `php` here is 8.3; every PHP tool except Pint needs `php8.4` (Composer platform check). Docker commands ran with `sg docker` (the new group was not active in the session), `DOCKER_CONTEXT=default` and a scratch `DOCKER_CONFIG` (`{}`) because `~/.docker/config.json` names a missing `docker-credential-desktop` helper; `~/.docker` was not touched.

## Seeding

| Tier | Time (stand: PG 17, 4 CPU / 8 GiB) | Rows (space A: messages) | `manifest_sha256` |
|:--|--:|--:|:--|
| `ci` | 8.5 s | 150 000 (50 000 hot + 100 000 others) | `0d8d89b127fb5fc3f5463dd6d516a86a191ca4f5c2c75b9ae2a619336699ce4c` |
| `ref` | 306.5 s (X7: well under 60 min) | 6 000 000 (5 000 000 hot + 1 000 000 others) | `40703e3c0f33e9b5bfdb9d92553ea6052732c6856eed27742639f1291d2edb74` |

`ci` counts: channels 200, members 23 990, reactions 5 000, poll votes 2 000, webhook endpoints 20, staging attachments 1 000; space `bench_b`: channels 50, members 3 200, messages 20 000.
`ref` counts: channels 10 000, members 430 920, reactions 100 000, poll votes 20 000, webhook endpoints 500, staging attachments 10 000; `bench_b`: channels 1 000, members 64 000, messages 500 000.

`chatom:doctor --format=json` after seeding: `ci` and `ref`, space `default` and `bench_b` — `"ok":true`, exit 0, findings only of severity `info`.
Stand smoke: `GET /api/v1/chatom/channels` with `X-Bench-Actor` = user 0 → 200 (0.18 s), without the header → 401; sink `?mode=fast` → 200, `?mode=fail` without a `webhook-id` header → 500.

## Image digests (`bench/versions.lock.json`)

| Image | Digest |
|:--|:--|
| `postgres:17` | `sha256:c6222b54873a2fb19591cb06b93ef2825c03cdb680396e3600f24921f340f630` |
| `valkey/valkey:8.1.10` | `sha256:640c5e62cea04b6d6f2084232651d0cc70362d31f4f805e7be94dbed6855e8f2` |
| `chrislusf/seaweedfs:4.48` (latest release tag on 2026-10-06) | `sha256:4e61d15fd35994cb1e43e1e553dff106794841fd9a99ade2fc8c8bfce4d7872d` |
| `serversideup/php:8.4-fpm-nginx-bookworm` | `sha256:d866bdce5202d11540d6a410e266835d51146e64b6a7a13fa36a63ee47a24705` |
| `grafana/k6:2.3.0` | `sha256:9c2dee7f8ed74d317e4027c06a10f169b625638189de8d4555d0b3486a5aeb34` |

`grafana/k6:2.3.0`, `valkey/valkey:8.1.10`, `postgres:17` and the PHP base image all exist (X2). `tests/Unit/Bench/VersionsLockTest.php` pins compose and Dockerfile to the lock.

## Deviations and decisions

- **D1 (deviation) — `tests/TestCase.php` patched (outside the item scope list).** On PostgreSQL `migrate:fresh` keeps plain functions, so the forum `CycleGuard` step died with `function "chatom_forum_categories_cycle_guard" already exists` on every second Integration/Performance test. At `HEAD` 17 of 19 `tests/Performance` tests were red on PG 17 and V2 could not pass. A `MigrationsStarted` listener now drops orphaned non-extension functions when a wipe left no table behind (PostgreSQL only). After the patch `tests/Performance` on PG: 19 passed. `[POSSIBLE-DEFECT]` the real defect is that the schema writer creates functions with plain `CREATE FUNCTION` while `migrate:fresh` cannot remove them; fixing the writer would be a `packages/core` change, so P11.4/P14 should decide whether it belongs to the product.
- **D2 — second-space journal in the integration test.** `DatasetGeneratorTest` creates `bench_b` with `SchemaFixtures` and inserts the planned step names into `migrations` (batch 1000) so `chatom:doctor` finds the tables owned; the stand reaches the same state through `chatom:schema:sync` + `migrate`. `[POSSIBLE-DEFECT]` the fixture path does not journal steps, which makes `unexpected-table` errors in doctor; kept as a documented test workaround. `chatom:schema:sync` itself must not run inside tests: it writes into the Testbench skeleton under `vendor/` (cleaned by `composer reinstall orchestra/testbench-core`).
- **D3 — webhook sink is plain HTTP.** `WebhookEgress` accepts only `https` on port 443 and needs an egress profile for private addresses, so deliveries to `http://sink:8080/hook/<n>` would be suppressed (`scheme_denied`). P11.1 seeds the URLs as the plan says; P11.2 must provide an HTTPS sink and an egress profile before `D-WEBHOOK-FANOUT` means anything.
- **D4 — dataset assumptions** (see `plan.py log` assumption): storm/poll messages in the hot channel at positions N/10 and N/5; hot channel seats `max(stormUsers, pollVotes)` users; user pool larger than the nominal user count on `mini`; `bench_b` seats 64 users per channel; readers R0…RALL are users 1–5; `mini`/`ci` reader backlogs are scaled to the hot length.
- **D5 — `BenchActor`** is a plain `Actor` value (no Eloquent user) instead of `Illuminate\Foundation\Auth\User`: the bench app has no user table and the resolver only needs `getChatomId()`.
- **D6 — Makefile** also has `ps` and `doctor`; `run`, `direct`, `baseline`, `explain` are present as in the dossier but call commands that arrive with P11.2. `worker`/`relay` have the inherited nginx health check disabled (otherwise `up --wait` fails), `sink` has its own.
- Rector (PHP 8.4 set) rewrites `(new X)->run()` to `new X()->run()`, which the Pint binary on PHP 8.3 cannot parse; `SeedCommand` assigns the generator to a variable instead.

## Input for later items

- No `packages/**` change; no new product defect found by the generator or the stand. The invariants (`max(position) = count = next_message_position`, `member_count`, `reaction_summary`, `last_message_id`) hold on both spaces; negative controls (`next_message_position` +1 → helper violation, `member_count` +1 → `DOC-DRIFT-001`) fire.
- `bench:seed` rebuilds with `migrate:fresh` + `chatom:schema:sync --space=bench_b` + `migrate`; re-seeding a stand takes ~10 s (`ci`) or ~5 min (`ref`).
- The stand's app container runs as `www-data`; `make up` makes `bench/results` and `bench/k6/out` world-writable (git-ignored, disposable).
