---
id: D12
date: 2026-10-03
status: accepted
item: P08.8
items: [P08.8]
supersedes: []
superseded_by: null
---

# D12 — D-P08-X: external default-space schemas and testkit migration dependencies

**Actor:** codex/gpt-6.1-sol/high, within the authorized P08.8 barrier repair rule.
**Evidence:** `artifacts/P08.8-execution/checks/barrier-red.log`, `barrier-arch-tests.log`,
`affected-tests.log`, `example-tests.log`, `consumer-install.log`.

## Solution

`SchemaMigrationFiles::sync()` skipped every default-space step, assuming each package shipped
its migration loader. An external registrar schema contribution alone could not create its default
table. Remove that skip: check existing supplied files for equality/conflict and write only missing
steps into the host's migration directory. Existing migrations, names and DDL are unchanged;
the registered SchemaComponent remains the owning extension point. The command's comment is updated.

`SchemaSyncCommandTest` has a red→green regression: supplied default migrations are not duplicated,
a missing external step fails `--check`, sync writes it once, repeated check succeeds and edited
files remain untouched as conflicts. A real clean consumer applies the external foreign key and table.

This exposed a testkit boundary: without RefreshDatabase, Testbench immediately migrates the
explicit directory before existing provider dependencies. `PackageTestCase` includes all registered
provider migration paths in that branch; the RefreshDatabase branch retains path registration.
The external Plugin contract (including schema two-space up/down and cache reload) and the existing
testkit sensitivity/smoke suites prove the repair. No plugin provider migration loader is introduced.

## Affected files and compatibility

Only these core files change: `Schema/Internal/Services/SchemaMigrationFiles.php` and
`Schema/Internal/Console/SchemaSyncCommand.php`. The companion repair is
`packages/testkit/src/PackageTestCase.php`; tests include the existing SchemaSyncCommand suite
and external contract suites. Public signatures, wire formats, released schema steps and dependency
direction remain unchanged. The example imports only classified core API/SPI.

## Why

The external consumer demonstrated a concrete missing migration and dependency ordering failure. The fixes use the existing owning extension points and preserve immutable steps and public signatures; the core regression and contract suites prove the repaired behavior.
