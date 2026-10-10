# Contributing

## Prerequisites

PHP 8.4, Composer 2, Node 22 or newer and pnpm 9.

## Setup

```bash
composer install
pnpm install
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

Database suites: `scripts/test-db.sh <pgsql|mysql> [pest arguments]` starts one engine and runs Pest in
parallel (`DB_PARALLEL`, default 4). Rerun a failure with the printed `--random-order-seed` instead of the whole
suite. `scripts/check-affected.sh --base <ref> --dry-run` lists the checks a diff needs.

There is no CLA or DCO in this repository. A pull request is the contribution
record. Do not invent a private legal contact.

## Code of conduct

See [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md).
