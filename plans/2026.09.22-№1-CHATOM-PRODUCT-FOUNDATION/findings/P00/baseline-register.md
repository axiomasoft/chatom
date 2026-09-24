# P00.5 baseline register

Index only. Narrative stays in the owning finding. Later items cite a `B-*` row and may
supersede it only with newer dated evidence and an explicit delta. Chat history is not a source.

| Binding | Value |
|:--|:--|
| Product baseline HEAD | `f87659ffcadb869dc8770ea1045f39c535e3c05c` (`findings/P00/repository-baseline.md`) |
| Audit commit | `00302acc3f5f19472789d2eaec13101b48d28e87` |
| P00.3 observation HEAD | `7f4c6b1213c1f4b02802bd6a4e92ca0bf693fc0c` |
| Compatibility mode | `migration/deprecation` (`findings/P00/compatibility-mode.md`) |
| Library PHP floor | `^8.2` (D03; Pest 4 lock drift is N05, not a floor change) |
| P00.1 observed | `2026-09-22T20:20:43Z` |
| P00.2 observed | `2026-09-22T20:30:43Z` |
| P00.3 closed | `2026-09-23T03:49:22Z` journal `closed-green` run `fab614c08f2518cdf9…` |
| P00.4 closed | `2026-09-23T04:42:59Z` journal `closed-green` run `9550289b8a01abfdc5…` |
| This index | `2026-09-23` P00.5 |

## Supersession

1. Owning detailed row wins over this index if they diverge; fix the index, do not silently
   rewrite the source.
2. A later phase replaces a `B-*` conclusion only by naming the row, the new evidence path,
   and the delta. Unknown external adoption stays unknown until P00.3 reopen conditions hold.
3. Static inspection is not a runtime receipt. No P00 row is `confirmed-runtime`.

## Must not infer

- **C01:** `.github/workflows/ci.yml` already has `test-postgres` (PostgreSQL 16). CH-303 and N05
  must not be implemented as “create PostgreSQL CI”. Job existence is not a green concurrency run.
- **C05:** Empty local tags, empty `git ls-remote --tags`, Packagist/npm not-found, and GitHub 404/401
  are not proof of zero consumers. Mode stays `migration/deprecation`. `zero-legacy` is closed.
- **C06:** Dedicated tables and shared-table tenancy are different contracts. Missing `where(panel)`
  is not leakage proof. Next proof owner **P03.3** (named connection).
- **C07:** Request/job `scoped` binding is not nested-send isolation. Next proof owner **P03.2**.
- **C08:** One committed domain transition is not one network delivery. Next proof owners **P06.1–P06.2**
  (no duplicate delivery intent + documented retry/dedup).
- Registry not-found ≠ no installs. Historical archive “Done” is not P00 evidence.

## P00 terminal state (journal)

| Item | State file | Journal result | Validation carrier (abbrev.) |
|:--|:--|:--|:--|
| P00.1 | `phases/P00/P00.1.state.md` 🟢 Done | `closed-green` `2026-09-22T20:25:37Z` | repository/package/support freeze at `f87659f`; Pest 4/PHP 8.2 kept as matrix drift |
| P00.2 | `phases/P00/P00.2.state.md` 🟢 Done | `closed-green` `2026-09-22T20:33:47Z` | SemVer categories inventoried; N06/archived freeze row-level; no runtime marked verified from source |
| P00.3 | `phases/P00/P00.3.state.md` 🟢 Done | `closed-green` `2026-09-23T03:49:22Z` | official-source observation or access failure per identity; mode exactly `migration/deprecation`; empty registry ≠ no users |
| P00.4 | `phases/P00/P00.4.state.md` 🟢 Done | `closed-green` `2026-09-23T04:42:59Z` | 32 CH + 25 A + 11 N + 8 C; no `confirmed-runtime`; C01/C05 guards; C06→P03.3, C07→P03.2, C08→P06.1–P06.2 |
| P00.5 | this file + `downstream-inputs.md` | `closed-green` this item | reachability census in this file and `downstream-inputs.md` |

## Product areas (promised / implemented / checked / consumed)

| Area | Promised | Implemented | Checked | Consumed | Confidence |
|:--|:--|:--|:--|:--|:--|
| PHP core (`php-core`) | Composer library public contracts | source under `packages/core` | Arch tests exist, not executed here | in-repo companions; external unknown | source only |
| PHP companions | optional packages toward core | forum/poll/voice source | poll/voice have no HTTP routes | path repo only | source only |
| TS clients | npm 0.0.0 publishable candidates | `clients/*` source | lockfile; no CI job | playground; react unused in-repo | source only |
| REST + events + migrations | SemVer classes in policy | routes/events/migrations present | no golden snapshot; CI not run | unknown external | source only |
| Support matrix | PHP ^8.2, Laravel 11–13, SQLite + Postgres 16 | lock is Laravel 13 / Pest 4 / PHP ^8.3 | CI-configured; no executed suite | n/a | no executed evidence |
| Compatibility | SemVer + deprecation window | no `UPGRADING.md`; snapshot gate absent | P00.3 registry/GitHub observations | private consumers unknown | `migration/deprecation` |
| Compact core (D01) | `docs/architecture/core-boundary.md` | webhooks/attachments/presence/search still in core | source inspection | n/a | docs-ahead (C03/N06) |

## Contradiction scan (P00.1–P00.4)

P00.4 scan remains authoritative for CH/A/N/C wording. Cross-artifact rows:

| Topic | Carriers | Precedence | Residual |
|:--|:--|:--|:--|
| PostgreSQL CI | CH-303, C01, N05, `db-postgresql` | C01: job exists; CH-303 = concurrency; N05 = matrix drift | runtime races unproved |
| Zero consumers | tags, C05, P00.3 | C05 + `migration/deprecation` | private use unknown; not phase-blocking |
| PHP floor vs lock | D03, `php-8.2`, PD-PHP-FLOOR, N05 | D03: floor stays ^8.2; lock drift is N05 | P02.1 actual support rows |
| Postgres job label vs lock | PD-POSTGRES-LABEL, `laravel-12` | lock Laravel 13; label is not resolution | P02.1 |
| MySQL | C04, `db-mysql` | unsupported/unknown | no support row until evidenced |
| Snapshot gate | PD-SNAPSHOT, C02, PS-SNAPSHOT, CH-302 | spec exists; generator/CI absent | P02.4 |
| Core split | PD-CORE-SPLIT, C03, N06 | docs-ahead | P09/P01 D01 |
| Facade vs policy | PD-FACADE-LIST, PS-SERVICES | docs and facade disagree | P07/P09 surface classification |
| Lockstep versions | PD-LOCKSTEP | manifests use `*` not `self.version` | P09 |
| json vs jsonb | N09, CH-208 | documentation-drift | P08.1 |
| Panel leak / ambient / exactly-once | C06, C07, C08 | corrections retained | P03.2, P03.3, P06.1–P06.2 |

Unresolved contradictions: none. Residual unknowns are listed in `downstream-inputs.md`.

## B-PKG — first-party packages

Owning detail: `findings/P00/package-support-matrix.md`. Entrypoints: `findings/P00/public-surface-inventory.md`.

| ID | Package | Promised | Implemented | Checked | Consumed | Confidence | Detail |
|:--|:--|:--|:--|:--|:--|:--|:--|
| `B-PKG-php-root` | `php-root` | dev monorepo | present | not executed | n/a | source only | matrix `php-root` |
| `B-PKG-php-core` | `php-core` | declared library | source present | not executed | in-repo path repo; external unknown | source only | matrix `php-core` |
| `B-PKG-php-forum` | `php-forum` | declared library | source present | not executed | in-repo path repo; external unknown | source only | matrix `php-forum` |
| `B-PKG-php-poll` | `php-poll` | declared library | source present | not executed | in-repo path repo; external unknown | source only | matrix `php-poll` |
| `B-PKG-php-voice` | `php-voice` | declared library | source present | not executed | in-repo path repo; external unknown | source only | matrix `php-voice` |
| `B-PKG-js-root` | `js-root` | private workspace | present | not executed | n/a | source only | matrix `js-root` |
| `B-PKG-js-client` | `js-client` | publishable candidate 0.0.0 | source present | lockfile only; no CI | in-repo except react/widget isolated | source only | matrix `js-client` |
| `B-PKG-js-vue` | `js-vue` | publishable candidate 0.0.0 | source present | lockfile only; no CI | in-repo except react/widget isolated | source only | matrix `js-vue` |
| `B-PKG-js-poll` | `js-poll` | publishable candidate 0.0.0 | source present | lockfile only; no CI | in-repo except react/widget isolated | source only | matrix `js-poll` |
| `B-PKG-js-voice` | `js-voice` | publishable candidate 0.0.0 | source present | lockfile only; no CI | in-repo except react/widget isolated | source only | matrix `js-voice` |
| `B-PKG-js-forum` | `js-forum` | publishable candidate 0.0.0 | source present | lockfile only; no CI | in-repo except react/widget isolated | source only | matrix `js-forum` |
| `B-PKG-js-react` | `js-react` | publishable candidate 0.0.0 | source present | lockfile only; no CI | no in-repo workspace depend; external unknown | source only | matrix `js-react` |
| `B-PKG-js-widget` | `js-widget` | publishable candidate 0.0.0 | source present | lockfile only; no CI | no workspace depend; exports point at dist/ | source only | matrix `js-widget` |
| `B-PKG-js-playground` | `js-playground` | private workspace | present | not executed | internal demo | source only | matrix `js-playground` |

## B-SURFACE — public surfaces, entrypoints, freeze, drift

Owning detail: `findings/P00/public-surface-inventory.md` and `findings/P00/promise-drift.md`.

| ID | Inventory | Promised (class) | Checked | Consumed | Confidence | Detail |
|:--|:--|:--|:--|:--|:--|:--|
| `B-SURFACE-PS-CONTRACTS` | `PS-CONTRACTS` | Contracts `Chatom\Contracts\**` | `tests/Arch/ContractsTest.php` asserts the namespace is interfaces. No signature snapshot | Internal companions require `axioma-studio/chatom`. External use unknown | source only | inventory `PS-CONTRACTS` |
| `B-SURFACE-PS-FACADE` | `PS-FACADE` | Facade `Chatom\Facades\Chatom` | No `@api` markers in `packages/**/*.php` (`rg` empty). Snapshot test absent | Docs and companions. External use unknown | source only | inventory `PS-FACADE` |
| `B-SURFACE-PS-SERVICES` | `PS-SERVICES` | Facade-backed services | No `@api` marker found | See `PD-FACADE-LIST` | source only | inventory `PS-SERVICES` |
| `B-SURFACE-PS-CORE-CLASSES` | `PS-CORE-CLASSES` | Named extension classes | No machine list of “listed methods” beyond docs | Internal | source only | inventory `PS-CORE-CLASSES` |
| `B-SURFACE-PS-EVENTS` | `PS-EVENTS` | `Chatom\Events\**` | No golden snapshot | Broadcast subscriber `BroadcastDomainEvents` | source only | inventory `PS-EVENTS` |
| `B-SURFACE-PS-EVENT-KEYS` | `PS-EVENT-KEYS` | Event registry keys | No registry snapshot file | Internal outbox | source only | inventory `PS-EVENT-KEYS` |
| `B-SURFACE-PS-ENVELOPE` | `PS-ENVELOPE` | Event envelope | No envelope snapshot | Wire consumers unknown | source only | inventory `PS-ENVELOPE` |
| `B-SURFACE-PS-CONFIG` | `PS-CONFIG` | Config keys, defaults, env, panel overrides | No config-surface snapshot | Published file is the consumer edit point. External publishes unknown | source only | inventory `PS-CONFIG` |
| `B-SURFACE-PS-ROUTES-CORE` | `PS-ROUTES-CORE` | REST routes | CI runs Pest, which may hit HTTP tests. This item did not run them | Internal tests only if present; not executed | source only | inventory `PS-ROUTES-CORE` |
| `B-SURFACE-PS-ROUTES-FORUM` | `PS-ROUTES-FORUM` | REST routes | Same | Same | source only | inventory `PS-ROUTES-FORUM` |
| `B-SURFACE-PS-ROUTES-POLL` | `PS-ROUTES-POLL` | REST routes | Search evidence: no route file | PHP extension, not an HTTP package in this tree | none | inventory `PS-ROUTES-POLL` |
| `B-SURFACE-PS-ROUTES-VOICE` | `PS-ROUTES-VOICE` | REST routes | Search evidence: no route file | PHP extension, not an HTTP package in this tree | none | inventory `PS-ROUTES-VOICE` |
| `B-SURFACE-PS-CURSOR` | `PS-CURSOR` | Response envelope and cursor | No envelope snapshot | Unknown external | source only | inventory `PS-CURSOR` |
| `B-SURFACE-PS-ERRORS` | `PS-ERRORS` | Error codes | No error-registry snapshot | Unknown external | source only | inventory `PS-ERRORS` |
| `B-SURFACE-PS-MIGRATIONS` | `PS-MIGRATIONS` | Published migrations and tables | Publish tag `chatom-migrations` copies core migrations. Not applied in this item | Consumer schemas unknown | source only | inventory `PS-MIGRATIONS` |
| `B-SURFACE-PS-STUBS` | `PS-STUBS` | Generator stubs | Commands `chatom:make-panel` and `chatom:make-extension` register the generators. Not run | Consumer apps unknown | source only | inventory `PS-STUBS` |
| `B-SURFACE-PS-PUBLISH` | `PS-PUBLISH` | Publish tags | Declared in `ChatomServiceProvider::boot`. Not executed | Unknown | source only | inventory `PS-PUBLISH` |
| `B-SURFACE-PS-COMMANDS` | `PS-COMMANDS` | Artisan commands | Registered from service providers. Not executed | Unknown | source only | inventory `PS-COMMANDS` |
| `B-SURFACE-PS-ENUMS` | `PS-ENUMS` | Enums and openness | `ContractsTest` only checks the `Chatom\Enums` namespace. Openness is not machine-checked | Unknown | source only | inventory `PS-ENUMS` |
| `B-SURFACE-PS-EXTENSIONS` | `PS-EXTENSIONS` | Driver axes and pipeline positions | Arch tests do not assert pipe order | Forum/poll/voice are the in-repo companions | source only | inventory `PS-EXTENSIONS` |
| `B-SURFACE-PS-EXCEPTIONS` | `PS-EXCEPTIONS` | `Chatom\Exceptions\**` | Arch test: domain exceptions extend the base | Unknown external catch sites | source only | inventory `PS-EXCEPTIONS` |
| `B-SURFACE-PS-MIDDLEWARE` | `PS-MIDDLEWARE` | `chatom.user` / `ResolveChatomUser` | No snapshot section | HTTP stack | source only | inventory `PS-MIDDLEWARE` |
| `B-SURFACE-PS-DTOS` | `PS-DTOS` | Public DTOs | No DTO snapshot | Unknown | source only | inventory `PS-DTOS` |
| `B-SURFACE-PS-MODELS` | `PS-MODELS` | Eloquent models and map keys | No map snapshot | Panel stubs generate consumer models | source only | inventory `PS-MODELS` |
| `B-SURFACE-PS-IDENTITY` | `PS-IDENTITY` | Package identity | ^12\ | ^13` | Lock resolves framework 13 / Pest 4 on PHP `^8.3`. Floor not changed here | inventory `PS-IDENTITY` |
| `B-SURFACE-PS-TEST-SURFACE` | `PS-TEST-SURFACE` | Null/fake test doubles | Present as source. Not executed | Test suite | source only | inventory `PS-TEST-SURFACE` |
| `B-SURFACE-PS-DEPRECATION` | `PS-DEPRECATION` | Deprecation window | Search: `ls UPGRADING.md` fails | n/a | none for a live deprecation window | inventory `PS-DEPRECATION` |
| `B-SURFACE-PS-SNAPSHOT` | `PS-SNAPSHOT` | Mechanical snapshot of the classes above | Search of `git ls-files` and `composer.json`. N06 disposition: the document describes a gate that is not in the tree | The doc is the only carrier | check-missing | inventory `PS-SNAPSHOT` |
| `B-SURFACE-EP-php-core` | `EP-php-core` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-php-core` |
| `B-SURFACE-EP-php-forum` | `EP-php-forum` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-php-forum` |
| `B-SURFACE-EP-php-poll` | `EP-php-poll` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-php-poll` |
| `B-SURFACE-EP-php-voice` | `EP-php-voice` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-php-voice` |
| `B-SURFACE-EP-js-client` | `EP-js-client` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-js-client` |
| `B-SURFACE-EP-js-vue` | `EP-js-vue` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-js-vue` |
| `B-SURFACE-EP-js-poll` | `EP-js-poll` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-js-poll` |
| `B-SURFACE-EP-js-voice` | `EP-js-voice` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-js-voice` |
| `B-SURFACE-EP-js-forum` | `EP-js-forum` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-js-forum` |
| `B-SURFACE-EP-js-react` | `EP-js-react` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-js-react` |
| `B-SURFACE-EP-js-widget` | `EP-js-widget` | publishable entrypoint | not executed | in-repo or unknown; see inventory | source only | inventory `EP-js-widget` |
| `B-SURFACE-FZ-Q1` | `FZ-Q1` | archived API-freeze answer | historical, not current contract | n/a | archive | inventory `FZ-Q1` |
| `B-SURFACE-FZ-Q2` | `FZ-Q2` | archived API-freeze answer | historical, not current contract | n/a | archive | inventory `FZ-Q2` |
| `B-SURFACE-FZ-Q3` | `FZ-Q3` | archived API-freeze answer | historical, not current contract | n/a | archive | inventory `FZ-Q3` |
| `B-SURFACE-FZ-Q4` | `FZ-Q4` | archived API-freeze answer | historical, not current contract | n/a | archive | inventory `FZ-Q4` |
| `B-SURFACE-PD-SNAPSHOT` | `PD-SNAPSHOT` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-SNAPSHOT` |
| `B-SURFACE-PD-API-MARKERS` | `PD-API-MARKERS` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-API-MARKERS` |
| `B-SURFACE-PD-UPGRADING` | `PD-UPGRADING` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-UPGRADING` |
| `B-SURFACE-PD-FACADE-LIST` | `PD-FACADE-LIST` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-FACADE-LIST` |
| `B-SURFACE-PD-CORE-SPLIT` | `PD-CORE-SPLIT` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-CORE-SPLIT` |
| `B-SURFACE-PD-LOCKSTEP` | `PD-LOCKSTEP` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-LOCKSTEP` |
| `B-SURFACE-PD-PHP-FLOOR` | `PD-PHP-FLOOR` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-PHP-FLOOR` |
| `B-SURFACE-PD-POSTGRES-LABEL` | `PD-POSTGRES-LABEL` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-POSTGRES-LABEL` |
| `B-SURFACE-PD-TS-FREEZE` | `PD-TS-FREEZE` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-TS-FREEZE` |
| `B-SURFACE-PD-REACT-CONSUMER` | `PD-REACT-CONSUMER` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-REACT-CONSUMER` |
| `B-SURFACE-PD-WIDGET-DIST` | `PD-WIDGET-DIST` | promise vs tree | source search | n/a | see drift row | `promise-drift.md` `PD-WIDGET-DIST` |

## B-SUPPORT — versions, DBs, scripts, CI

Owning detail: `findings/P00/package-support-matrix.md`. No row is executed evidence.

| ID | Support row | Declaration / job | Observed | Confidence | Detail |
|:--|:--|:--|:--|:--|:--|
| `B-SUPPORT-php-8.2` | `php-8.2` | `ci.test` | locked Pest `v4.7.8` and locked framework `v13.32.0` require PHP `^8.3 | declared + CI-configured; cell incompatible with the current lock; executed evid | matrix `php-8.2` |
| `B-SUPPORT-php-8.3` | `php-8.3` | `ci.test` | not the single locked resolution (lock pulled PHP `^8.3` packages, hos | declared + CI-configured; executed evidence: none | matrix `php-8.3` |
| `B-SUPPORT-php-8.4` | `php-8.4` | `ci.lint`, `ci.coverage`, `ci.test-postgres`, `ci. | host CLI `8.4.1`; suites not run | declared + CI-configured + host observed; executed evidence: none | matrix `php-8.4` |
| `B-SUPPORT-laravel-11` | `laravel-11` | `ci.test` | lock is framework `v13.32.0`, not 11 | declared + CI-configured; executed evidence: none | matrix `laravel-11` |
| `B-SUPPORT-laravel-12` | `laravel-12` | `ci.test`; name only on `ci.test-postgres` | lock is `v13.32.0`; Postgres label is not a Laravel 12 resolution | declared + CI-configured for the matrix cell; Postgres label is not evidence; ex | matrix `laravel-12` |
| `B-SUPPORT-laravel-13` | `laravel-13` | `ci.test`; also the lock used by lint, coverage, P | `composer show --locked laravel/framework` and `orchestra/testbench` | resolved locally + CI-configured; executed evidence: none | matrix `laravel-13` |
| `B-SUPPORT-db-sqlite` | `db-sqlite` | `ci.test`, `ci.coverage`, default Pest | extensions and env declared; not run | declared + CI-configured; executed evidence: none | matrix `db-sqlite` |
| `B-SUPPORT-db-postgresql` | `db-postgresql` | `vendor/bin/pest` after `composer install` | job exists (C01); success of a run was not observed | CI-configured; executed evidence: none | matrix `db-postgresql` |
| `B-SUPPORT-db-mysql` | `db-mysql` | none | PHP comments mention portable SQL; C04 and D03 do not make that a supp | unsupported/unknown | matrix `db-mysql` |
| `B-SUPPORT-node-18-plus` | `node-18-plus` | workspace scripts `test` / `typecheck` / `build`;  | host `node v24.5.0`; npm tests not run | declared + lockfile present; CI and executed evidence: none | matrix `node-18-plus` |
| `B-SUPPORT-lock-laravel-framework` | `laravel/framework` | resolved locally | see lockfile table | resolved locally; not a matrix cell proof | matrix lock section |
| `B-SUPPORT-lock-orchestra-testbench` | `orchestra/testbench` | resolved locally | see lockfile table | resolved locally; not a matrix cell proof | matrix lock section |
| `B-SUPPORT-lock-pestphp-pest` | `pestphp/pest` | resolved locally | see lockfile table | resolved locally; not a matrix cell proof | matrix lock section |
| `B-SUPPORT-lock-phpunit-phpunit` | `phpunit/phpunit` | resolved locally | see lockfile table | resolved locally; not a matrix cell proof | matrix lock section |
| `B-SUPPORT-lock-clients-package-lock-json` | `clients/package-lock.json` | resolved locally | see lockfile table | resolved locally; not a matrix cell proof | matrix lock section |
| `B-SUPPORT-test` | `test` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-test-unit` | `test:unit` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-test-feature` | `test:feature` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-test-arch` | `test:arch` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-test-types` | `test:types` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-lint` | `lint` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-lint-check` | `lint:check` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-analyse` | `analyse` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-refactor` | `refactor` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-refactor-check` | `refactor:check` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-check` | `check` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-fix` | `fix` | Composer/CI | CI invokes: no | declared | matrix scripts |
| `B-SUPPORT-ci.lint` | `ci.lint` | Composer/CI | CI invokes: yes | declared | matrix scripts |
| `B-SUPPORT-ci.test` | `ci.test` | Composer/CI | CI invokes: yes | declared | matrix scripts |
| `B-SUPPORT-ci.coverage` | `ci.coverage` | Composer/CI | CI invokes: yes | declared | matrix scripts |
| `B-SUPPORT-ci.test-postgres` | `ci.test-postgres` | Composer/CI | CI invokes: yes | declared | matrix scripts |
| `B-SUPPORT-clients-scripts` | clients `build`/`test`/`typecheck`/`e2e` | npm workspace | no CI job | declared | matrix scripts |

## B-FINDING — obligations and F/UX reachability

Owning detail: `findings/P00/obligation-register.md` and `findings/P00/finding-verdicts.md`.
Every CH/A/N/C ID below is the register row. Status is not copied beyond the pointer.

| ID | Obligation | Status | Primary owner | Next proof | Detail |
|:--|:--|:--|:--|:--|:--|
| `B-FINDING-CH-001` | CH-001 | confirmed-static | P03 | see register | `obligation-register.md` `CH-001` |
| `B-FINDING-CH-002` | CH-002 | hypothesis | P04 | see register | `obligation-register.md` `CH-002` |
| `B-FINDING-CH-003` | CH-003 | hypothesis | P04 | see register | `obligation-register.md` `CH-003` |
| `B-FINDING-CH-004` | CH-004 | hypothesis | P03 | see register | `obligation-register.md` `CH-004` |
| `B-FINDING-CH-005` | CH-005 | hypothesis | P03 | see register | `obligation-register.md` `CH-005` |
| `B-FINDING-CH-006` | CH-006 | hypothesis | P03 | see register | `obligation-register.md` `CH-006` |
| `B-FINDING-CH-007` | CH-007 | hypothesis | P05 | see register | `obligation-register.md` `CH-007` |
| `B-FINDING-CH-008` | CH-008 | confirmed-static | P05 | see register | `obligation-register.md` `CH-008` |
| `B-FINDING-CH-101` | CH-101 | hypothesis | P07 | see register | `obligation-register.md` `CH-101` |
| `B-FINDING-CH-102` | CH-102 | hypothesis | P07 | see register | `obligation-register.md` `CH-102` |
| `B-FINDING-CH-103` | CH-103 | hypothesis | P07 | see register | `obligation-register.md` `CH-103` |
| `B-FINDING-CH-104` | CH-104 | hypothesis | P07 | see register | `obligation-register.md` `CH-104` |
| `B-FINDING-CH-105` | CH-105 | hypothesis | P07 | see register | `obligation-register.md` `CH-105` |
| `B-FINDING-CH-106` | CH-106 | hypothesis | P06 | see register | `obligation-register.md` `CH-106` |
| `B-FINDING-CH-107` | CH-107 | hypothesis | P10 | see register | `obligation-register.md` `CH-107` |
| `B-FINDING-CH-108` | CH-108 | hypothesis | P05 | see register | `obligation-register.md` `CH-108` |
| `B-FINDING-CH-201` | CH-201 | hypothesis | P01.2 | see register | `obligation-register.md` `CH-201` |
| `B-FINDING-CH-202` | CH-202 | accepted-decision | P09 | see register | `obligation-register.md` `CH-202` |
| `B-FINDING-CH-203` | CH-203 | hypothesis | P08 | see register | `obligation-register.md` `CH-203` |
| `B-FINDING-CH-204` | CH-204 | hypothesis | P08 | see register | `obligation-register.md` `CH-204` |
| `B-FINDING-CH-205` | CH-205 | hypothesis | P03 | see register | `obligation-register.md` `CH-205` |
| `B-FINDING-CH-206` | CH-206 | hypothesis | P03 | see register | `obligation-register.md` `CH-206` |
| `B-FINDING-CH-207` | CH-207 | hypothesis | P09 | see register | `obligation-register.md` `CH-207` |
| `B-FINDING-CH-208` | CH-208 | documentation-drift | P08 | see register | `obligation-register.md` `CH-208` |
| `B-FINDING-CH-301` | CH-301 | hypothesis | P10 | see register | `obligation-register.md` `CH-301` |
| `B-FINDING-CH-302` | CH-302 | documentation-drift | P02.4 | see register | `obligation-register.md` `CH-302` |
| `B-FINDING-CH-303` | CH-303 | hypothesis | P02.2/P02.3 | see register | `obligation-register.md` `CH-303` |
| `B-FINDING-CH-304` | CH-304 | hypothesis | P09 | see register | `obligation-register.md` `CH-304` |
| `B-FINDING-CH-305` | CH-305 | hypothesis | P10 | see register | `obligation-register.md` `CH-305` |
| `B-FINDING-CH-306` | CH-306 | hypothesis | P10 | see register | `obligation-register.md` `CH-306` |
| `B-FINDING-CH-307` | CH-307 | improvement | P09 | see register | `obligation-register.md` `CH-307` |
| `B-FINDING-CH-308` | CH-308 | hypothesis | P11.4 | see register | `obligation-register.md` `CH-308` |
| `B-FINDING-A01` | A01 | improvement | P09 | see register | `obligation-register.md` `A01` |
| `B-FINDING-A02` | A02 | hypothesis | P09 | see register | `obligation-register.md` `A02` |
| `B-FINDING-A03` | A03 | hypothesis | P07 | see register | `obligation-register.md` `A03` |
| `B-FINDING-A04` | A04 | hypothesis | P04 | see register | `obligation-register.md` `A04` |
| `B-FINDING-A05` | A05 | hypothesis | P06 | see register | `obligation-register.md` `A05` |
| `B-FINDING-A06` | A06 | improvement | P10 | see register | `obligation-register.md` `A06` |
| `B-FINDING-A07` | A07 | improvement | P06 | see register | `obligation-register.md` `A07` |
| `B-FINDING-A08` | A08 | hypothesis | P03 | see register | `obligation-register.md` `A08` |
| `B-FINDING-A09` | A09 | improvement | P07 | see register | `obligation-register.md` `A09` |
| `B-FINDING-A10` | A10 | hypothesis | P05 | see register | `obligation-register.md` `A10` |
| `B-FINDING-A11` | A11 | hypothesis | P08 | see register | `obligation-register.md` `A11` |
| `B-FINDING-A12` | A12 | hypothesis | P08 | see register | `obligation-register.md` `A12` |
| `B-FINDING-A13` | A13 | hypothesis | P08 | see register | `obligation-register.md` `A13` |
| `B-FINDING-A14` | A14 | improvement | P09 | see register | `obligation-register.md` `A14` |
| `B-FINDING-A15` | A15 | improvement | P10 | see register | `obligation-register.md` `A15` |
| `B-FINDING-A16` | A16 | hypothesis | P06 | see register | `obligation-register.md` `A16` |
| `B-FINDING-A17` | A17 | hypothesis | P08 | see register | `obligation-register.md` `A17` |
| `B-FINDING-A18` | A18 | hypothesis | P06 | see register | `obligation-register.md` `A18` |
| `B-FINDING-A19` | A19 | hypothesis | P08 | see register | `obligation-register.md` `A19` |
| `B-FINDING-A20` | A20 | hypothesis | P03 | see register | `obligation-register.md` `A20` |
| `B-FINDING-A21` | A21 | hypothesis | P03 | see register | `obligation-register.md` `A21` |
| `B-FINDING-A22` | A22 | hypothesis | P09 | see register | `obligation-register.md` `A22` |
| `B-FINDING-A23` | A23 | hypothesis | P02.5 | see register | `obligation-register.md` `A23` |
| `B-FINDING-A24` | A24 | improvement | P10 | see register | `obligation-register.md` `A24` |
| `B-FINDING-A25` | A25 | hypothesis | P02.3 | see register | `obligation-register.md` `A25` |
| `B-FINDING-N01` | N01 | confirmed-static | P04 | see register | `obligation-register.md` `N01` |
| `B-FINDING-N02` | N02 | confirmed-static | P06 | see register | `obligation-register.md` `N02` |
| `B-FINDING-N03` | N03 | confirmed-static | P04 | see register | `obligation-register.md` `N03` |
| `B-FINDING-N04` | N04 | confirmed-static | P05 | see register | `obligation-register.md` `N04` |
| `B-FINDING-N05` | N05 | confirmed-static | P02.1 | see register | `obligation-register.md` `N05` |
| `B-FINDING-N06` | N06 | documentation-drift | P00 | see register | `obligation-register.md` `N06` |
| `B-FINDING-N07` | N07 | hypothesis | P06 | see register | `obligation-register.md` `N07` |
| `B-FINDING-N08` | N08 | confirmed-static | P07 | see register | `obligation-register.md` `N08` |
| `B-FINDING-N09` | N09 | documentation-drift | P08 | see register | `obligation-register.md` `N09` |
| `B-FINDING-N10` | N10 | hypothesis | P05 | see register | `obligation-register.md` `N10` |
| `B-FINDING-N11` | N11 | confirmed-static | P03 | see register | `obligation-register.md` `N11` |
| `B-FINDING-C01` | C01 | confirmed-static | P02 | see register | `obligation-register.md` `C01` |
| `B-FINDING-C02` | C02 | confirmed-static | P02.4 | see register | `obligation-register.md` `C02` |
| `B-FINDING-C03` | C03 | confirmed-static | P09 | see register | `obligation-register.md` `C03` |
| `B-FINDING-C04` | C04 | accepted-decision | P02.1 | see register | `obligation-register.md` `C04` |
| `B-FINDING-C05` | C05 | accepted-decision | P00.3 | see register | `obligation-register.md` `C05` |
| `B-FINDING-C06` | C06 | confirmed-static | P03.3 | see register | `obligation-register.md` `C06` |
| `B-FINDING-C07` | C07 | confirmed-static | P03.2 | see register | `obligation-register.md` `C07` |
| `B-FINDING-C08` | C08 | confirmed-static | P06.1 | see register | `obligation-register.md` `C08` |

| ID | Product/UX | Obligations (from P00.4) | Detail |
|:--|:--|:--|:--|
| `B-FINDING-F01` | F01 | CH-001, CH-006, A08, A20, N06, N07, C06, C07 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F02` | F02 | CH-001, CH-205, CH-206, A21, N11, C07 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F03` | F03 | CH-002, CH-101 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F04` | F04 | CH-004 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F05` | F05 | CH-005, CH-006, CH-106, CH-303, A05, N01, N02, N07, C06, C08 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F06` | F06 | CH-002, CH-003, A04, N01, N03 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F07` | F07 | CH-007, CH-008, CH-102, CH-108, A10, A13, N04, N10 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F08` | F08 | CH-105, CH-106, A07, N02, N08, N10, C08 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F09` | F09 | CH-101, CH-103, CH-105, CH-201, CH-203, A03, N08 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F10` | F10 | CH-102, CH-103, CH-104, CH-302, A03, A09, C02 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F11` | F11 | CH-202, CH-204, CH-207, CH-208, CH-304, A01, A02, N03, N06, N09, N11, C03 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F12` | F12 | CH-306, A05, A08, A16, A17, A18, A19, A20, A24, N07 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F13` | F13 | CH-107, CH-301, CH-305, CH-306, A06, A12, A15, A24 | `finding-verdicts.md` F/UX table |
| `B-FINDING-F14` | F14 | CH-202, CH-208, CH-302, CH-303, CH-307, CH-308, A03, A14, A22, A23, A25, N05, N06, N09, C01, C02, C03, C04, C05 | `finding-verdicts.md` F/UX table |
| `B-FINDING-UX01` | UX01 | CH-308, A02, N11 | `finding-verdicts.md` F/UX table |
| `B-FINDING-UX02` | UX02 | CH-002, CH-008, CH-106, N04, N08 | `finding-verdicts.md` F/UX table |
| `B-FINDING-UX03` | UX03 | CH-001, CH-005, CH-006, C06 | `finding-verdicts.md` F/UX table |
| `B-FINDING-UX04` | UX04 | CH-007, CH-203, CH-204, A11, A12, A13, A17 | `finding-verdicts.md` F/UX table |
| `B-FINDING-UX05` | UX05 | CH-201, CH-304, A01 | `finding-verdicts.md` F/UX table |
| `B-FINDING-UX06` | UX06 | CH-106, CH-301, N02, C08 | `finding-verdicts.md` F/UX table |
| `B-FINDING-UX07` | UX07 | CH-202, A09, A14, A22, C05 | `finding-verdicts.md` F/UX table |

Census: 14 B-PKG, 28 PS + 11 EP + 4 FZ + 11 PD surfaces, support rows above,
76 obligation B-FINDING rows, 21 F/UX index rows.

