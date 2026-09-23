# P02.2 harness receipt

Environment-bound proof that two PostgreSQL sessions can meet at a named barrier,
timeout, crash and be distinguished from a reused PDO. No product runtime file was
changed to make this pass.

## Environment

| Field | Value |
|:--|:--|
| Profile | disposable `chatom_test` on loopback |
| Engine | PostgreSQL 16.14 |
| Live `current_database()` | `chatom_test` (matches configured name; suffix alone is not the identity) |
| Host allowlist | `127.0.0.1` |
| Opt-in | `CHATOM_TEST_DESTRUCTIVE_OPT_IN=1` in `phpunit.xml` (`force="true"`) plus `APP_ENV=testing` |
| CI job | existing `test-postgres` (not a second Postgres workflow) |
| Repeat command | `vendor/bin/pest tests/Feature/Evidence/ConcurrencyHarnessTest.php` |

Local isolated service used for this receipt: `127.0.0.1:55435`, user `chatom`, database `chatom_test`. CI uses the job-local `postgres:16` service on `5432` with the same database name.

## Guard

`TestDatabaseGuard` refuses destructive work unless all of these agree:

1. `APP_ENV=testing`
2. explicit `CHATOM_TEST_DESTRUCTIVE_OPT_IN=1`
3. driver is `pgsql` (the repository default sqlite profile is rejected by name)
4. configured name is a test identity **and** `select current_database()` returns that same name
5. host is a loopback/compose allowlist member

`tests/TestCase.php` runs this probe before RefreshDatabase when `DB_CONNECTION=pgsql`.

## Harness API

- `ConcurrencyScenario::open()` — unique `run_id`, independent `ProcessWorker` processes, named `ready` barrier via `pg_advisory_lock`
- `PhysicalConnection` — freshly constructed non-persistent PDO
- `ProcessCrash::kill()` — SIGKILL at an observed arrival, not a catchable fake exception
- SQLite skip reason: `TestDatabaseGuard::SQLITE_SKIP_REASON`

Pass/fail is the domain-visible invariant (distinct `pg_backend_pid()`, unique-winner row, lock released after crash). `pg_locks` is diagnostic only.

## Self-test results (2026-09-23)

| Gate | sqlite default | PostgreSQL 16 (twice) |
|:--|:--|:--|
| Guard refusals (sqlite / missing opt-in / non-testing / host / system db) | 6 passed | 6 passed |
| Two process PIDs + named barrier, repeated | skipped | passed ×2 |
| Controlled release unique-winner, no sleeps | skipped | passed (`A` committed, `B` `23505`, count=1) |
| Unreleased barrier timeout + cleanup | skipped | passed (`BarrierTimeoutException`, no leftover harness backends) |
| SIGKILL at barrier; survivor commits; no hanging txn | skipped | passed |
| Negative control: one PDO / Laravel `getPdo()` reuse detected | skipped | passed |

Commands:

```text
vendor/bin/pest tests/Feature/Evidence/ConcurrencyHarnessTest.php
# sqlite: 6 passed, 5 skipped
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55435 DB_DATABASE=chatom_test \
  DB_USERNAME=chatom DB_PASSWORD=secret \
  vendor/bin/pest tests/Feature/Evidence/ConcurrencyHarnessTest.php
# postgres: 10 passed, 1 skipped (sqlite skip-reason assertion), then identical on repeat
```

CI extends `test-postgres` with a second invocation of the same file. CH-303 is not closed by adding another workflow.
