# Local qualification of candidate 1.0.0

Status: **G7: all 12 acceptance checks GREEN by actual exit 0**. Acceptance of the V8/V11 report is registered separately by the operator in the canonical planner; the G7 status does not establish its result. V4 is accepted with an explicit caveat: fresh line coverage completed, the initial type component emitted a PHP warning and does not by itself prove completeness; the obligation for full type coverage is closed by a separate strict V14 on the same candidate. Historical RED and incomplete attempts are preserved below.

This is the local P6.1 qualification, without package publication. On the date the P6.1 report was created, 2026-10-22, R11 / P6.2 and R12 / P6.3 were future work. The document records this snapshot; completion of the whole plan is not claimed.

## Sources, candidate and U1 boundaries

Canonical operator inputs: `var/quality/plan5/operator-20261021/p61-u1-unit-contract.json`, `var/quality/plan5/operator-20261021/p61-current-item.json`, `var/quality/plan5/operator-20261021/p61-g7-evidence-map.json`, `var/quality/plan5/operator-20261021/p61-skeleton-final-candidate.json` and `var/quality/plan5/operator-20261021/p61-final-g7-proof-audit.json`. The last audit, dated 2026-10-22T01:37:47.086843+00:00, confirms all 12 actual exits 0 and the 28 files of the frozen candidate. The old result section of the current item describes the earlier RED attempt; current results are taken from the evidence map.

HEAD of all accepted checks: `4de25acbe6d1e8277c30d9e053edd6732557c4e1`. Actual cwd of the checks: `/home/vostrikov/projects/packages/chatom`; `cwd: .` in the engine receipts means this root. Dirty digest of the acceptance candidate before the report was integrated (not the hash of this document): `c2544e3fe6bf9334092265106545aa931c4ce407740e6c991c4c6b0033730efb`. The frozen 28 files include the report seed, 13 consumer receipts, `phpunit.xml` and 13 harness/test changes. At U1, all 28 hashes in MAIN ROOT matched the frozen snapshot. The report changes only the document and does not change the verified product.

The report was absent in the isolated worktree. U1 creates only `docs/reference/generated/qualification-1.0.0.md`; the 13 already pending files were preserved byte for byte, and their SHA-256 values matched the frozen snapshot before and after the write. Receipts are read from MAIN ROOT and are not edited. After the text changes, the overall dirty digest inevitably differs; the equivalence applies to sources, tests, harness, manifests and receipts, not to the bytes of the old seed.

U1 route per the contract: `codex/gpt-6.1-sol/xhigh`. Actual `CODEX_THREAD_ID` and `CODEX_SESSION_ID`: `01a16142-8310-74d1-b1a8-339f82be9818`. U1 working directory: `/home/vostrikov/projects/packages/chatom/var/quality/plan5/operator-20261021/p61-fix-worktrees/p61-tmpfs`. This executor did not run the acceptance commands; running and registering the acceptance of the V8/V11 report belong to the operator.

Preserved original dirty digests and the scope of result transfer:

| Candidate | Acceptance dirty digest before report integration | Checks / actual equivalence |
| :-- | :-- | :-- |
| C0 | `ee8cec3b5ed0898a071c1b99bb1ac4e1ff2a57cd6210aff2eb151f9917bb5b0f` | V5/V6/V7/V10: retained checks.2 on HEAD 4de25acb; subsequent harness and test changes did not affect runtime, JS, package inputs, manifests and the verified archives/receipts. |
| C1 | `660edd3d93123b894c4a0e8322c70ed215ab93b57e9c4dab2355e8b32b607874` | V13: owning autoload and mutation-report inputs did not change after the check; mutation was not run. |
| C2 | `d03d153e985ebeffb5d86154f3151b9be6697b4ade190ba5575f1172dec2d059` | V2: all seven own-vendor suites after the meaningful coverage tests; the late root skeleton/zone edit does not change the owning suites. They were also re-run in the fresh V4. |
| C3 | `c60697254a113a1e11a0512eeb95eaa887251d52b337d9665a17a9e3d3f563b8` | V3: PHP/harness and static/generator inputs match; the only late edit is the exact JSON zone entry for the new fixture, separately verified by V12 (45/114). |
| C4 | `c2544e3fe6bf9334092265106545aa931c4ce407740e6c991c4c6b0033730efb` | V1/V4/V9/V12/V14: the final 28-file acceptance candidate before report integration, including the stable-skeleton regression and the zones classification. |

For the frozen qualified C4 candidate, as it stood when this report was originally created, `packages/*/src`, JS and the listed package/manifests inputs had not changed after HEAD 4de25acb. This was verified by targeted reading of git diff and the frozen hashes; retained checks are not presented as new runs. This statement is scoped to that frozen candidate at the time of the original report and does not claim that package sources remained unchanged up to the present HEAD.

Note (2026-10-23): the later commit e18ad283 changed `packages/testkit/src/PackageTestCase.php` after the qualification. Targeted evidence gathered after the qualification is separate from the historical full G7 results, and this translated report does not claim a new full qualification of HEAD.

## Actual environment

Profiles are set only for individual processes; global INI files and the system PHP were not rewritten. The new V1/V4/V14 use `/usr/bin/php8.4` via `var/quality/plan5/operator-20261021/php84-quality-bin`. Environments and the candidate diff are recorded in `p61-uninstrumented-v1/provenance.json` and `p61-clean-profile-v4/provenance.json` inside the operator directory.

| Component / area | Fact | Evidence / limitation |
| :-- | :-- | :-- |
| Host PHP, noncoverage | 8.4.26; `php84-execution-ini`; PCOV and Xdebug not loaded; PDO mysql/pgsql/sqlite and GD retained | V1 provenance; V14 runtime/proof and invocations. The old `pcov.enabled=0` meant a loaded module; that is a different profile. |
| Host PHP, coverage | 8.4.26; `php84-coverage-pcov-only-ini`; PCOV 1.0.12 explicitly enabled (`pcov.enabled=1`), Xdebug excluded | Fresh V4 provenance and native coverage artefacts; floor unchanged at 90%. |
| Docker noncoverage PHP | 8.4.26; `chatom-plan5-php8426-uninstrumented-20261022`; image `sha256:6beb8a64477e97582d7fea2c4ba3ee6b342db217a8c94c241f68cd5629e1a720` | PCOV binary installed, module not loaded. All base binary layers of image `sha256:ab9620dd6031870fc508517ce0be5fbecf25a3c73c8f253e22d94a30b23df9db` are retained; only its own INI scan profile was added. |
| Docker coverage/runtime bundle | `chatom-plan5-php8426-20261022`, image `sha256:ab9620dd6031870fc508517ce0be5fbecf25a3c73c8f253e22d94a30b23df9db` | Built entirely per the project recipe with PHP_VERSION=8.4.26 and freshly rebuilt PHP modules. This is a qualification of the bundle, without proof of any specific upstream fix. |
| Composer / Node / pnpm | Composer 2.8.3; Node v24.12.0; pnpm 12.6.0; npm TypeScript consumer 11.6.2 | Composer — real PHP receipts; Node/npm — TypeScript receipt; pnpm 12.6.0 is recorded in the operator's seed/handoff, and a new separate version probe in the latest logs is not claimed. |
| SQLite | Host 3.45.1 — original measurement of `sqlite::memory:` | The latest suites/consumer smokes use SQLite; there is no separate new SQL version receipt. The minimal-runtime SQLite version is not recorded separately. |
| MySQL V1 | 8.4.13; `mysql:8.4.13@sha256:76f0358884cb92d9a086d24e5671c38048d3fef40f2588703d73eb55392d6b69` | Real SELECT @@version and durability variables from the latest V1, not the earlier 8.4.9. |
| PostgreSQL | `postgres:17`; previously measured as 17.11 (Debian 17.11-1.pgdg13+2) | The latest V1/V9 confirm real own `_test` databases/connections; patch 17.11 was measured in the historical checks2 binary proof, and a new version probe is not attributed to the latest run. |
| Retained V5 / Laravel V6 | Host PHP 8.4.26; Laravel v13.38.0; no-dev / authoritative classmap | The original host V5 receipts list PCOV and Xdebug; they cannot be described as the later clean INI profile. |
| V5 minimal | Actual consumer PHP 8.4.16; Laravel v13.38.0 | `php_cli: 8.4.26` — host writer receipt; `evidence.runtime.php: 8.4.16` — the separate minimal runtime. Without curl/redis/process-runtime requirements of the package itself. |

Runtime proofs: `var/quality/plan5/operator-20261021/p61-uninstrumented-runtime-qualification-proof.json`, `var/quality/plan5/operator-20261021/p61-php8426-runtime-resolution-proof.json`; historical version probe: `var/quality/plan5/operator-20261021/p61-checks2-actual-db-binary-versions.json`.

Latest V1: `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, empty `DB_URL`/`DATABASE_URL`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `CONSUMER_PGSQL_DOCKER=1`, `DB_FAST=0`, `DB_TMPFS=1`, `DB_KEEP=0`, `XDEBUG_MODE=off`. All three root engines use eight workers and the same SQL semantics/worker safety. Own disposable databases have the suffix `_test`; the latest preflight confirms configured=actual and SELECT 1: MySQL `chatom_1792632154_2287340_9228_test`, PostgreSQL `chatom_1792632154_2287341_1284_test`; V9 — `chatom_1792632626_2503811_22492_test`.

`DB_TMPFS=1` changes where disposable data is placed while keeping the normal durability flags under `DB_FAST=0`; physical tmpfs durability across a power failure is not claimed. Latest MySQL variables: `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`, `innodb_doublewrite=ON`, `log_bin=1`, redo capacity 104857600, DDL/read threads 4/4. Fact — `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/fd3d065c478104b45c55797759be093987fd580f98d23622075b9e203527d32f.mysql-variables.json`. V12 separately proves that the legacy FAST=0/1 argv, explicit TMPFS=0 and the normal TMPFS=1 flags are preserved for both server DBMSs.

## Current gates and original engine receipts

In all rows below — actual numeric exit 0, with JSON evidence and the SHA-256 of the raw log checked against the map. Test numbers are taken from JUnit/command totals; V3/V7 and type analysis are not presented as a zero-test suite PASS. For V4, the status applies to line coverage together with the mandatory full V14.

**V1 — GREEN: 3 × 4400 cases, 8 workers/engine, 0 errors/failures; skips and assertions below.**

Command: `scripts/t all`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C4; exit **0**. UTC: `2026-10-22T01:22:34.628748+00:00` → `2026-10-22T01:25:15.677569+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/V1.json`; raw log: `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/V1.log`; log SHA-256: `e26af9b8b222c64381a40981228e13f993cabdaf77a9c4a3eb83f85e96a90800`.

**V2 — GREEN: seven own vendors; 980 passed, 2 profile skips, 3737 assertions; package dependency analysis completed.**

Command: `bash scripts/test-packages.sh`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C2; exit **0**. UTC: `2026-10-22T00:11:04.888906+00:00` → `2026-10-22T00:12:46.716972+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualified-v2/V2.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualified-v2/V2.log`; log SHA-256: `c1cb44c87de8d5ac0b43fe253346d518520e5f9a0ff1ccc931a5687c939b86d8`.

**V3 — GREEN: the whole exact static/generator chain; Pint passed, PHPStan without errors, Rector dry-run clean; config-schema 1 test / 2 assertions.**

Command: `composer lint:check && composer analyse && composer refactor:check && composer test:contracts && composer test:error-codes && php scripts/generate-api-reference.php --check && php scripts/generate-schema-migrations.php --check && php scripts/generate-node-manifest.php --check && composer test:config-schema && composer test:pipelines-doc && composer test:data-model-doc && php scripts/docs/sync-package-docs.php --check && php scripts/docs/generate-commands-reference.php --check && composer test:perf-envelope`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C3; exit **0**. UTC: `2026-10-22T01:03:22.191515+00:00` → `2026-10-22T01:03:32.373557+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-skeleton-v3/V3.json`; raw log: `var/quality/plan5/operator-20261021/p61-skeleton-v3/V3.log`; log SHA-256: `2cde5e0207660cb569991d0cd623cd7a04245a978f92f94cd8cff982c07dce35`.

**V4 — GREEN with the V14 caveat: fresh 5382 cases / 8 suites, 0 errors/failures, 18940/21005 = 90.169%; the original type warning is not counted as a full type PASS.**

Command: `composer test:coverage && composer test:types`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C4; exit **0**. UTC: `2026-10-22T01:12:57.306219+00:00` → `2026-10-22T01:27:19.030459+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-clean-profile-v4/V4.json`; raw log: `var/quality/plan5/operator-20261021/p61-clean-profile-v4/V4.log`; log SHA-256: `018686f29387afedf80cc757e84b09e192536d076479f30dc79d53d4347c8941`.

**V5 — GREEN: all 11 positive cells, including 2 PostgreSQL and 1 minimal; 11 actual receipts.**

Command: `bash scripts/test-consumer-install.sh`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C0; exit **0**. UTC: `2026-10-21T22:38:03Z` → `2026-10-21T22:48:02Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V5.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V5.log`; log SHA-256: `b7c6db8a14c55e4c8482343923e5b7b607b9d2e76e9ef5aa8bc03e99dacc53ba`.

**V6 — GREEN: quality:js and both real packed reference consumers; 2 receipts; actual JS coverage below.**

Command: `pnpm quality:js && composer test:typescript-consumer && composer test:laravel-consumer`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C0; exit **0**. UTC: `2026-10-21T22:48:02Z` → `2026-10-21T22:49:22Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V6.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V6.log`; log SHA-256: `169267b050a75f5728769e5f733e7b9b7016707154b7d662605f05ceab0a5744`.

**V7 — GREEN: the seed existed; the empty log and exit 0 relate only to test -f, not to acceptance of the U1 content.**

Command: `test -f docs/reference/generated/qualification-1.0.0.md`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C0; exit **0**. UTC: `2026-10-21T22:49:22Z` → `2026-10-21T22:49:22Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V7.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V7.log`; log SHA-256: `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.

**V9 — GREEN: own attachments vendor; real PostgreSQL locked-row/blob race with two connections, 1 test / 9 assertions / 0 skips. Wrapper workers=12.**

Command: `scripts/t pgsql -p attachments tests/Feature/AttachmentSweepPostgresRaceTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C4; exit **0**. UTC: `2026-10-22T01:30:26.600467+00:00` → `2026-10-22T01:30:32.476136+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualified-runtime-v9/V9.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualified-runtime-v9/V9.log`; log SHA-256: `0c9d63f26817e805524314647dc74ed29f1de2ea2dd5b42b50086b78f6d8a7f2`.

**V10 — GREEN: 3 tests / 65 assertions / 0 skips after the new V5/V6 outputs; strict receipt guards.**

Command: `vendor/bin/pest tests/Consumers/Laravel/LaravelReferenceConsumerTest.php tests/Consumers/TypeScript/TypeScriptReferenceConsumerTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C0; exit **0**. UTC: `2026-10-21T22:49:29Z` → `2026-10-21T22:49:29Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V10.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V10.log`; log SHA-256: `a6425c9ddbdd51ee06dc7dfa577620bf0f0f0d883539e14b56210f1271e4d663`.

**V12 — GREEN: syntax + 45 tests / 114 assertions, including the stable-skeleton regression (23 assertions) and the existing ZonesMap.**

Command: `bash -n scripts/db-test-env.sh scripts/test-db.sh && vendor/bin/pest tests/Unit/Quality/DbTestEnvironmentTest.php tests/Unit/Quality/TestRunnerTest.php tests/Unit/Quality/CiDbWorkersTest.php tests/Unit/Quality/RootTestSkeletonTest.php tests/Arch/ZonesMapTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C4; exit **0**. UTC: `2026-10-22T01:10:22.010215+00:00` → `2026-10-22T01:10:23.927152+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-skeleton-zones-v12/V12.json`; raw log: `var/quality/plan5/operator-20261021/p61-skeleton-zones-v12/V12.log`; log SHA-256: `7af0d0d2620c8bf6238c12523237734c6e8136f277d98e49fe03057215da3df3`.

**V13 — GREEN: 28 tests / 145 assertions; own-vendor bootstrap + mutation-report regressions; mutation was not run.**

Command: `vendor/bin/pest tests/Unit/Quality/MutationAutoloadTest.php tests/Unit/Quality/MutationReportTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C1; exit **0**. UTC: `2026-10-21T23:34:33.663980+00:00` → `2026-10-21T23:34:34.328768+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-final-v13-bootstrap/V13.json`; raw log: `var/quality/plan5/operator-20261021/p61-final-v13-bootstrap/V13.log`; log SHA-256: `4db345b2ca815bfe730a4024717b35f38afb401721647f6510d249f994b86199`.

**V14 — GREEN: actual composer test:types; all 1113 eligible files returned to the parent exactly once; 99.93% JSON (99.9% CLI), min 99.5, 0 warnings/errors.**

Command: `python3 var/quality/plan5/operator-20261021/p61-type-coverage-complete.py`. Cwd: `/home/vostrikov/projects/packages/chatom`. Candidate C4; exit **0**. UTC: `2026-10-22T01:36:10.665050+00:00` → `2026-10-22T01:36:17.493287+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-complete-types-v14/V14.json`; raw log: `var/quality/plan5/operator-20261021/p61-complete-types-v14/V14.log`; log SHA-256: `58594193c3f385210d0f7bad412f5b699d8659c0848aab422f41eec2131f7fdd`.

V9 was not part of the root/default-package SQLite as an executed PostgreSQL race: the owning SQLite suite skipped it. The fresh V9 was run on the qualified PHP 8.4.26 image. The V10 guards are also covered by the latest root V1; the separately retained 3/65 receipt remains a fact of its own run.

The new V12 fixture excludes the mutable vendor bootstrap/cache before traversal, preserves the stable skeleton files and creates an empty bootstrap/cache; public signatures and worker safeguards are preserved. `tests/zones.json` received only the exact conservative database classification of this fixture; the validator was not changed. V13 selects a coherent own Composer class/function loader for package coverage, refuses on a missing own vendor/foreign path, preserves the root branch, prepend once and shared dev mappings. The stale own-vendor autoload was fixed without changing the lock policy.

Meaningful coverage regressions — 78 tests / 274 assertions: SQL catalog identity/parser, query-plan traversal/decoding, MySQL worker DB safety and durable webhook idempotency/space isolation. These are test changes, without a runtime rewrite, excludes or weakening of the floor; proof `var/quality/plan5/operator-20261021/p61-coverage-behavior-integration-proof.json`, actual focused logs — `var/quality/plan5/operator-20261021/p61-focused-behavior-coverage/`. The failed aggregation helper `p61-focused-behavior-coverage.exit.json` had exit 1 and is not a PASS of the whole coverage.

## Actual counts and line coverage

| V1 engine | Workers | Cases | Passed | Skipped | Assertions | Errors / failures | Actual JUnit |
| :-- | :-- | :-- | :-- | :-- | :-- | :-- | :-- |
| sqlite | 8 | 4400 | 4263 | 137 | 19716 | 0 / 0 | `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/db/sqlite-junit.xml` |
| mysql | 8 | 4400 | 4328 | 72 | 19496 | 0 / 0 | `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/db/mysql-junit.xml` |
| pgsql | 8 | 4400 | 4371 | 29 | 19736 | 0 / 0 | `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/db/pgsql-junit.xml` |

Skipped cases are profile skips specific to each engine; the exact names and messages are preserved in the corresponding JUnit. They are not added to passed. SQLite uses the host PHP, the server engines use the own Docker runtime. Neither progress counters nor the old number 4399 are used as a total.

| Fresh V4 suite | Cases | Passed | Skipped | Assertions | Actual JUnit |
| :-- | :-- | :-- | :-- | :-- | :-- |
| root | 4400 | 4263 | 137 | 19716 | `var/coverage/root/junit.xml` |
| attachments | 97 | 96 | 1 | 407 | `var/coverage/attachments/junit.xml` |
| core | 558 | 558 | 0 | 1663 | `var/coverage/core/junit.xml` |
| forum | 38 | 37 | 1 | 144 | `var/coverage/forum/junit.xml` |
| poll | 43 | 43 | 0 | 172 | `var/coverage/poll/junit.xml` |
| testkit | 4 | 4 | 0 | 14 | `var/coverage/testkit/junit.xml` |
| voice-message | 46 | 46 | 0 | 556 | `var/coverage/voice-message/junit.xml` |
| webhooks | 196 | 196 | 0 | 781 | `var/coverage/webhooks/junit.xml` |

Merged `var/coverage/junit.xml`: **5382 cases, 5243 passed, 139 skipped, 23453 assertions, 0 errors/failures**. The own-vendor V2 gives the same seven package counts: attachments 96 passed / 1 PostgreSQL-race skip, forum 37 passed / 1 MySQL-parent-guard skip; the remaining package suites have no skips. V9 separately closes the PostgreSQL race, and the root MySQL V1 executes the corresponding server profile.

| PHP package | Covered / total executable lines | Fact: merged Clover |
| :-- | :-- | :-- |
| core | 12572/13620 | 92.305% |
| attachments | 599/655 | 91.450% |
| forum | 2814/3003 | 93.706% |
| poll | 406/458 | 88.646% |
| testkit | 932/1528 | 60.995% |
| voice-message | 204/213 | 95.775% |
| webhooks | 1413/1528 | 92.474% |

Native merge `var/coverage/clover.xml`: **18940/21005 = 90.169%**, with the overall floor unchanged at **90.0%**. This is an overall threshold; the separate testkit 932/1528 is not described as a 90% package PASS. Fresh `var/coverage/identity.json`: fingerprint `40208762c6d35b08ea48c515483dfdae8f5bd60d3128292aeaa8403afc46e722`, initialSuiteExit=0, tests=5382, parts=8. Raw `coverage.php`, per-suite JUnit/phpunit config/test-root and merged identity/Clover are preserved in `var/coverage/`; completion is confirmed by the latest V4 log, not by progress.

The full **1129 XML** files are preserved losslessly in `var/quality/plan5/operator-20261021/p61-final-qualified-coverage-xml.tar.gz`, SHA-256 `9cb947d834ce5e4b4380496525d96589073282558abfb22bc2910765d9e22210` (U1 checked the actual archive). All file SHA-256 values are listed in `var/quality/plan5/operator-20261021/p61-final-qualified-coverage-xml-archive-proof.json`; the audit confirms the full set. This is the current archive; the earlier `p61-qualified-coverage-xml.tar.gz` belongs to the earlier candidate.

## Full type coverage: separate strict V14

The original current V4 command `composer test:coverage && composer test:types` did in fact finish with exit 0. However, its type log contains `PHP Warning: foreach() argument must be of type array|object, null given` in `vendor/pestphp/pest-plugin-type-coverage/src/Analyser.php:140`. This invocation is left as historically incomplete; its exit 0 does not prove that the parent received all results. Line coverage is independent of it.

V14 actually invoked `composer test:types` on C4 via `python3 var/quality/plan5/operator-20261021/p61-type-coverage-complete.py`. All three commands of the standard script and `/usr/bin/php8.4` are preserved; only the supported JSON reporter of the last invocation was added:

1. `/usr/bin/php8.4 vendor/bin/phpstan analyse --configuration=phpstan.public.neon.php --no-progress`

2. `/usr/bin/php8.4 scripts/quality-policy.php --mode=public-types`

3. `/usr/bin/php8.4 vendor/bin/pest --type-coverage --min=99.5 --no-cache --type-coverage-json=/home/vostrikov/projects/packages/chatom/var/quality/plan5/operator-20261021/p61-types-complete-data/type-coverage.json`

Actual `proof.json` and JSON reporter: **1113 eligible, 1113 parent-returned, 0 missing, 0 duplicates, 0 warnings/errors**, JSON total **99.93%**, CLI **99.9%**, unrounded mean **99.93261455525607**, min **99.5%** unchanged. The eligible Finder/config/trait exclusions are standard; no sharding/skip/cache waiver was applied, and `--no-cache` is preserved. Host runtime 8.4.26 without loaded PCOV/Xdebug; PDO mysql/pgsql/sqlite retained. U1 verified equality of the eligible/returned sets and the JSON/log SHA values.

Files: `var/quality/plan5/operator-20261021/p61-types-complete-data/proof.json`, `var/quality/plan5/operator-20261021/p61-types-complete-data/types.log`, `var/quality/plan5/operator-20261021/p61-types-complete-data/type-coverage.json`, `var/quality/plan5/operator-20261021/p61-types-complete-data/eligible.json`, `var/quality/plan5/operator-20261021/p61-types-complete-data/invocations.jsonl`, `var/quality/plan5/operator-20261021/p61-types-complete-data/runtime.json`. JSON SHA-256 `cf851cac18fa5ba43ec28376d436927d9c11e709c07d78a7614bcc5016c368c7`; raw type log SHA-256 `ed4b1865c39d41d2d1743d6a8d3bce611849fbea20dac55b6170abaeee672564`. The completeness of V14 closes the same V4 obligation on the unchanged candidate without repeating coverage.

## JavaScript and packed reference consumers

V6 ran the entire `quality:js` chain: build, lint, typecheck, lint:packages, knip, bundle graph, public types, coverage; then both consumer scripts. The actual summary artifact `coverage/packages.json` contains the following percentages (lines / statements / functions / branches).

| JS package | Runtime files | Actual % L / S / F / B | Floor % L / S / F / B |
| :-- | :-- | :-- | :-- |
| core | 103 | 95.3 / 95.3 / 96.71 / 88.49 | 90 / 90 / 90 / 85 |
| attachments | 8 | 98.86 / 98.86 / 100 / 85.98 | 80 / 80 / 80 / 75 |
| voice-message | 4 | 99.57 / 99.57 / 100 / 96.4 | 80 / 80 / 80 / 75 |
| poll | 4 | 96.96 / 96.96 / 100 / 91.11 | 80 / 80 / 80 / 75 |
| forum | 19 | 93.94 / 93.94 / 91.02 / 76.76 | 80 / 80 / 80 / 75 |
| testkit | 1 | 98.12 / 98.12 / 88.88 / 89.65 | 80 / 80 / 80 / 75 |

The thresholds and source/test/config bindings are defined by `scripts/js-quality.mjs`; the JS sources and configuration did not change after V6. The TypeScript receipt confirms ESM/core single instance, UX02 reconnect/retry/revoke/gap/two devices, UX03 store isolation, UX04 forum flows, **13 subpath bundles without violations**, five real npm-pack archives. The Laravel receipt confirms optional-absent install, UX01 PHP/HTTP send/history, UX03 two isolated connections, UX05 custom identity/model/policy/driver/pipe, cached config/routes and core installation from a zip. These are real consumer reports, not a substitute for the root suite.

## All 11 consumer cells and 13 outputs

All 11 positive rows from `tests/Consumer/matrix.json` were actually executed by V5 between 2026-10-21T22:38:03Z and 22:48:02Z. The two PostgreSQL rows and the separate minimal runtime were not skipped. All rows installed Laravel v13.38.0 / core 1.0.0; host receipt writer PHP 8.4.26 / Composer 2.8.3, with the actual minimal PHP stated separately. Each receipt contains archive-check ok (885 core files), real smoke, no-dev/authoritative runtime, source/archive hashes and status green. These are outputs of the specific C0 run, transferred only within the bounds of unchanged runtime/package/archive inputs.

Each name below is located in `tests/Consumer/receipts/`; all rows are tied to the raw V5 log named in gate V5. UTC observed_at, actual runtime, smoke and SHA were checked against the real JSON; the hashes of the 13 outputs match the frozen candidate.

| Receipt V5 | Profile | DB / actual runtime | Observed UTC | Smoke fact |
| :-- | :-- | :-- | :-- | :-- |
| `cell-php84-l13-sqlite-acme-badge.json` | acme-badge | SQLite / host PHP 8.4.26 | `2026-10-21T22:38:38+00:00` | GREEN; smoke: ok providers=5 routes=25; doctor: errors=0 |
| `cell-php84-l13-sqlite-core.json` | core-only | SQLite / host PHP 8.4.26 | `2026-10-21T22:39:03+00:00` | GREEN; smoke: ok providers=4 routes=24; doctor: errors=0 |
| `cell-php84-l13-sqlite-core-minimal.json` | core-only | SQLite / minimal PHP 8.4.16 | `2026-10-21T22:44:20+00:00` | GREEN; smoke: ok providers=4 routes=24; doctor: errors=0 |
| `cell-php84-l13-pgsql-core.json` | core-only | PostgreSQL / host PHP 8.4.26 | `2026-10-21T22:44:48+00:00` | GREEN; smoke: ok providers=4 routes=24; doctor: errors=0 |
| `cell-php84-l13-sqlite-full.json` | all-modules | SQLite / host PHP 8.4.26 | `2026-10-21T22:45:17+00:00` | GREEN; smoke: ok providers=9 routes=43; webhooks: register=ok relay=ok delivered=ok; poll: vote=ok; attachments: upload=ok type=image; voice-message: upload=ok duration_ms=18342; forum: create-topic=201; doctor: errors=0 |
| `cell-php84-l13-pgsql-full.json` | all-modules | PostgreSQL / host PHP 8.4.26 | `2026-10-21T22:45:48+00:00` | GREEN; smoke: ok providers=9 routes=43; webhooks: register=ok relay=ok delivered=ok; poll: vote=ok; attachments: upload=ok type=image; voice-message: upload=ok duration_ms=18342; forum: create-topic=201; doctor: errors=0 |
| `cell-php84-l13-sqlite-attachments.json` | attachments | SQLite / host PHP 8.4.26 | `2026-10-21T22:46:19+00:00` | GREEN; smoke: ok providers=5 routes=25; attachments: upload=ok type=image; doctor: errors=0 |
| `cell-php84-l13-sqlite-voice.json` | voice-message | SQLite / host PHP 8.4.26 | `2026-10-21T22:46:45+00:00` | GREEN; smoke: ok providers=6 routes=25; attachments: upload=ok type=image; voice-message: upload=ok duration_ms=18342; doctor: errors=0 |
| `cell-php84-l13-sqlite-poll.json` | poll | SQLite / host PHP 8.4.26 | `2026-10-21T22:47:09+00:00` | GREEN; smoke: ok providers=5 routes=24; poll: vote=ok; doctor: errors=0 |
| `cell-php84-l13-sqlite-webhooks.json` | webhooks | SQLite / host PHP 8.4.26 | `2026-10-21T22:47:35+00:00` | GREEN; smoke: ok providers=5 routes=24; webhooks: register=ok relay=ok delivered=ok; doctor: errors=0 |
| `cell-php84-l13-sqlite-forum.json` | forum | SQLite / host PHP 8.4.26 | `2026-10-21T22:48:01+00:00` | GREEN; smoke: ok providers=5 routes=42; forum: create-topic=201; doctor: errors=0 |

The retained V5 log also contains 11 `Undefined array key 3` warnings from command-line receipt bookkeeping; exit 0, the archives and the real smokes are preserved. This run is not called warning-free. The later strict V14 relates to type completeness and does not rewrite the consumer log.

| Output V6 | Observed UTC | Runtime | Actual command / evidence |
| :-- | :-- | :-- | :-- |
| `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json` | `2026-10-21T22:48:57+00:00` | v24.12.0 | GREEN; `scripts/test-typescript-reference-consumer.sh`; raw V6 log |
| `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json` | `2026-10-21T22:49:22+00:00` | PHP 8.4.26 | GREEN; `scripts/test-laravel-reference-consumer.sh`; raw V6 log |

In total **13 outputs**. `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json` has `p09_core_match=true` and matches the V5 core cell by source SHA and zip SHA; V10 actually verified the strict guards after these outputs (3/65), and the latest V1 covered them again. U1 neither created nor edited receipts.

Common core source SHA-256 of all PHP cells and the Laravel reference: `cad88db28e6b2031bb6f727cc5a2471f95873c5ca9816a8996fda100a10c9cb4`. Core zip SHA-256: `6543353fb01155ec192d5dc0be519b22941fd25cac71b25504c874fc8742c216`.

All real archives from `var/consumer-artifacts/` and `var/npm-pack/` were checked by U1 against the `artifact_sha256` of each of the 13 receipts; there are no discrepancies. The full set of hashes:

| Local archive | SHA-256 |
| :-- | :-- |
| `var/consumer-artifacts/axiomasoft-chatom-1.0.0.zip` | `6543353fb01155ec192d5dc0be519b22941fd25cac71b25504c874fc8742c216` |
| `var/consumer-artifacts/axiomasoft-chatom-attachments-1.0.0.zip` | `99944d96c87ecba0199464338e4cd62ef4f1b9453da354fa79ce79c937de0818` |
| `var/consumer-artifacts/axiomasoft-chatom-forum-1.0.0.zip` | `12d21d5f1d692722dbc9515ae920db7e5f18f33330243308ac4bfb6d4246d36d` |
| `var/consumer-artifacts/axiomasoft-chatom-poll-1.0.0.zip` | `b5833ac3835b2dc782d2a8e0b7157194ea1587630e3774a8f09f8fdeaab09b97` |
| `var/consumer-artifacts/axiomasoft-chatom-testkit-1.0.0.zip` | `061eb661e986b9fb3975eb0c321526c0e1f4570a25a64e7099857b24f42711fa` |
| `var/consumer-artifacts/axiomasoft-chatom-voice-message-1.0.0.zip` | `ed39adad45829847080a04e79b07653610a05f183dea870672d7f5f34fabbb94` |
| `var/consumer-artifacts/axiomasoft-chatom-webhooks-1.0.0.zip` | `aaf9c160abcabdb4a1940e44a651ef2fcb2fcfe14836152a2d402e0e6cb7030f` |
| `var/npm-pack/axiomasoft-chatom-1.0.0.tgz` | `e200d31c49a9097455ba0694f8f531c883e7f0aa07f7e2d7149892fb2a0ac74a` |
| `var/npm-pack/axiomasoft-chatom-attachments-1.0.0.tgz` | `b37fcb03e7a41cdb4484640ec97f0592262d5711b8dd2824c422f3d25e6702f0` |
| `var/npm-pack/axiomasoft-chatom-poll-1.0.0.tgz` | `d912a9d8e87ded2daeb1020dcb59ab04383544fda822c601036b3084d4d4b2c6` |
| `var/npm-pack/axiomasoft-chatom-voice-message-1.0.0.tgz` | `73a3066b7e36e818711b4776572d4330177f4ae3681bfb41d6a99c613597033a` |
| `var/npm-pack/axiomasoft-chatom-forum-1.0.0.tgz` | `b455c168ba0a37b5784217abc97fe607bc7b171583743a5b5008ee367b11deed` |

| Preserved output | SHA-256 of frozen receipt |
| :-- | :-- |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-acme-badge.json` | `9b9651280e2892ce2b6434cae27a483b621e20155133ca98314a0a81a91eac78` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-core.json` | `ca8c6495f1287b3faa17505c3c368c2798014bfc672b9fae28e5139f0aa80940` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-core-minimal.json` | `c099d663c31dfeb77813e182b366d7701106ff333edcd29779336acb8d357fab` |
| `tests/Consumer/receipts/cell-php84-l13-pgsql-core.json` | `cc221b735e1c44f98609e9eeee53e36564d3e4d67ce47f501bbabc42b2c1f727` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-full.json` | `ed2945ffc813f265c5da9053b3f7d3a628ed64c1cf55cb242c2bfc086e34869a` |
| `tests/Consumer/receipts/cell-php84-l13-pgsql-full.json` | `cfda5c55e6a8208f52311a4c296c9413912aa39ceb9e04dde67a98562b21445e` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-attachments.json` | `e87fc4b4a1d50d0dfb9a9b996275877190476de88de41c5a90fecc4f9f0bb072` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-voice.json` | `3d71237eb058d53ff336bacd45eafde7fc3bad36aa0ccf8b70f47017c7cf3021` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-poll.json` | `011138645092c74491122b6eb5ea6800b2d873ca00a5b8cad201449fb4eb8307` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-webhooks.json` | `0c05740a96a83c654a0770db57855dec29bed3d25442b079370172c18dd507c3` |
| `tests/Consumer/receipts/cell-php84-l13-sqlite-forum.json` | `c27fa865bdd642e7774968f97bcb27c3cff57f3997315a00fc84dd48067200e3` |
| `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json` | `20e4a123a6ce32f3b22ee41691047cb4978c2be33a7e196bcf31b999182344aa` |
| `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json` | `5461d2a55a9bec1a8c5b771cca2f69207c09ddfdf3bbadf98143b07860a9697c` |

## History of RED, incomplete attempts and fixes

The first run `cnd-20261021T205216Z-b20ea9`, `checks.1`, was executed on HEAD
`621b012de3994f4a00035a823aa7d11078106de0` and ended RED. The original JSON
evidence and logs are preserved in
`var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V1.json`;
the earlier blocked executor.2 — in
`var/quality/plan5/operator-20261021/p61-blocked-checkfix-before-integration/reports-executor.2.json`.
No result of the first run is carried over into a PASS of the current candidate.

| Historical gate | Exit of the first run | Preserved log |
|:--|--:|:--|
| V1 | 2 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V1.log` |
| V2 | 2 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V2.log` |
| V3 | 2 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V3.log` |
| V4 | 1, coverage process stopped by the operator after the RED V1; type coverage was not run | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V4.log` |
| V5 | 0 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V5.log` |
| V6 | 1; stopped at lint, the V6 reference commands were not run | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V6.log` |
| V7 | 0 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V7.log` |
| V9 | 0 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V9.log` |
| V10 | 0; the V6 reference outputs remained from earlier runs | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V10.log` |

Separate owning fix commits were integrated:

| Owner | Commit | Change |
|:--|:--|:--|
| P3.7 | `abc217417197ac41e2055b8126a615d939180074` | Offline install, deferred registry reconciliation, 20 config sections and Rector |
| P3.8 | `66789d97a6fca465ba483bbe558962d069387072` | Harness, package metadata readers, schema fingerprint/journal and Rector |
| P4.2 | `97fcc797fa222df000a0721a5cf748fd656b8773` | Parentheses in eight void callbacks for ESLint |
| P5.4 | `d8d23cce0b0c242bf28d40da30c7ba6d82f93d8a` | Canonical voice-message name in the README |
| P2.8 | `9549725edd3c9f82ae02b1a17b69d33b83212927` | Spike table inventory limited to the current MySQL worker DB |
| P3.8 | `4de25acbe6d1e8277c30d9e053edd6732557c4e1` | PostgreSQL preload check before creating the optional metrics extension and cleanup of only the confirmed backend processes of the current run/DB |

The operator recorded the integration and the green targeted diagnostics in
`var/quality/plan5/operator-20261021/p61-fixes-integrated.json`
and
`var/quality/plan5/operator-20261021/p61-owning-fix-commits-proof.json`.
Local ignored locks were validated without changing manifests/vendors
(`var/quality/plan5/operator-20261021/p61-local-lock-refresh.json`);
the update of the own test image is preserved in
`var/quality/plan5/operator-20261021/p61-project-test-image-promotion-proof.json`.

The second attempt, `checks.2` on `d8d23cce`, also ended RED. Its actual
JSON, logs and JUnit for the three DBMSs are preserved in
`var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/`.
Below are listed only the commands that were genuinely repeated then; the preserved
green results of `checks.1` are not presented as new runs.

| Historical gate `checks.2` | Exit / limitation | Preserved log |
|:--|:--|:--|
| V1 | 1; failures localized: SQLite — 1, MySQL — 4, PostgreSQL — 8 | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V1.log` |
| V2 | 0 on the earlier candidate | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V2.log` |
| V3 | 0 on the earlier candidate | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V3.log` |
| V4 | 1; the operator stopped only its own coverage process after the known root failures; type coverage was not run | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V4.log` |
| V6 | 1; the Laravel reference refused because the new core archive did not match the old V5 receipt | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V6.log` |

In the second attempt V5 was not re-run: its preserved JSON belonged to checks.1 / HEAD 621b012d. The additional owning fixes included bounded MySQL worker DB scoping, PostgreSQL preload/owned backend cleanup and documentation; the current V5/V6/V10 were then actually refreshed on 4de25acb. The historical preparation diagnostics (PostgreSQL — 32/342 + 1 profile skip, MySQL — 4/327 with 8 workers, docs/glossary — 5/39) do not replace the current acceptance gates. Their evidence remains in `var/quality/plan5/operator-20261021/p61-additional-owning-fixes-integration-proof.json`, `p61-additional-pgsql.exit.json`, `p61-additional-mysql.exit.json`, `p61-additional-docs.exit.json` and `p61-additional-format-ast-proof.json` in the same directory. The cause of the very first MySQL failure is not established; OOM is not attributed to it.

Further actual limitations and their status:

- The initial XML merge with a 1G memory limit ended in OOM; Sol changed precisely the owning coverage process to 2G. This is a separately confirmed OOM, not an explanation of the native worker fault.
- A stale own-vendor autoload and mixing of root Composer function files with the own Testbench caused a package coverage bootstrap failure. The owning loader was fixed; the root suite does not substitute for the seven package vendors, V13/V2 and the fresh V4 confirm the result; the lock policy did not change.
- The actual 18838/21005 = 89.683% was below the unchanged floor of 90% and remained RED. Meaningful tests produced new observations without excludes/threshold waiver. The failed focused coverage helper exit 1 is preserved separately.
- The earlier coverage attempt hit XML ENOSPC: `var/quality/plan5/operator-20261021/p61-qualified-v4.enospc-observation.json` records an empty original exit receipt; a numeric exit is not inferred retroactively. The earlier candidate was accepted only through a verified equivalent aggregation continuation: all eight raw suites / 5381 cases, native merge 90.169% and types CLI 99.9%, exit 0 of the continuation. This is not the exit of the original ENOSPC command and not a new C4 V4.
- Before the skeleton change, the original raw/Clover/JUnit/identity were preserved losslessly in `var/quality/plan5/operator-20261021/p61-v4-accepted-before-skeleton.tar.gz` (SHA-256 `4ddd487e6ba3f2757c47c2c2896b3ad296fbcb10c54f5d06302c0beed11813f2`) and the per-file proof `var/quality/plan5/operator-20261021/p61-v4-accepted-before-skeleton-archive-proof.json`; the earlier 1129 XML files are in `p61-qualified-coverage-xml.tar.gz` with the earlier archive proof. These archives were not renamed into fresh evidence.
- A native PHP 8.4.25 worker exit 139 was reproduced even with PCOV enabled=0. The kernel confirmed a native PHP fault; the exact cause is not established. Causality of PCOV/GD/mysqlnd or of a specific upstream PHP fix is not proven by a suitable crashed stack.
- The properly rebuilt PHP 8.4.26 bundle and a healthy server image 8.4.13 (the MySQL qualification host) are the actual qualification environment. One pre-fix 8.4.26 run had no 139, but got a strict MySQL copy warning and exit 1 because of a vanishing temporary vendor bootstrap/cache file. The bounded stable-skeleton copy fix excludes the mutable cache before traversal and preserves the stable files/public signatures; after the change the fingerprint required a new full V4.
- The new fixture was at first not classified by the existing ZonesMap. Only its exact database entry was added; the validator was preserved. The failed `p61-skeleton-v4` was stopped in a bounded way by SIGTERM of only its own leaf after the known ZonesMap error, actual exit 1, not a PASS. Another SQLite fork run lost `w0.ok`; the attribution of the nearest kernel PID to this worker is not proven, and the nearest export is not a stack.
- The earlier assessment of the former Docker PCOV as absent was erroneous: PCOV=0 means a loaded module. The current execution profiles do actually exclude the module. Both clean-profile fork probes under strace (1 test / 8 assertions each, 0 SIGSEGV) are only diagnostics, not acceptance and not proof of causality.
- The full GDB diagnostic contained 4400 cases, not exit 139, but one verbosity-output assertion failure caused by `--verbose`; it remains RED. The latest ordinary V1 without GDB/verbose has actual exit 0 on all three engines.
- The fresh current V4 has the full eight suites / 5382 cases and a genuine exit 0; its original partial type warning is preserved. The strict full V14 on the same C4 candidate closes 1113/1113 results and 99.93% without a PHP warning. There is no reattribution of old failed/incomplete commands into PASS.

## Candidate packages

Composer versions are taken from `composer.json` → `extra.chatom.packages`, npm versions —
from `packages/<slug>/package.json`. For all seven Composer packages the CHANGELOG
heading is `1.0.0 - Unreleased`. These are candidate versions; publication was not performed.

| Package | Composer | npm | Version |
|:--|:--|:--|:--|
| core | `axiomasoft/chatom` | `@axiomasoft/chatom` | 1.0.0 |
| attachments | `axiomasoft/chatom-attachments` | `@axiomasoft/chatom-attachments` | 1.0.0 |
| forum | `axiomasoft/chatom-forum` | `@axiomasoft/chatom-forum` | 1.0.0 |
| poll | `axiomasoft/chatom-poll` | `@axiomasoft/chatom-poll` | 1.0.0 |
| testkit | `axiomasoft/chatom-testkit` | `@axiomasoft/chatom-testkit` | 1.0.0 |
| voice-message | `axiomasoft/chatom-voice-message` | `@axiomasoft/chatom-voice-message` | 1.0.0 |
| webhooks | `axiomasoft/chatom-webhooks` | — | 1.0.0 |

## Operator acceptance of the report

U1 completed only the integration of the actual evidence into the document. In MAIN ROOT all 28 frozen files matched before the write, all 12 JSON exit/log bindings were checked, the current JUnit counts and Clover were read, the strict type eligible/results and SHA were compared, and all 13 receipt hashes and their real archive hashes matched. The 13 earlier pending files were preserved in the worktree; there is only one new path.

The first operator V11 on the original document ended RED: exit 1, 4 passed / 1 failed / 39 assertions; the single remark G06 concerned the wording describing the PHP build on line 38. The wording was corrected to "PHP modules", and the validators and all G7 proof facts were preserved. Original RED: `var/quality/plan5/operator-20261021/p61-u1-initial-v11/V11.json` and `var/quality/plan5/operator-20261021/p61-u1-initial-v11/V11.log`; the text correction by itself does not establish the result of the next operator V11.

**V8 procedure:** the operator manually reconciles the final document with the commands, environments, original candidates/scoped equivalence, raw logs/JUnit, coverage/types, 11 consumers/13 outputs and the absence of product source changes after the U1 integration.

**V11 command:** the operator runs `vendor/bin/pest tests/Consumers/Docs/DocsClaimGateTest.php tests/Arch/GlossaryTest.php` on the integrated final document. The texts of both validators and their substantive rules have been read; the existing negative controls are unchanged. The command must actually execute non-zero docs-claim/glossary tests and check public links and retired terms. U1 did not run it and claims no result.

All ignored local evidence paths in this document are given as inline code. There are no new public Markdown links to ignored artifacts. The operator registers the results of the V8/V11 report acceptance separately in the canonical planner. U1 did not perform these checks and does not claim their successful completion. The commit SHA and the subsequent R11/P6.2 and R12/P6.3 are not part of the work done by U1; information about future stages relates to the snapshot of the report's creation, dated 2026-10-22.
