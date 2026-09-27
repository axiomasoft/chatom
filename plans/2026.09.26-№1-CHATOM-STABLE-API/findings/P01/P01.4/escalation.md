# P01.4 — interrupted at MySQL acceptance boundary

Status: escalation; P01.4 is not complete. P01.5 has not started.

MySQL 8.4 and 9.7 preflight passed using the existing isolated DB wrapper: all PDO drivers, live SELECT 1 and exact configured/actual disposable test identity. The full suites were stopped after completed cases exceeded the dossier §4 P01.4 40% failure threshold; their JUnit output is incomplete and is not suitable for seeding a catalog. Counts in partial-counts.json describe completed output only, not a full-suite result.

A separate disposable MySQL 8.4 database reproduces the first root cause with one selected test: SQLSTATE 42000 / error 1071, `chatom_receipts_receipt_key` exceeds the InnoDB 3072-byte key limit. The migration fails before assertions. See mysql84-diagnostic.xml and mysql84-diagnostic.log. This is a core schema incompatibility, not failed credentials, missing PDO or wrong database identity. Shrinking columns or replacing the unique key changes a SemVer schema/operation-deduplication surface and is excluded from P01.4; the planned owner is P07.6.

Partial implementation: CI platform axes, all declared CI jobs and gates; support-matrix source and claim gate with three negative controls; MySQL guarded connection configuration/live identity; PostgreSQL-only skip reasons; consumer floor rows; docs claims surfaced by the new gate; known-red comparator. No known-red catalog was created, because bulk bootstrap failures must not be accepted as known-red.

Verified: support-matrix check and negatives pass; actionlint 1.7.10 passes; Pint passes; root PHPStan passes (host turbo-extension startup warning); Rector dry-run passes; ownership/boundary tests 14 passed / 90 assertions. Existing docs claim gate negative controls pass, but its positive check fails on archived P12 candidate bytes versus current source (core manifest changed in earlier P01 items). No archived receipts were rewritten.

Unverified/incomplete: full PostgreSQL 17/18, full MySQL 8.4/9.7, PHP 8.5/L12/L13, clean Node 22/24 clients, mutation execution, complete sensitivity suite, composer check. CI references P01.5 check-clients.sh/test:golden, which do not exist yet: this is a partial uncommitted batch, not a shippable CI state.

CI mapping: lint = P01.1 baseline + P01.3 ownership + claims/contracts; test = D18 plus P01.5 Golden; packages = P01.2; test-postgres = D19 + existing forum/concurrency/regression + P01.5 schema; test-mysql = D19 + shrink-only comparator; coverage/gate-sensitivity = preserved; consumer floor/upgrade = D18; consumer-install-postgres = D-P01-08 PG18; js/docs/TypeScript = D-P01-09 Node22/24; quality-mutation = E9 Pest-native (Infection as-configured did not execute). No jobs deleted; removed unsupported matrix cells and isolated Infection installation step.

Owner decision needed: authorize bringing the receipts-index MySQL schema fix into a focused dependency task before resuming this batch, or revise the P01 acceptance/dependency order explicitly. Default constraints forbid silently weakening utf8mb4, uniqueness, test selection or the failure threshold. After that decision and repair, rerun `$ task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.4 P01.5` in this chat.
