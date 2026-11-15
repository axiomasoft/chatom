# Tests

Two kinds of suites: the root suite in `tests/` (Pest, Testbench, all packages booted together) and the own suite of each
package in `packages/<package>/tests` (own `vendor/`, own `composer test`). `scripts/t` is the one entry point
(`CONTRIBUTING.md`, "Running tests").

The full root suite includes the live npm-publication conformance proof. Prepare the client outputs with
`pnpm install --frozen-lockfile` and `pnpm build` before `scripts/t all`; the owning PHP package suites do not need
those outputs. CI builds the clients once in lint and gives the same-SHA artifact to the full SQLite and coverage
jobs. The server selection excludes this publication proof.

## Zones

`tests/zones.json` is the single map from source paths to the tests that cover them. Three things read it, through
`scripts/quality/ZoneMap.php`: the Pest groups (`tests/Pest.php`), `scripts/t --changed` (`scripts/test-changed.php`)
and the checks in `tests/Arch/ZonesMapTest.php`. Do not copy it into shell or YAML.

| Zone | Owns (`src`) | Tests |
| --- | --- | --- |
| `core` | `packages/core` | `packages/core/tests` |
| `testkit` | `packages/testkit` | `packages/testkit/tests` |
| `testkit-root` | | `tests/Unit/Testkit`, `tests/Feature/Testkit` |
| `attachments`, `forum`, `poll`, `voice-message`, `webhooks` | `packages/<name>` | `packages/<name>/tests` |
| `unit` | | `tests/Unit` (Configuration, Documents, Errors, Operations, Plugins, Schema, Spaces, Support) |
| `feature` | | `tests/Feature` |
| `integration` | | `tests/Integration` (top-level files, Http, Contracts, Pipelines, Repair, Realtime, Configuration, Forum) |
| `agentools-chatom` | `integrations/agentools-chatom` | `tests/Integration/AgenToolsChatom` |
| `composition-packages` | | `tests/Integration/Composition/Packages` (package-specific bootstraps, cross-package assertions) |
| `schema` | | `tests/Integration/Schema` |
| `relocation` | | `tests/Integration/Extraction` |
| `security` | | `tests/Integration/Security` |
| `bench` | `bench` | `tests/Unit/Bench`, `tests/Integration/Bench` |
| `quality` | `scripts`, `tools`, `.github`, lint configuration | `tests/Unit/Quality` |
| `regression` (tail) | | `tests/Regression` (outside the default Pest run: `scripts/test-regression-baseline.sh`) |
| `performance` (tail) | | `tests/Performance` |
| `golden` (tail) | | `tests/Golden` |
| `consumers` (tail) | `docs`, `examples`, `apps`, `tests/Consumer`, the JS toolchain files | `tests/Consumers` |
| `arch` (tail, always) | the root `*.md` files | `tests/Arch` |

A path of the map is a file or a directory and the most specific one wins: `tests/Integration/Schema` is carved out of
`tests/Integration`. `uses` lists the zones a zone depends on; `ZonesMapTest` requires it to cover every package whose
namespace the zone's files import, so the map cannot understate an import. `core` is one strongly connected component
(every source directory of `packages/core/src` imports another and is imported back), so the map does not split it: a
change under `packages/core` selects everything that uses core, which is every zone. Splitting it would need declared
dependencies that no import proves.

What the map cannot see: container bindings, events, configuration and the shared database schema couple zones without
an import. A zone is chosen by file ownership and imports only. The map is a fast feedback aid; the evidence for a plan
or a release is the full run on every engine (`scripts/t all`, no path).

## Which run when

The optional `PlatformIntakeTest` and `OwnerDeliveryTest` in the AgenTools–Chatom zone need the compatible private
PLAN2 PostgreSQL candidate and a disposable PostgreSQL database; without it they report a skip. The installed lane
uses a fresh Composer mirror, that consumer's own `vendor/bin/pest`, explicit `TEST_DB_DIR` and a bootstrap that checks
runtime Reflection paths. The owner restart worker inherits that bootstrap. Older component subprocess fixtures
still use the workspace vendor and are not exact consumer subprocess proofs. Host authority/snapshot/policy remain
fixtures. See the adapter README and `tasks/2026-10-31-chatom-ai-transcript-I5.3-continuation.md`; installed owner
checks do not establish the Edufy MessengerPort or live speech gates.

Pick the smallest row that covers the change. Times are wall clock on the shared dev box (12 workers); "not measured" means the full server run was not timed.

Packed consumer runners keep compact receipts and JSON observations, then remove their owned temporary applications,
installed dependencies and per-run package archives on successful or failed exit. They do not retain full installed
trees as evidence. To build archives intended for delivery, use `scripts/release/build-archives.sh <dir>` explicitly.

| Situation | Command | Time |
| --- | --- | --- |
| Every step of a task (refactor, docs, one package) | `scripts/t --changed --db=auto` (server engine only when a database-layer file changed) | 0.5–2 min |
| Migration, query, repository or schema change | `scripts/t --changed --db` | 2–5 min |
| Before pushing a database-heavy branch | `scripts/t pgsql --group=database --keep`, `scripts/t mysql --group=database --keep` | PostgreSQL 2.1 min (2369 tests); MySQL 3.5 min (2389 tests) |
| Closing a plan, a release, or on owner request | `scripts/t all` (no path) | SQLite 2 min (was 4.5); server lanes not measured |

Explicit-only tools: never part of a regular task or a plan step, only when the task is about them or the owner asks.

| Tool | Command | Purpose |
| --- | --- | --- |
| Load and benchmarks | `bench/`, `composer test:performance`, the `bench` workflow | throughput and latency envelopes |
| Mutation | `composer test:mutation` | test strength of a zone |
| Coverage | `composer test:coverage` | the coverage floors |
| Fuzz depth | `CHATOM_FULL_SEEDS=1` | the 300-seed replay (weekly and tags already do it) |

Two runs against the same `--keep` server queue on a lock (`scripts/test-db.sh`) instead of sharing databases; a run
without `--keep` gets its own container and port.

## Groups

| Group | Tests |
| --- | --- |
| `zone:<name>` | the tests of one zone in the root suite |
| `database` | the root tests whose result can depend on the database engine: everything that boots the Chatom `TestCase` (`tests/Feature`, `Integration`, `Regression`, `Performance`, `Golden`, and the `Arch`/`Consumers` files that use it) and every package suite |
| `database:<name>` | the `database` slice of one zone |
| `database-free` | a file that never touches the database (it skips the schema work) |
| `shared-baseline`, `committed-baseline` | isolation modes of `TestCase` for MySQL (see its comments) |

Groups label tests; they never change which tests exist. `pest --list-tests` is the same with and without them.
`tests/Unit` has no Chatom `TestCase`, so it is not in `database`; the `Arch` tests that boot it are.

## Commands

| Need | Command |
| --- | --- |
| Zones a change touches, on SQLite | `scripts/t --changed` |
| The same against a branch point | `scripts/t --changed --base=main` |
| Without the tail zones | `scripts/t --changed --quick` |
| What would run and why | `scripts/t --changed --dry-run` |
| The selection plus its `database` slice on the servers | `scripts/t --changed --db` (or `--db=pgsql`) |
| The selection on one server engine | `scripts/t pgsql --changed` |
| The old name-based guess | `scripts/t --near` |
| One zone | `scripts/t --group=zone:security` |

`--changed` exits 2, runs nothing and says why when the change touches the test harness (`tests/Pest.php`,
`tests/TestCase.php`, fixtures, composer files, the runners) or a file that no zone, harness or ignore path of the map
classifies. Only the full suite is a safe answer there. When every changed path is ignored (plans, notes) it says so;
"nothing selected" is never reported as a pass.

## Writing a test

1. Put it in the directory of its subject. The zone follows from the path; a new top-level directory or package needs a
   zone in `tests/zones.json`, and `ZonesMapTest` fails until it has one.
2. A test that boots the Chatom `TestCase` belongs to the `database` slice automatically when it lives in a covered
   directory. A file that does not touch the database says `pest()->group('database-free')`.
3. A new package imports other packages only through zones it lists in `uses`.
4. A dataset that multiplies factors must say why each factor can change the outcome. Do not repeat a case that cannot
   catch a different defect; a matrix over a security decision is not reduced by size.

## Seeded properties

The fuzz properties (`Integration/Security/EgressFuzzTest.php`, `DocumentLimitsFuzzTest.php`) draw their examples from one
fixed seed (`CHATOM_FUZZ_SEED`, default `20261003`), so a run replays the same examples everywhere and a failure prints
its seed and case. A pull request replays the first 100 cases (`Seed::PR_CASES`); the weekly run and a `v*` tag set
`CHATOM_FULL_SEEDS=1` and replay all 300, the same sequence extended (`FuzzSeedTest` proves the 100 are a prefix of the
300). `CHATOM_FUZZ_CASES=N` overrides both. A test that compares its result with a frozen snapshot of every seed must
not run on a part of the seeds.

## CI layers

| Run | What | Why |
| --- | --- | --- |
| Pull request | SQLite on PHP 8.4/8.5 x Laravel 13, 4 workers, full root suite; PostgreSQL 18 and MySQL 9.7 run `scripts/ci-server-suite.php` (tests that boot that connection, 4 workers, tmpfs, one database per worker) beside one job per package on each engine; quality, consumer and security jobs | the evidence before a merge |
| `ci-gate` | one job that needs every other job of the workflow and checks how each ended | one status to require; a job that silently stops running cannot turn it green |
| Weekly schedule, `v*` tag | the same workflow with `CHATOM_FULL_SEEDS=1`; a red schedule opens or updates one issue | depth that adds no wait to a pull request; the release is proven on the exact tagged commit |
| Local | `scripts/t --changed`, `scripts/t all` | feedback, and the evidence for a plan |

`scripts/t --changed` never replaces the pull-request run: the zones are chosen from file ownership and imports, and the
server engines run the whole suite there.

The testkit excludes ParaTest 7.28.0: its [`SuiteLoader::$tests`](https://github.com/brianium/paratest/blob/cac9f8cd1a5904c7584f82804b2a2d7f0c25d9b8/src/WrapperRunner/SuiteLoader.php)
contains grouped filename arrays, while Pest 5.3.5's [`WrapperRunner::getTestFiles`](https://github.com/pestphp/pest/blob/e7a1b483f094a5f8e9371bb6be8c70a5d98a9333/src/Plugins/Parallel/Paratest/WrapperRunner.php)
requires each value to be a string. Fresh installs therefore failed before running parallel tests. The shared constraint
applies to package and consumer suites through the testkit; later upstream versions remain eligible for CI qualification.
