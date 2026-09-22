# P00.1 package and support matrix

Observed: `2026-09-22T20:20:43Z`
HEAD: `f87659ffcadb869dc8770ea1045f39c535e3c05c`
Branch: `main` (not detached)
Upstream: `origin/main` at `00302acc3f5f19472789d2eaec13101b48d28e87`; this branch is ahead 2
Remote: `origin` `https://github.com/axiomasoft/chatom.git` (fetch and push)
Local tags: none (`git tag --list` count 0). Remote releases and registries were not queried.

Repository identity, dirty paths, and CI job commands are in `repository-baseline.md`. This file classifies packages and support claims. Suites were not executed.

Evidence classes: `declared`, `resolved locally`, `CI-configured`, `executed evidence`, `unsupported/unknown`.

## First-party packages

Tracked manifests were enumerated from `git ls-files`. `clients/node_modules` is not tracked (0 paths).

| ID | Manifest | Name | Kind | Depends on | Classification |
|:--|:--|:--|:--|:--|:--|
| `php-root` | `composer.json` | `axioma-studio/chatom-monorepo` | Composer `type: project` | path repo `packages/*`: `axioma-studio/chatom ^0.1`, `chatom/poll *`, `chatom/forum *`, `chatom/voice *` | dev monorepo root; not a publishable library |
| `php-core` | `packages/core/composer.json` | `axioma-studio/chatom` | library, MIT, provider `Chatom\ChatomServiceProvider` | `php ^8.2`, `illuminate/* ^11.0\|^12.0\|^13.0` | publishable core; no companion dependency |
| `php-forum` | `packages/forum/composer.json` | `chatom/forum` | library, MIT, provider `Chatom\Forum\ForumServiceProvider` | `axioma-studio/chatom *`, illuminate contracts/database/support | publishable companion; direction toward core |
| `php-poll` | `packages/poll/composer.json` | `chatom/poll` | library, MIT, provider `Chatom\Poll\PollServiceProvider` | `axioma-studio/chatom *`, illuminate contracts/database/support | publishable companion; direction toward core |
| `php-voice` | `packages/voice/composer.json` | `chatom/voice` | library, MIT, provider `Chatom\Voice\VoiceServiceProvider` | `axioma-studio/chatom *`, illuminate contracts/http/support, `symfony/process ^7.0` | publishable companion; direction toward core |
| `js-root` | `clients/package.json` | `@chatom/clients` | npm workspaces, `private: true`, `engines.node >=18` | workspaces listed below | private workspace root |
| `js-client` | `clients/client/package.json` | `@chatom/client` | `private` omitted, `0.0.0`, `engines.node >=18` | dev: tsup, typescript, vitest | publishable candidate; no PHP dependency |
| `js-vue` | `clients/vue/package.json` | `@chatom/vue` | `private` omitted, `0.0.0`, `engines.node >=18` | dev: `@chatom/client *` | publishable candidate; toward `js-client` |
| `js-poll` | `clients/poll/package.json` | `@chatom/poll` | `private` omitted, `0.0.0`, `engines.node >=18` | dev: `@chatom/client *`, `@chatom/vue *` | publishable candidate |
| `js-voice` | `clients/voice/package.json` | `@chatom/voice` | `private` omitted, `0.0.0`, `engines.node >=18` | dev: `@chatom/client *`, `@chatom/vue *` | publishable candidate |
| `js-forum` | `clients/forum/package.json` | `@chatom/forum` | `private` omitted, `0.0.0`, `engines.node >=18` | dev: `@chatom/client *`, `@chatom/poll *`, `@chatom/vue *` | publishable candidate |
| `js-react` | `clients/react/package.json` | `@chatom/react` | `private` omitted, `0.0.0`, `engines.node >=18` | dev: `@chatom/client *` | publishable candidate |
| `js-widget` | `clients/widget/package.json` | `@chatom/widget` | `private` omitted, `0.0.0`, `engines.node >=18` | runtime: `@chatom/client *`, `@chatom/vue *`, `vue ^3.5.0` | publishable candidate |
| `js-playground` | `clients/playground/package.json` | `playground` | `private: true`, `0.0.0`, no `engines` | runtime: client, forum, poll, voice, vue | private demo; Playwright `e2e` script |

Four PHP libraries plus the monorepo root, and eight client workspaces plus the private workspace root. No second first-party Composer or npm manifest is tracked outside this table. Path-repository versions in the root manifest pin each PHP package at `0.1.0`.

Dependency direction matches F11 at the manifest layer: companions require core; core does not require forum, poll, or voice. Clients do not declare a PHP package. This is not an architecture-test receipt. `tests/Arch/*` exists and was not run.

## Lockfile resolution

`composer show --locked` was read for the three framework packages. Host PHP is `8.4.1`. That host version is not a support combination.

| Package | Locked version | Locked PHP requirement | Class |
|:--|:--|:--|:--|
| `axioma-studio/chatom`, `chatom/forum`, `chatom/poll`, `chatom/voice` | `0.1.0` (path) | `^8.2` | resolved locally |
| `laravel/framework` | `v13.32.0` | `^8.3` | resolved locally |
| `orchestra/testbench` | `v11.2.0` | `^8.3`; requires `laravel/framework ^13.23.0` | resolved locally |
| `pestphp/pest` | `v4.7.8` | `^8.3.0` | resolved locally |
| `phpunit/phpunit` | `12.5.33` | `>=8.3` | resolved locally |
| `clients/package-lock.json` | lockfileVersion 3; workspace entries for all eight clients | root `engines.node >=18` | resolved locally |

`composer.lock` content-hash prefix `e8a6ef063519f9e0`. One lockfile is one resolution. It does not prove the Laravel 11 or 12 CI cells.

## Support rows

PHP 8.2 stays the declared library floor (D03). Pest 4 incompatibility is matrix drift, not a change to that floor.

| ID | Declaration | Command / job | Database | Resolution | Observed | Confidence |
|:--|:--|:--|:--|:--|:--|:--|
| `php-8.2` | all four libraries and `php-root` require `php: ^8.2`; `ci.test` lists `8.2` | `ci.test` | SQLite | `composer update` after testbench pin | locked Pest `v4.7.8` and locked framework `v13.32.0` require PHP `^8.3`; no suite run | declared + CI-configured; cell incompatible with the current lock; executed evidence: none |
| `php-8.3` | inside `^8.2`; `ci.test` lists `8.3` | `ci.test` | SQLite | `composer update` after testbench pin | not the single locked resolution (lock pulled PHP `^8.3` packages, host is 8.4.1) | declared + CI-configured; executed evidence: none |
| `php-8.4` | inside `^8.2`; lint, coverage, Postgres, and `ci.test` | `ci.lint`, `ci.coverage`, `ci.test-postgres`, `ci.test` | SQLite or Postgres 16 | `composer install` except `ci.test` | host CLI `8.4.1`; suites not run | declared + CI-configured + host observed; executed evidence: none |
| `laravel-11` | illuminate `^11.0` on core; CI `laravel: 11.*` with testbench `9.*` | `ci.test` | SQLite | `composer update --prefer-stable` | lock is framework `v13.32.0`, not 11 | declared + CI-configured; executed evidence: none |
| `laravel-12` | illuminate `^12.0`; CI `laravel: 12.*` with testbench `10.*`; Postgres job **name** says Laravel 12 | `ci.test`; name only on `ci.test-postgres` | SQLite for `ci.test`; Postgres for the named job | matrix uses `composer update`; Postgres job uses `composer install` | lock is `v13.32.0`; Postgres label is not a Laravel 12 resolution | declared + CI-configured for the matrix cell; Postgres label is not evidence; executed evidence: none |
| `laravel-13` | illuminate `^13.0`; CI `laravel: 13.*` with testbench `11.*` | `ci.test`; also the lock used by lint, coverage, Postgres | SQLite or Postgres 16 | lockfile `v13.32.0` / testbench `v11.2.0` | `composer show --locked laravel/framework` and `orchestra/testbench` | resolved locally + CI-configured; executed evidence: none |
| `db-sqlite` | `phpunit.xml` default `sqlite` / `:memory:`; CI extensions `pdo_sqlite`, `sqlite3` | `ci.test`, `ci.coverage`, default Pest | SQLite | in-memory | extensions and env declared; not run | declared + CI-configured; executed evidence: none |
| `db-postgresql` | `ci.test-postgres` service `postgres:16`, db `chatom_test`, `DB_CONNECTION=pgsql` | `vendor/bin/pest` after `composer install` | PostgreSQL 16 | lockfile (framework 13), PHP 8.4 only | job exists (C01); success of a run was not observed | CI-configured; executed evidence: none |
| `db-mysql` | no manifest requirement, no CI service, no `phpunit.xml` env | none | MySQL | none | PHP comments mention portable SQL; C04 and D03 do not make that a support promise | unsupported/unknown |
| `node-18-plus` | `engines.node >=18` on `js-root` and seven publishable clients; playground omits `engines` | workspace scripts `test` / `typecheck` / `build`; no CI job | n/a | `clients/package-lock.json` lockfileVersion 3 | host `node v24.5.0`; npm tests not run | declared + lockfile present; CI and executed evidence: none |

A dependency constraint or a CI label is not a test receipt. No support row above is `executed evidence`.

## Composer scripts and CI jobs

Every root Composer script and every CI job is mapped. Client scripts are declared and have no CI job.

| ID | Where | Invoked by CI? |
|:--|:--|:--|
| `test` | `vendor/bin/pest` | no; CI calls `vendor/bin/pest` directly |
| `test:unit` | Pest `--testsuite=Unit` | no |
| `test:feature` | Pest `--testsuite=Feature` | no |
| `test:arch` | Pest `--testsuite=Arch` | no; full `pest` in CI includes the suite if PHPUnit loads it |
| `test:types` | Pest type coverage `--min=98` | no |
| `lint` | `vendor/bin/pint` (writes) | no |
| `lint:check` | `vendor/bin/pint --test` | no; `ci.lint` runs the same binary directly |
| `analyse` | PHPStan | no; `ci.lint` runs PHPStan directly |
| `refactor` | Rector process (writes) | no |
| `refactor:check` | Rector `--dry-run` | no |
| `check` | lint:check + analyse + refactor:check + test | no |
| `fix` | pint + rector | no |
| `ci.lint` | PHP 8.4, lockfile install, Pint, PHPStan | yes |
| `ci.test` | PHP 8.2/8.3/8.4 × Laravel 11/12/13, SQLite, full Pest | yes |
| `ci.coverage` | PHP 8.4, SQLite, Pest `--coverage --min=90` | yes |
| `ci.test-postgres` | PHP 8.4, Postgres 16, lockfile install, full Pest | yes |
| `clients` `build` / `test` / `typecheck` | npm workspace scripts | no CI job |
| `js-playground` `e2e` | Playwright | no CI job |

## Second enumeration

Tracked first-party manifests at HEAD, listed again independently of the table above:

`composer.json`; `packages/core/composer.json`; `packages/forum/composer.json`; `packages/poll/composer.json`; `packages/voice/composer.json`; `clients/package.json`; `clients/client/package.json`; `clients/forum/package.json`; `clients/vue/package.json`; `clients/poll/package.json`; `clients/voice/package.json`; `clients/react/package.json`; `clients/widget/package.json`; `clients/playground/package.json`.

That is five Composer manifests (root + four libraries) and nine npm manifests (private root + eight workspaces). No unmatched tracked `composer.json` or `clients/*/package.json` remains.
