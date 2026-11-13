# Run metrics, 2026-11-13

Branch: `analysis/latest-engines-faster-runs`, based on `main` at `909d11e1`.

Four commits, plus the notes in this directory. No file under `packages/*/src` changed. Application behavior, public PHP API, and the schema are the same as `main`.

## Commits

| Commit | Subject | Why |
| --- | --- | --- |
| `45739391` | `ci: test only PostgreSQL 18 and MySQL 9.7` | Laravel 13 was already the only framework line. PostgreSQL 17 and MySQL 8.4 still each ran the full server proof beside the current engines. PostgreSQL 19 was still a release candidate on this date. MySQL 26.10 is an innovation line this suite has never qualified. The current line is PostgreSQL 18 and MySQL 9.7 LTS. |
| `40c49e7e` | `perf(ci): run the sqlite suite on four workers` | The SQLite pull-request job ran Pest in one process. The server lanes already used four workers, which matches the 4 vCPUs of the hosted runner. Local `composer test` uses eight and would oversubscribe that runner. |
| `d3dac2de` | `perf(ci): run each package suite beside the server root suite` | On PostgreSQL and MySQL, seven package installs and suites ran, and only then the root suite. Package `phpunit.xml` files do not force `DB_CONNECTION`, so the job environment is what selects the engine. Those suites stay. They no longer sit in front of the root suite. |
| `bd1b0df6` | `perf(ci): drop repeated lint and mutation commands` | The lint job ran `pnpm lint:packages` again after `scripts/check-clients.sh`, which already runs it. The quality workflow ran `MutationPlanTest` and `MutationReportTest` again after `--p12-only`, which already runs both and fails the job. |

The workflow diff is those four commits. Most of the added lines are the two package jobs in `.github/workflows/ci.yml`. Production source is not in the diff.

## What one pull request executed before

Counted from `main:.github/workflows/ci.yml` and the seven `packages/*/composer.json` manifests.

| Work | Cells |
| --- | --- |
| SQLite root Pest, PHP 8.4 and 8.5 | 2, one process each |
| Root Pest on a server | 4 (PostgreSQL 17, PostgreSQL 18, MySQL 8.4, MySQL 9.7), 4 workers |
| Package suites | 35 = 7 on SQLite + 7 inside each of the 4 server jobs |
| Coverage | 1 extra full SQLite suite |
| `composer test:packages` inside a server job | 2 (one PostgreSQL job, one MySQL job), and each of those looped all 7 packages |

The four server jobs run as a matrix, so wall time of that phase was the slowest job, not the sum. Each of those jobs was sequential: all package suites, then the root suite. The workflow comment already records one measurement of the root suite on the 4-vCPU runner: 323 s with data on tmpfs, 712 s on disk. That number is from before this branch. It is the cost of one root server run, not a before/after of this change.

## What one pull request executes now

| Work | Cells | Change |
| --- | --- | --- |
| SQLite root Pest, PHP 8.4 and 8.5 | 2, 4 workers each | same cells, 4 processes instead of 1 |
| Root Pest on a server | 2 (PostgreSQL 18, MySQL 9.7) | −2 full server root runs (−50%) |
| Package suites | 21 = 7 SQLite + 7 PostgreSQL 18 + 7 MySQL 9.7 | −14 (−40%) |
| Coverage | 1 | unchanged |
| `composer test:packages` inside the root server job | 0 | the loop moved to `packages-postgres` and `packages-mysql` |

Full root Pest invocations per pull request, including coverage: 7 before (2 SQLite + 1 coverage + 4 server), 5 now (2 + 1 + 2). That is 2 fewer full root runs, 29%.

## Wall time versus CI minutes

These are structure counts, not a stopwatch. The full suite was not run here, and no PostgreSQL or MySQL service was started.

- CI minutes for the server root suite drop with the two removed lanes. Those lanes used to run in parallel with the lanes that remain, so removing them does not by itself shorten the wait for the remaining PostgreSQL 18 or MySQL 9.7 root job.
- The wait for a server lane does shorten where the package loop used to precede the root suite. The root job and the seven package jobs of that engine now overlap. The new wait is the slower of the root suite and the slowest single package, not the root suite plus the sum of seven packages.
- The SQLite job can use four cores instead of one. No local timing was taken, so there is no percentage for that job. The upper bound on a CPU-bound suite is the worker count. This suite also builds a schema in each process, so four workers are not a measured 4×.

## Repeated commands removed

| Place | Before | After |
| --- | --- | --- |
| Lint job, TypeScript step | `check-clients.sh` and then `pnpm lint:packages` | `check-clients.sh` only. The script already runs `pnpm lint:packages` |
| `quality.yml` planner step | `--p12-only` and then Pest on `MutationPlanTest` + `MutationReportTest` | `--p12-only` only. That mode already runs both files |

A read-only pass also found that the JS job runs `pnpm quality:js` and then `check-clients.sh`, which repeats build, lint, typecheck, and `lint:packages`, and runs the Vitest suite a second time. That script is shared. Cutting the overlap inside it would change every caller, so it is listed in [proposals.md](proposals.md) and was not edited.

## What did not get better

- Production PHP: 0 files. No duplication was removed from `packages/*/src`. No query was batched. No public method changed.
- The workflow YAML grew. The package jobs repeat the service setup that the root server jobs already have. A reusable workflow would shrink that copy and was not attempted.
- `chatom:schema:doctor` catalog proofs still treat MySQL 8.4 and PostgreSQL 17/18 as the proven families (`tests/Support/Schema/SchemaDoctorHarness.php`). CI no longer starts MySQL 8.4 or PostgreSQL 17. PostgreSQL 18 still matches the proof. MySQL 9.7 does not, so those MySQL proofs skip. That hole is in [proposals.md](proposals.md), not papered over.
- Forum and voice-message tests are still on the root `Modules` suite and on their package jobs, so those two packages still run twice per engine. The package bootstrap and the root bootstrap are not the same run. One of them was not dropped.
- The coverage job is still a separate full SQLite suite.
- PHP 8.4 and 8.5 both remain. Node 22 and 24 both remain. The request named Laravel and the databases.
- The bench compose image stays `postgres:17` in `bench/versions.lock.json`. GitHub Actions bench jobs now use `postgres:18`. The published capture was not remeasured.
- Local default images in `scripts/db-test-env.sh` and `scripts/test-consumer-db.sh` now match the matrix (`postgres:18`, `mysql:9.7`).

## Checks that were run

On PHP 8.4.27:

- `php scripts/support-matrix-gate.php` and the same command with `negative` both printed `ok: true`.
- Pest: `tests/Arch/SupportMatrixTest.php`, `tests/Unit/Quality/DbTestEnvironmentTest.php`, `tests/Unit/Quality/CiDbWorkersTest.php`, `tests/Unit/Quality/CiGateTest.php`, `tests/Unit/Bench/RenderEnvelopeTest.php`, and the release-gate tests that a tag may skip only `commits` and that a quality-only run is refused on a tag.
- Those focused tests passed. The whole Pest suite, package suites, and a real database service were not run.
