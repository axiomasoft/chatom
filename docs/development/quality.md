# Quality gates

Run commands from the monorepo root with PHP 8.4+, Node 22.12+ and the pinned pnpm version. Install Composer dependencies and run `pnpm install --frozen-lockfile` first.

| Gate | Command | Required result |
| --- | --- | --- |
| PHP aggregate | `composer quality:php` | Pint, PHPStan max with strict/deprecation rules, Rector dry run, public typing and hygiene pass |
| Strict policy | `composer quality:strict` | Complete product/bench source roots; empty final baseline; no blanket or inline suppressions |
| Public typing | `composer test:types` | Public PHPStan profile passes; aggregate Pest type coverage ≥99.5%; public policy passes |
| Hygiene | `composer quality:hygiene` | Strict types, comments, concrete finality and readonly policy pass; exact extension ledger stays live |
| Contracts | `composer test:api-manifest`, `composer test:api-classification`, `composer test:contracts`, `composer test:ownership` | Manifests, classifications, wire generation and owning package boundaries agree |
| JS aggregate | `pnpm quality:js` | Lint, typecheck, build, package checks, Knip, public declarations and owning coverage pass |
| Mutation configuration | `php8.4 scripts/mutation.php --package=all --config-check` | Every owning source file has exactly one zone; full metapackage is explicitly N/A |
| Mutation reports | `php8.4 scripts/mutation.php --package=all --check-reports` | Current complete reports meet each zone's floors |
| BC controls | `php8.4 scripts/bc-check.php --mode=self-test` | Same-reference/public/Internal refusal fixtures pass |

Public typing requires complete native or PHPDoc types, including inherited trait members. Bounded JSON shapes and generics describe actual values. A native `mixed` declaration may retain compatibility when its PHPDoc has a truthful bound. Generic return values use templates, rather than an unbounded catch-all. Exact generic/interop/config-test exceptions live in [the policy inventory](../../tests/Arch/quality-policy.json), with their rationale and consumer tests. These are policy exceptions, not PHPStan suppressions. Public API/native signatures remain SemVer surfaces.

Public JS declarations are traversed through exported and reachable symbols: nested `any` and double unknown assertions fail. Validated unknown event envelopes remain open boundaries. Knip treats package entry exports as external roots, and rejects private orphans and unresolved dependencies.

JS coverage merges all UI contexts per owning package using Istanbul maps, retaining uncovered runtime modules and shared branches. Core requires ≥90% lines/statements/functions and ≥85% branches; attachments, voice-message, poll, forum and testkit require ≥80% lines/statements/functions and ≥75% branches. Missing contexts, altered reports or stale source/test/config fingerprints fail. Type-only modules are excluded only after AST verification. Reports live under `coverage/<owner>/<context>/` and `coverage/packages.json`.

Mutation floors are MSI/covered MSI: security **95/95**, consistency **90/90**, general **75/90**, independently per zone. The runner uses full executable source, including uncovered mutants. PR source changes select added/modified files, with real dependent package closure; test/config/harness changes select full affected packages. Nightly selects the full scope. A missing base, coverage/report, stale fingerprint, failed original suite or zero executable mutants fails. Exact equivalent mutants require a live file/line/mutator/rationale/test entry. Coverage and score artifacts live under `var/mutation/`.

CI calls the same commands with failure propagation. Its package matrix contains all ten source owners, including broadcasting, webhooks and testkit. `scripts/test-quality-packages.sh --packages=<owner>` runs isolated owning suites and dependency checks; testkit uses `tests/Feature/Testkit` in the root harness. Supported PHP/Laravel/SQLite/PostgreSQL/MySQL matrix versions stay in [the CI workflow](../../.github/workflows/ci.yml).

For a bounded mirror qualification, dispatch `ci.yml` with `quality_only=true` and `quality.yml` with `infrastructure_only=true`. These explicit manual modes defer product suites and full mutation scores; PR/scheduled defaults keep their blocking jobs. Workflow validation runs in the mirror infrastructure job. Mirror snapshots must include package tests (Git export-ignore release archives omit them). Save the mirror revision, run URLs, outcomes and source fingerprints.

`scripts/check-affected.sh --base <ref> --dry-run` shows owning test and quality commands. It refuses a missing base. `scripts/test-quality-sensitivity.sh --p12-only` exercises independent synthetic baseline, PHP policy, mutation score/report, JS declaration/coverage/Knip and BC controls. The full command also exercises existing architecture and documentation gates. Fixtures use disposable directories and do not insert probes into the working tree.

These gates are configured here; full product suites, mutation scores and final convergence are qualified at release. BC preparation uses owning per-side snapshots, while enforcement requires an explicit release tag baseline at publication. Passing preparation does not claim release compatibility. Existing performance deviations remain open until their planned qualification.

## Running the suites quickly

A full PostgreSQL or MySQL run is slow because of repeated DDL, not because of test logic. The harness removes most of it; the rules below keep a run short without weakening a check.

- **Run a full suite only on frozen code.** Each full run (all packages, PostgreSQL, MySQL, mutation) starts from an unchanged input. Between those runs use the affected scope: `tests/Unit`, `tests/Arch`, the changed package and the touched paths on a real database.
- **Triage a failure by rerunning it, with the same seed.** Pest prints `Random Order Seed`; rerun only the failing files with `--order-by=random --random-order-seed=<seed>` instead of repeating the whole suite. An order-dependent failure needs the seed of the run that produced it.
- **One database engine per environment.** `scripts/test-db.sh <pgsql|mysql> [pest arguments]` starts only that engine, creates one database per worker (`DB_PARALLEL`, default 4; `0` runs serially) and runs `pest --parallel`. `db_setup` accepts engine names or `DB_ENGINES` when you drive `scripts/db-test-env.sh` yourself; without them it starts both engines as before. `DB_FAST=1` keeps the disposable data directory in tmpfs without fsync and is the default of `scripts/test-db.sh`.
- **Follow progress while it runs.** `scripts/test-db.sh` writes the PHPUnit event log to `var/quality/test-db/<engine>-events.log`; `tail -f` it, or pass `TEST_LOG_DIR` to keep several runs apart.
- **A suite with `RefreshDatabase` migrates once per process.** The first test builds the schema, later tests only open a transaction, and a test that needs a different generated schema forces a fresh build. A suite without `RefreshDatabase` still builds and rolls back its own schema, and starts from an empty database.
- **Tests do not write into the shared Testbench skeleton.** The root `Chatom\Tests\TestCase` works on a per-process copy, so publishing tests such as `InstallCommandTest` are safe in parallel.
- **Mutation scales with the host.** `scripts/mutation.php` defaults `--threads` to the CPU count (at most 8); thresholds and per-package `infection.json5` policy are unchanged. A `--package=all` run executes the root suites with coverage once and shares that run between packages (`var/mutation/_shared/`), instead of once per package.
