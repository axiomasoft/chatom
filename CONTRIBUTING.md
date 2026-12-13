# Contributing

## Prerequisites

PHP 8.4–8.6, Composer 2, Node 26 and pnpm 12.6.0 (pinned in `package.json`).

## Setup

Composer and the packed consumer tests use Packman in a sibling checkout. Run these commands from the Chatom root to use the revision pinned in CI.

```bash
git clone https://github.com/axiomasoft/packman.git ../packman
git -C ../packman checkout --detach "$(awk '$1 == "ref:" {print $2}' .github/actions/setup-packman/action.yml)"
composer install
pnpm install --frozen-lockfile
cd docs && npm ci
```

## Layout

This is a monorepo. PHP code lives in `packages/<package>/src`, tests in the root `tests/` suites or `packages/<package>/tests`, TypeScript clients in `packages/<package>/js`, package documentation in `packages/<package>/docs` and applications in `apps/`.

## How to send a change

1. Open an issue or pull request on GitHub.
2. Keep the PHP core transport-agnostic. Feature packages use only public core
   contracts and do not write tables owned by another package.
3. Run the checks for what you changed:
   - `composer lint:check`, `composer analyse` and `composer refactor:check` for PHP style, static analysis and refactor rules;
   - `composer check:affected` for the checks the diff needs;
   - `composer docs:check` for documentation, generated references and claim gates;
   - `pnpm -r test` for the TypeScript clients.
4. Write commit messages as described in [Commit messages](#commit-messages).

## Commit messages

Every commit and every pull request title follows [Conventional Commits](https://www.conventionalcommits.org/):
`<type>(<scope>)!: <subject>`, where `type` is one of `feat`, `fix`, `perf`, `refactor`, `docs`, `test`, `build`,
`ci`, `style`, `chore`, `revert`; the optional `scope` is a kebab-case package or area (`core`, `forum`, `bench`);
`!` marks a breaking change. The subject is English, printable ASCII, at most 100 characters for the whole header,
without a trailing period. The body explains why the change is needed and how it was verified.

`composer check:commits` (`scripts/check-commits.sh origin/main`) checks the commits of a branch; CI runs it on every
pull request. The type decides which changelog section a change lands in.

## Documentation

Package documentation is edited in `packages/<package>/docs`, then published into the site with `composer docs:sync`; never edit `docs/packages/` by hand. Install, API and operator claims in `docs/` are gated by `composer test:docs-claims`: a PHP fence that names a `Chatom\…` symbol either carries a `chatom-claim=<ID>` attribute or is marked `class=illustrative`.

## Changelog

A user-visible change adds an entry under `## [Unreleased]` in the changelog of the package it touches (`packages/<package>/CHANGELOG.md`), and in the root `CHANGELOG.md` when it spans packages. `php scripts/changelog-slice.php <package> [--since=<ref>]` prints a draft from the commit history; edit it before pasting. A deprecation also needs an entry in the [upgrade guide](docs/upgrade.md).

## Quality gates

Run from the monorepo root after `composer install` and `pnpm install --frozen-lockfile`.

| Gate | Command |
| --- | --- |
| PHP aggregate (Pint, PHPStan max, Rector dry run, typing, hygiene) | `composer quality:php` |
| Strict policy (no baseline, no suppressions) | `composer quality:strict` |
| Public typing (type coverage at least 99.5%) | `composer test:types` |
| API manifests, classification, wire contracts, package ownership | `composer test:api-manifest`, `composer test:api-classification`, `composer test:contracts`, `composer test:ownership` |
| TypeScript (lint, typecheck, build, Knip, public declarations, coverage) | `pnpm quality:js` |
| Mutation zones and reports | `php scripts/mutation.php --package=all --config-check`, `--check-reports` |
| Backward-compatibility controls | `php scripts/bc-check.php --mode=self-test` |
| Documentation | `composer docs:check`, then `cd docs && npm run docs:build` |

Mutation floors (MSI / covered MSI): security 95/95, consistency 90/90, general 75/90. JS coverage: core at
least 90% lines, statements and functions and 85% branches; other packages 80% and 75%.

Running tests: `scripts/t [sqlite|mysql|pgsql|all] [options] [pest arguments]` is the one entry point. Which run fits which
change, with timings, and the explicit-only tools (bench, mutation, coverage): "Which run when" in `tests/README.md`.

| Need | Command |
| --- | --- |
| Whole repository on SQLite, 8 workers | `scripts/t` |
| One path, filter or group on MySQL | `scripts/t mysql tests/Integration/Security`, `--filter=Name`, `--group=name` |
| A package's own suite on a server engine | `scripts/t mysql -p forum` |
| Repeated runs without paying container start-up | add `--keep`; remove the containers with `scripts/t --stop` |
| The zones the changes touch and the zones that use them | `scripts/t --changed` (`--base=REF`, `--quick`, `--dry-run`, `--db`; exits 2 when only the full suite is safe; a shortcut, not evidence; `tests/README.md`) |
| Only tests next to the files changed against HEAD | `scripts/t --near` (exits 3 if nothing maps) |
| Full run on every engine at once (evidence for a plan) | `scripts/t all`, no path (8 workers per engine) |

Server engines start a disposable container (`scripts/test-db.sh`) with one database per worker. Workers: `-j N`
(default 12 for MySQL and PostgreSQL, 8 for SQLite; 0 is one process). Beyond about 12 workers a run no longer gets
faster: its time is set by the longest test file. `DB_FAST=0` puts the data on disk with fsync, `DB_KEEP=1` is what
`--keep` sets, `TEST_LOG_DIR` (default `var/quality/test-db`) holds the output and the JUnit log, and the ten slowest
tests are printed at the end. A test file that never touches the database should say `pest()->group('database-free')`,
otherwise on MySQL every test of it rebuilds the schema first. A test file with hundreds of cases is a long pole: split its dataset over files with `MatrixRows::shard` (see `AuthorizationMatrixShard1Test`). Rerun a failure with the printed
`--random-order-seed` instead of the whole suite. `scripts/check-affected.sh --base <ref> --dry-run` lists the checks
a diff needs.

There is no CLA or DCO in this repository. A pull request is the contribution
record. Do not invent a private legal contact.

## Code of conduct

See [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md).
