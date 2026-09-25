# P00.1 repository baseline

Observed: `2026-09-22T20:20:43Z`
HEAD: `f87659ffcadb869dc8770ea1045f39c535e3c05c`
Branch: `main` (not detached)
Upstream: `origin/main` at `00302acc3f5f19472789d2eaec13101b48d28e87`; this branch is ahead 2
Remote: `origin` `https://github.com/axiomasoft/chatom.git` (fetch and push)
Local tags: none (`git tag --list` count 0). Remote releases and registries were not queried.

Evidence classes used below: `declared`, `resolved locally`, `CI-configured`, `executed evidence`, `unsupported/unknown`.

## Commit identity

| Fact | Evidence | Class |
|:--|:--|:--|
| Execution HEAD | `git rev-parse HEAD` → `f87659ffcadb869dc8770ea1045f39c535e3c05c` | resolved locally |
| Audit commit cited by the original audit | `00302acc3f5f19472789d2eaec13101b48d28e87` | declared |
| `origin/main` | same SHA as the audit commit | resolved locally |
| Commits ahead of `origin/main` | `aa3d2f7` docs(plan): establish Chatom product foundation baseline; `f87659f` docs(plan): keep design receipt as generated state | resolved locally |
| Product tree vs audit commit | `git diff --name-only origin/main...HEAD -- packages clients composer.json composer.lock .github docs phpunit.xml phpstan.neon rector.php` is empty | resolved locally |

HEAD does not equal the audit commit. The two local commits add plan and audit documents only. Package, client, lockfile, CI, and docs bytes at HEAD match `00302acc3f5f19472789d2eaec13101b48d28e87`.

## Worktree drift excluded from this baseline

These paths are dirty and are not part of the frozen commit. They are not treated as product changes.

| Path | State | Disposition |
|:--|:--|:--|
| `.swissknife.json` | modified | unrelated owner work |
| `CLAUDE.md` | modified | unrelated owner work |
| `.ai/` | untracked | unrelated owner work |
| `AGENTS.md` | untracked | unrelated owner work |
| `scripts/` | untracked | unrelated owner work |
| `plans/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/journal.jsonl` | modified | plan bookkeeping for this run |
| `plans/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/phases/P00/P00.1.state.md` | modified | plan bookkeeping for this run |

## History and publication surface

| Fact | Command / result | Class |
|:--|:--|:--|
| Recent history | `f87659f` plan receipt; `aa3d2f7` plan baseline; `00302ac` ecosystem tooling; `2c45355` Laravel 13 constraints; `c02b563` coverage gate; `75bf660` Postgres CI repair | resolved locally |
| Annotated or lightweight tags | `git tag --list` empty | resolved locally |
| External installs or GitHub releases | not queried | unsupported/unknown |

C05 still holds: an empty local tag list is not proof that no consumer install exists. F14's clean-break versus migration choice stays with P00.3.

## Verification gates present at this commit

Suites were not executed in P00.1.

| Gate ID | Declaration | Command / job | What it covers | Class |
|:--|:--|:--|:--|:--|
| `composer.test` | `composer.json` script `test` | `vendor/bin/pest` | Unit + Feature + Arch via `phpunit.xml` | declared |
| `composer.test:unit` | script `test:unit` | `vendor/bin/pest --testsuite=Unit` | `tests/Unit` | declared |
| `composer.test:feature` | script `test:feature` | `vendor/bin/pest --testsuite=Feature` | `tests/Feature` | declared |
| `composer.test:arch` | script `test:arch` | `vendor/bin/pest --testsuite=Arch` | `tests/Arch` (`ArchTest.php`, `ContractsTest.php`, `ForumStructureTest.php`) | declared |
| `composer.test:types` | script `test:types` | `vendor/bin/pest --type-coverage --min=98` | type coverage floor 98 | declared |
| `composer.lint:check` | script `lint:check` | `vendor/bin/pint --test` | PHP style | declared |
| `composer.analyse` | script `analyse` | `vendor/bin/phpstan analyse --memory-limit=1G` | `phpstan.neon` level 6, paths `packages/{core,poll,forum,voice}/src` | declared |
| `composer.refactor:check` | script `refactor:check` | `vendor/bin/rector process --dry-run` | `rector.php` | declared |
| `composer.check` | script `check` | lint:check, analyse, refactor:check, test | local aggregate | declared |
| `composer.fix` | script `fix` | pint + rector process | mutates code; not a proof gate | declared |
| `phpunit.default-db` | `phpunit.xml` `<php>` | `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` | default test connection | declared |
| `phpunit.source` | `phpunit.xml` `<source>` | include `packages/core/src` only | coverage source is core, not companions | declared |
| `ci.lint` | `.github/workflows/ci.yml` job `lint` | PHP 8.4, `composer install`, `pint --test`, `phpstan analyse` | style + static analysis on the lockfile | CI-configured |
| `ci.test` | job `test` | matrix below, then `vendor/bin/pest` | full Pest suite on SQLite | CI-configured |
| `ci.coverage` | job `coverage` | PHP 8.4, pcov, `pest --coverage --min=90` | line floor 90; comment cites 96.4% when the gate was added | CI-configured |
| `ci.test-postgres` | job `test-postgres` | PHP 8.4, `postgres:16`, `DB_CONNECTION=pgsql`, `composer install`, `vendor/bin/pest` | one Postgres job | CI-configured |
| `doc.api-snapshot` | `docs/reference/api-snapshot.md` | no generator and no CI job in this inventory | document only; CH-302 stays with P02.4 | declared |
| `clients.*.test` | each workspace `package.json` `test` | `vitest run` (playground also `e2e`: Playwright) | no workflow runs them | declared |
| executed suite receipt | — | Pest, Vitest, Pint, PHPStan, Rector not run here | none | executed evidence: none |

`ci.test` resolution is not `composer install`. The job runs `composer require --no-update orchestra/testbench:${{ matrix.testbench }}` and then `composer update --prefer-dist --prefer-stable`. A job name is not the resolved Laravel version.

| CI axis | Configured values | Resolution |
|:--|:--|:--|
| PHP | `8.2`, `8.3`, `8.4` | `ci.test` only; lint, coverage, and Postgres pin `8.4` |
| Laravel constraint | `11.*`, `12.*`, `13.*` | include map: `11.*`→testbench `9.*`, `12.*`→`10.*`, `13.*`→`11.*` |
| Database for `ci.test` and `ci.coverage` | SQLite extensions `pdo_sqlite`, `sqlite3` | in-memory via Pest default |
| Database for `ci.test-postgres` | `postgres:16`, database `chatom_test` | lockfile install, not the Laravel matrix |
| MySQL | no job, no service, no `phpunit.xml` env | unsupported/unknown |
| Node | no job | unsupported/unknown as CI evidence |

`ci.test-postgres` display name is `PHP ${{ matrix.php }} · Laravel 12 (Postgres 16)`. Its install step is `composer install` of the shared lock. That label is not a resolved Laravel 12 receipt. N05 already recorded this; the lock row is in `package-support-matrix.md`.

Only workflow file: `.github/workflows/ci.yml`. Triggers: push to `main` and `feat/core-scaffold`, plus `pull_request`.
