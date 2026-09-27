# Design remediation evidence · 2026-09-27

Owner-authorized design only, frontier/high (`actual-route.json`, real provider-thread-state captured for P01).
P06/P07 and coordinated P02/P04 contexts use the same actual route through `plan_work.design_context`, because the
native invocation names P01. No attestation was invented. No execution starts, closures or audit-green are authorized here.

Original `findings/03-design-audit.md` and `artifacts/design-audit-2026-09-27/` are byte-preserved;
`original-sha256.json` records their hashes. Remediation decisions/files are in `findings/04-design-remediation.md`.

## Checks

- DA-04: `clients-results.json`, `clients-node22.log`, `clients-node24.log`, `clients-run.sh`, `clients-README-root.md`
  copied verbatim from owner/root scratch `/tmp/chatom-design-clients-zfe6wsoy`. Exits verified: both 0;
  Node 22.23.2/npm 10.9.8 and Node 24.12.0/npm 11.6.2; 25 test files/278 tests each.
  Complete fixtures were present and all workspace dist absent at start. Preliminary missing-fixtures logs are setup
  diagnostics, preserved separately. Tested command sequence equals design `check-clients.sh`; its git-root wrapper
  was syntax-checked, not executed in those non-git scratch copies. Full package locks/registries were not frozen in P01.
- DA-05: `docker-build.log`, `php-image-inspect.log`, `inspect-pg.log`, `inspect-my.log`, `checks.json`.
  Actual P01 Dockerfile built successfully; PDO drivers sqlite/mysql/pgsql and SELECT 1 + server database identity
  checked on own `chatom_remediation_test`. PostgreSQL 17.11, MySQL 8.4.9. Own network
  `chatom-remediation-20260927`; containers carry `chatom.task=design-remediation-20260927`, no published ports,
  no host DB bind mounts. Test-only credentials are embedded in the probes; no existing DB/container was used.
  Recipe uses PHP 8.4, Composer 2 tags and pinned pcov 1.0.12; resolved image ID/log retained. It is a reproducible
  build recipe, not a claim of byte-identical image rebuilds. PHP 8.5/PG18/MySQL9.7 remain execution-matrix obligations.
- DA-01: `dual-{sqlite,pgsql,mysql}.log`, `dual-port.php`, `bootstrap.php` load real design interfaces and
  ConnectionSpaceTransactions, real Laravel DatabaseManager/Connection/DatabaseTransactionsManager. Both ports,
  outer commit/rollback, nested savepoint rollback, immediate callbacks and space≠connection are checked.
  SpaceDefinitions is a fixture registry; current real Panel is aliased to future Space (P03 rename), with explicit
  frozen connection. Neither transaction port nor adapter is faked. No product provider/app boot is involved.
- DA-03: `schema-{pgsql,mysql}.log`, `schema-proof.php` test real RecordingSchemaWriter/SchemaInspector/
  SchemaComparator/SchemaDoctor/SchemaRepairCommand/MigrationJournal and Laravel migration repository.
  Positive exact fixture records one migration. Negatives: varchar length, collation, decimal scale, datetime precision,
  same-name CHECK(true), changed numeric CHECK, identical unsupported definition, missing full type metadata;
  MySQL unsigned/NOT ENFORCED; PG NOT VALID. Refused command exits 1 and leaves journal unchanged.
  Only P07 ErrorCode enum additions and a small SchemaStep are fixtures; classes under test are actual design code.
  Arbitrary SQL equivalence is intentionally unsupported; unverified always refuses repair and accept-definition.
- P06/P07 pure worked examples match their committed `.out`. P07 comparator expected output changed from base-type
  matching to physical types/unverified. `harness-verification.json` records current SQLite design harness pass
  (72 manually applied steps + real migrator scenario); `harness-before-da03.out` preserves the prior output.
  New current `artifacts/P07-design/facts/harness.out` contains honest unverified/refusal output.
  SQLite baseline dump and PG/MySQL pretend DDL are byte-identical to the prior design.
  The harness ran in `/tmp/chatom-remediation-harness-6ffltze_`, tests/Feature, SQLite :memory:;
  copy of SchemaHarnessTest had `uses(Orchestra\Testbench\TestCase::class)` added for standalone binding, vendor symlinked.
  Temporary setup attempts exposed missing Testbench binding, then old positive repair expectations; both were corrected.
  These are design-harness setup/contract updates, not product failures.
- `verify.py`, `checks.json`: PHP syntax (143 design/probe files), shell syntax, focused probes, original audit preservation.
  `plan-lint.log`, `routing-verification.json`, `finalize-*.json`, `final-checks.json` record the final design-only closure.

## Reproduce DB probes

From repository root, build `artifacts/P01-design/code/env/Dockerfile` with tag `chatom-remediation-20260927-php84`.
Create a fresh network `chatom-remediation-20260927`; create your own postgres:17/mysql:8.4 containers with the names
and label above, aliases `postgres`/`mysql`, database `chatom_remediation_test`, user `chatom`, password `design-test`
(MySQL root password `design-root-test`). Wait for pg_isready/mysqladmin ping. Never reuse a foreign matching name.
Mount this repository read-only at `/app`, workdir `/app`, set APP_ENV=testing, DB_DATABASE=chatom_remediation_test.
Run PHP on this directory's `schema-proof.php pgsql`, `schema-proof.php mysql`, `dual-port.php pgsql`, `dual-port.php mysql`.
SQLite dual-port runs directly with host PHP/vendor. `verify.py` is a one-shot capture driver against the exact remediation probe containers (its own dual-* names must be absent);
on a fresh setup create `...-probe-pg`/`...-probe-my` with the schema-proof commands first. It writes only this evidence
directory and own test DB objects. Never run it against an application DB or a product TestCase.

No full future Composer/product suites, PHPStan or Rector execution is claimed: implementation items remain Not started.
The changed artifact code is a verified design example, not installed product implementation. Independent whole-plan audit
is still required for the new fingerprint; this evidence does not record GREEN.

Static input validation: `ready-bundle-verification.json` — both currently executable items dry-render successfully; all 47 readiness positions inspected. `dry-bundles.json` is the earlier exhaustive diagnostic: missing future producer outputs are expected, and its newly introduced directory-only SPI links were corrected to exact filenames. No blocked bundle was persisted and no producer output was fabricated. The independent Routing verification handles each batch actual Exec mode (manual → plan-run, auto route → plan-exec); 32 rows match exactly.

Final infrastructure: all six task-owned DB/probe containers are stopped (exit 0); retained names/IDs in containers-final.json. Image/network and stopped containers are retained as evidence; no foreign resource was stopped or removed. Final fingerprint and gate: final-checks.json; independent audit is still missing, by design.
