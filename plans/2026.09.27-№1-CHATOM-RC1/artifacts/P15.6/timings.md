# P15.6 — timings before/after

Host: 32 CPU, PHP 8.4.26 (`chatom-test-php84`), PostgreSQL 17, MySQL 8.4, `DB_FAST=1`. Logs: `var/quality/P15.6/` (not committed).

| Run | Before | After |
|---|---|---|
| Subset `tests/Feature tests/Integration/Schema`, PG, serial | 430 s (299 passed) | 363 s |
| `tests/Feature`, PG | 216 s (sum of test times, serial) | 154 s serial, 36 s with 8 workers (185 passed) |
| `AuthorizationMatrixTest` + Sensitivity + Snapshot, PG | >30 min (one ParaTest worker, `DatabaseMigrations`, 576 datasets) | 173 s (`RefreshDatabase`; 9 upload cases moved to a `DatabaseMigrations` file) |
| Full default suites, PostgreSQL 17 | hours in 6 serial chunks (P15.1) | **480 s**, 8 workers (2743 passed, 18 skipped) |
| Full default suites, MySQL 8.4 | >8 h (P15.1, killed/chunked) | **1159 s**, 8 workers (2707 passed, 32 skipped) |
| SQLite, `composer test` | 2473 s serial (P15.1 V1) | **604 s** inside `composer check` (2694 passed, 68 skipped — same counts) |

Commands: `scripts/test-db.sh <pgsql|mysql> [pest args]` (`DB_PARALLEL=8`); `composer test` = `pest --parallel --processes=8`.

## What changed the numbers

1. RefreshDatabase suites migrate once per process (`tests/TestCase`, `PackageTestCase`); a changed generated schema forces `migrate:fresh`.
2. One database per worker (`<base>_w<N>_test`) created by `db_setup` when `DB_PARALLEL=N`; `db_setup` starts only the requested engine.
3. Per-process copy of the Testbench skeleton (`InstallCommandTest` no longer writes into `vendor/`).
4. Security matrix no longer runs `migrate:fresh` + rollback for every dataset.
5. `composer test` runs ParaTest.

## Defects found while parallelising (fixed with tests)

- MySQL: `SchemaInspector::tables` listed the tables of every database on the server (`getTableListing()` without a schema); the Schema doctor/repair suites failed once several databases existed. Product fix: pass the connection database on MySQL.
- Test helpers `SchemaDump`/`SchemaDdl` had the same listing; now use `SchemaInspector::tables`.
- PG golden schema picked up `pg_stat_statements` (installed by the bench metrics in the same database); extension-owned relations are excluded.
- Attachment upload refuses to run inside a transaction: its matrix cases stay on real migrations (`AuthorizationMatrixUploadTest`).

## Not done / remaining

- Suites without `RefreshDatabase` still migrate and roll back per test (about 1.3 s on PG): `Integration/Schema`, `Golden`, `Performance/QueryPlan`.
- Mutation: coverage of the root suites is shared between packages and `--threads` defaults to the CPU count (max 8); not exercised by a full mutation run here (P15.2–P15.4).
- The final full PG/MySQL runs were not repeated after the last fixes (golden query, MySQL table listing); only the affected directories were rerun green (PG `tests/Golden` 86 passed; MySQL `tests/Integration/Schema` 106 passed).
