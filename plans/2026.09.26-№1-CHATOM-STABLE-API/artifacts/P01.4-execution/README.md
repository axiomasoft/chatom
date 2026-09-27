# P01.4 — Completion Notes

All required execution checks have completed. Independent A01 review is GREEN (a01-review.md), with no open Blocker/Major findings.

## CI jobs and decisions

- lint: PHP84, Pint, PHPStan plus P01.1 shrink-only baseline, P01.3 ownership, frozen API and shared fixtures, support-matrix and docs claim positive/negative checks, docs build, complete client script on Node24.
- test: PHP84/85 x Laravel12/13, SQLite dev-only, full suite including P01.5 Golden. Owner-approved D18 clarification: Laravel12 uses Testbench10/Pest4/type-coverage4; Laravel13 and the primary environment keep Pest5/type-coverage5. Both PHP84 and PHP85 Laravel12 full suites passed1821/41 skips, PHP85 Laravel13 passed1821/41 skips.
- packages: all9 independent package install/test/dependency checks (P01.2); local test/deps final receipt GREEN for all9, fresh install evidence retained from closed P01.2.
- test-postgres: PostgreSQL17/18 primary (D19), both PDO drivers and actual `_test` identity preflight, full Pest plus schema golden, named forum DB, concurrency repeat and commit-bound regression baseline. Both private full suites pass1851/11 skips. PG18 named forum1pass/38assertions and harness10pass/29assertions, PG17 regression all12 scenarios classified as expected (REG-N02 retains its explicit synthetic known-red obligation; no promotion).
- test-mysql: MySQL8.4/9.7 supported (D19), real preflight, full JUnit then shrink-only known-red comparison determines outcome; Pest failures alone are not hidden as successful product tests. Disposable binary-log policy permits forum guard triggers.
- coverage: existing90% lines floor retained, PHP84/SQLite.
- gate-sensitivity: existing controls plus P01.1 baseline growth, P01.3 ownership, P01.5 golden, support matrix and MySQL comparator controls. The comparator rejects missing/empty/skipped-only suites, new failures and catalog entries whose failure vanished.
- js: clean Node22/24 complete script, all builds in dependency order plus typecheck/tests. Both complete clean runs passed (P01.5 receipts).
- consumer-install, consumer-install-floor, consumer-upgrade, consumer-install-postgres, laravel-reference-consumer: retained, unsupportedPHP83/L11 rows replaced; PostgreSQL consumer service18 (D-P01-08), actual preflight retained.
- quality-mutation: the old Infection command failed before executing mutations (P00 E9, unknown --only-covered option). Replaced by scheduled/manual Pest-native mutation on the same four core zones, with --min=0; no mutation threshold change (PLAN3.P12.3). Host execution initially refused missing coverage; the existing PHP84 test image provides PCOV. Cross-file viewer helpers prevented isolated parallel baseline workers from running; their unchanged functions were moved to an explicitly required fixture file (15 capability tests and 30 read-path tests pass independently). Parallelism is retained with two workers. Pest expects one comma-separated --class argument: repeated flags select only the last zone, so CI now names all four zones in one argument. The final four-zone run passed its full parallel baseline (1821pass/41skips), then created and tested704 mutations across28 files, score100%, exit0; see mutation-four-zones.log. No GitHub Actions push was performed.

## Authorized repairs and verification findings

Owner explicitly moved receipts and forum bootstrap compatibility forward from P07.6. Six VARCHAR255 receipt key values remain intact; MySQL uses a length-framed SHA256 generated binary digest unique key with exact binary key collation, full original tuple predicates and the named duplicate constraint. The digest is hidden from model serialization. PG/SQLite schema and replay behavior remain unchanged. Focused controls exercise full-size emoji keys, replay/fingerprint conflict and distinct case/accent/trailing-space/framing/actor tuples.

MySQL CHECK(parent_id) cannot coexist with its ON DELETE SET NULL foreign key. Before-insert/update self-parent guards replace that CHECK for category/tag only; raw insert/update rejection and parent deletion to childNULL are tested. Existing PG CHECK/cycle guards and SQLite guards stay intact. MySQL installation trigger permissions are documented. These bootstrap repairs do not add a deployed upgrade migration: the affected former MySQL schema cannot install successfully.

The live docs gate incorrectly compared an archived packed-release source digest to current source, invalidating any authorized source fix. It now validates archived packed/consumer facts and candidate digest against their archived receipts; archived artifacts were not rewritten. Controlled archived-receipt drift still fails.

PHP85 interface self reflection is canonicalized to the existing frozen spelling; snapshot bytes are unchanged. Projection missing-ID fixture uses a valid absentUUID. Two concurrency fixtures now stage A's unique insert before ready barrier: release order alone is not process scheduling order; all winner/replay assertions stay intact. Regression runner now uses JUnit rather than misclassifying Pest skip-only output as GREEN; ledger unchanged.

Task's inferred dependency ordering incorrectly used item numbers despite this plan explicitly declaring P01.5 before P01.4. Owning source fixed at swissknifeman commit79f64b62 (2 files only), 12focused tests GREEN. Broader735 tests had2 pre-existing lint/journal-index failures reproduced using original source; evidence retained. Other owner changes in that repository were preserved.

check-affected's standalone Arch runner uses the same1GB memory limit as root tests; default host128MB exhausted PHP parser memory. Arch73pass after the correction. Full root composer check after the fixture isolation repair passes1825/37 skips (8732assertions). PDO preflight controls prove configured/actual `_test` identity and SELECT1 on both runtimes/drivers, and unsafe names fail before marker.

## Final MySQL and gate evidence

Both isolated MySQL8.4/9.7 full runs executed1823 tests:1702passed,121failed,39additional skipped. Raw Pest exit2 is retained. The identical121 failures are individually classified in tests/Support/db-known-red/mysql.json; both real shrink-only comparators exit0. Groups:76overlong generated constraints,26search ESCAPE syntax,10JSON object ordering,3fixture-DDL implicit commits,3reaction aggregate ordering,2forum poll fixture foreign keys,1benchmark driver allowlist. Product compatibility remediation remains P07.6; benchmark manifest remains PLAN3.P11.3. New receipt Unicode/replay/key-identity and raw forum self-parent/delete controls pass in both reports.

Full test-quality-sensitivity exits0, including new/fixed known-red controls and empty/skipped-only refusal. The separate DB guard preflight controls cover the sensitivity script's environment-skipped DB guard section. Interrupted slow overlay runs are not acceptance evidence; final disposable MySQL data dirs used1GiB tmpfs, without changing the repository wrapper.

After phase closure Task plan-lint retains2 inherited diagnostics: P01.1/P01.2 historical write-site annotations. Both were already recorded in closed P01.3; no new diagnostics remain.

P01.4/P01.5 terminal states are GREEN; eligible P01 phase closed inline. Final delivery receipt: finalize.json. No push.
