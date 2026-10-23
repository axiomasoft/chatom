# Локальная квалификация кандидата 1.0.0

Статус: **G7: все 12 acceptance checks GREEN по фактическим exit 0**. Приёмка отчёта V8/V11 регистрируется оператором отдельно в каноническом planner; статус G7 не устанавливает её результат. V4 принят с явной оговоркой: свежая line coverage завершена, первоначальная type-компонента вывела PHP warning и сама по себе не доказывает полноту; обязательство полного type coverage закрыто отдельным строгим V14 на том же кандидате. Исторические RED и неполные попытки сохранены ниже.

Это локальная квалификация P6.1, без публикации пакетов. На дату создания отчёта P6.1, 2026-10-22, R11 / P6.2 и R12 / P6.3 относились к будущей работе. Документ фиксирует этот срез; завершение всего плана не заявляется.

## Источники, кандидат и границы U1

Канонические входы оператора: `var/quality/plan5/operator-20261021/p61-u1-unit-contract.json`, `var/quality/plan5/operator-20261021/p61-current-item.json`, `var/quality/plan5/operator-20261021/p61-g7-evidence-map.json`, `var/quality/plan5/operator-20261021/p61-skeleton-final-candidate.json` и `var/quality/plan5/operator-20261021/p61-final-g7-proof-audit.json`. Последний аудит от 2026-10-22T01:37:47.086843+00:00 подтверждает все 12 actual exits 0 и 28 файлов замороженного кандидата. Старый раздел result текущего item описывает прежнюю RED-попытку; текущие результаты берутся из карты доказательств.

HEAD всех принятых проверок: `4de25acbe6d1e8277c30d9e053edd6732557c4e1`. Фактический cwd проверок: `/home/vostrikov/projects/packages/chatom`; `cwd: .` в engine receipts означает этот корень. Dirty digest acceptance-кандидата до интеграции отчёта (не хэш этого документа): `c2544e3fe6bf9334092265106545aa931c4ce407740e6c991c4c6b0033730efb`. Замороженные 28 файлов включают seed отчёта, 13 consumer receipts, `phpunit.xml` и 13 изменений harness/тестов. При U1 все 28 хэшей в MAIN ROOT совпали с frozen snapshot. Отчёт меняет только документ и не меняет проверенный продукт.

В изолированном worktree отчёт отсутствовал. U1 создаёт только `docs/reference/generated/qualification-1.0.0.md`; 13 уже pending файлов сохранены побайтно, их SHA-256 совпадают с frozen snapshot до и после записи. Receipts читаются из MAIN ROOT и не редактируются. После изменения текста общий dirty digest неизбежно отличается; эквивалентность относится к исходникам, тестам, harness, manifests и receipts, а не к байтам старого seed.

Маршрут U1 по контракту: `codex/gpt-6.1-sol/xhigh`. Фактические `CODEX_THREAD_ID` и `CODEX_SESSION_ID`: `01a16142-8310-74d1-b1a8-339f82be9818`. Рабочий каталог U1: `/home/vostrikov/projects/packages/chatom/var/quality/plan5/operator-20261021/p61-fix-worktrees/p61-tmpfs`. Acceptance-команды этим executor не выполнялись; выполнение и регистрация приёмки отчёта V8/V11 относятся к оператору.

Сохранённые исходные dirty digests и область переноса результатов:

| Кандидат | Acceptance dirty digest до интеграции отчёта | Проверки / фактическая эквивалентность |
| :-- | :-- | :-- |
| C0 | `ee8cec3b5ed0898a071c1b99bb1ac4e1ff2a57cd6210aff2eb151f9917bb5b0f` | V5/V6/V7/V10: сохранённый checks.2 на HEAD 4de25acb; последующие изменения harness и тестов не затронули runtime, JS, package inputs, manifests и проверенные архивы/receipts. |
| C1 | `660edd3d93123b894c4a0e8322c70ed215ab93b57e9c4dab2355e8b32b607874` | V13: owning autoload и mutation-report inputs после проверки не менялись; mutation не выполнялась. |
| C2 | `d03d153e985ebeffb5d86154f3151b9be6697b4ade190ba5575f1172dec2d059` | V2: все семь own-vendor suites после meaningful coverage tests; поздняя root skeleton/zone правка не меняет owning suites. Они также заново выполнены в свежем V4. |
| C3 | `c60697254a113a1e11a0512eeb95eaa887251d52b337d9665a17a9e3d3f563b8` | V3: PHP/harness и static/generator inputs совпадают; единственная поздняя правка — точная JSON zone entry нового fixture, отдельно проверенная V12 (45/114). |
| C4 | `c2544e3fe6bf9334092265106545aa931c4ce407740e6c991c4c6b0033730efb` | V1/V4/V9/V12/V14: окончательный 28-file acceptance-кандидат до интеграции отчёта, включая stable-skeleton regression и классификацию zones. |

После HEAD 4de25acb `packages/*/src`, JS и перечисленные package/manifests inputs не менялись. Это проверено адресным чтением git diff и frozen hashes; retained checks не выдаются за новые запуски.

## Фактическое окружение

Профили заданы только для отдельных процессов; глобальные INI и системный PHP не переписывались. Новые V1/V4/V14 используют `/usr/bin/php8.4` через `var/quality/plan5/operator-20261021/php84-quality-bin`. Окружения и candidate diff записаны в `p61-uninstrumented-v1/provenance.json` и `p61-clean-profile-v4/provenance.json` внутри каталога оператора.

| Компонент / область | Факт | Доказательство / ограничение |
| :-- | :-- | :-- |
| Host PHP, noncoverage | 8.4.26; `php84-execution-ini`; PCOV и Xdebug не загружены; PDO mysql/pgsql/sqlite и GD сохранены | V1 provenance; V14 runtime/proof и invocations. Старое `pcov.enabled=0` означало загруженный модуль, это иной профиль. |
| Host PHP, coverage | 8.4.26; `php84-coverage-pcov-only-ini`; PCOV 1.0.12 включён явно (`pcov.enabled=1`), Xdebug исключён | Свежий V4 provenance и native coverage artefacts; неизменный floor 90%. |
| Docker noncoverage PHP | 8.4.26; `chatom-plan5-php8426-uninstrumented-20261022`; image `sha256:6beb8a64477e97582d7fea2c4ba3ee6b342db217a8c94c241f68cd5629e1a720` | PCOV binary установлен, модуль не загружен. Все базовые binary layers image `sha256:ab9620dd6031870fc508517ce0be5fbecf25a3c73c8f253e22d94a30b23df9db` сохранены; добавлен только собственный INI scan profile. |
| Docker coverage/runtime bundle | `chatom-plan5-php8426-20261022`, image `sha256:ab9620dd6031870fc508517ce0be5fbecf25a3c73c8f253e22d94a30b23df9db` | Собран полностью по проектному recipe с PHP_VERSION=8.4.26 и заново собранными модулями PHP. Это квалификация bundle, без доказательства конкретного upstream fix. |
| Composer / Node / pnpm | Composer 2.8.3; Node v24.12.0; pnpm 12.6.0; npm TypeScript consumer 11.6.2 | Composer — реальные PHP receipts; Node/npm — TypeScript receipt; pnpm 12.6.0 зафиксирован seed/handoff оператора, новый отдельный version probe в latest logs не заявляется. |
| SQLite | Host 3.45.1 — исходное измерение `sqlite::memory:` | Latest suites/consumer smokes используют SQLite; отдельная новая SQL version receipt отсутствует. Версия minimal-runtime SQLite отдельно не записана. |
| MySQL V1 | 8.4.13; `mysql:8.4.13@sha256:76f0358884cb92d9a086d24e5671c38048d3fef40f2588703d73eb55392d6b69` | Реальный SELECT @@version и durability variables из latest V1, не прежний 8.4.9. |
| PostgreSQL | `postgres:17`; ранее измерен 17.11 (Debian 17.11-1.pgdg13+2) | Latest V1/V9 подтверждают реальные own `_test` БД/соединения; patch 17.11 измерен в историческом checks2 binary proof, новый version probe не приписывается latest run. |
| Retained V5 / Laravel V6 | Host PHP 8.4.26; Laravel v13.38.0; no-dev / authoritative classmap | Исходные host V5 receipts перечисляют PCOV и Xdebug; их нельзя описывать как поздний clean INI профиль. |
| V5 minimal | Фактический consumer PHP 8.4.16; Laravel v13.38.0 | `php_cli: 8.4.26` — host writer receipt; `evidence.runtime.php: 8.4.16` — отдельный minimal runtime. Без curl/redis/process-runtime requirements самого пакета. |

Runtime proofs: `var/quality/plan5/operator-20261021/p61-uninstrumented-runtime-qualification-proof.json`, `var/quality/plan5/operator-20261021/p61-php8426-runtime-resolution-proof.json`; исторический version probe: `var/quality/plan5/operator-20261021/p61-checks2-actual-db-binary-versions.json`.

Latest V1: `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, пустые `DB_URL`/`DATABASE_URL`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `CONSUMER_PGSQL_DOCKER=1`, `DB_FAST=0`, `DB_TMPFS=1`, `DB_KEEP=0`, `XDEBUG_MODE=off`. Все три root engine используют восемь workers и ту же SQL-семантику/worker safety. Собственные одноразовые БД имеют суффикс `_test`; latest preflight подтверждает configured=actual и SELECT 1: MySQL `chatom_1792632154_2287340_9228_test`, PostgreSQL `chatom_1792632154_2287341_1284_test`; V9 — `chatom_1792632626_2503811_22492_test`.

`DB_TMPFS=1` меняет размещение disposable data, сохраняя обычные durability flags при `DB_FAST=0`; физическая сохранность tmpfs при сбое питания не заявляется. Latest MySQL variables: `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`, `innodb_doublewrite=ON`, `log_bin=1`, redo capacity 104857600, DDL/read threads 4/4. Факт — `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/fd3d065c478104b45c55797759be093987fd580f98d23622075b9e203527d32f.mysql-variables.json`. V12 отдельно доказывает сохранность legacy FAST=0/1 argv, явного TMPFS=0 и нормальных флагов TMPFS=1 для обеих серверных СУБД.

## Текущие gates и исходные engine receipts

Во всех строках ниже — фактический numeric exit 0, проверены JSON evidence и SHA-256 сырого лога по карте. Числа тестов берутся из JUnit/итогов команд; V3/V7 и type analysis не выдаются за zero-test suite PASS. Для V4 статус относится к line coverage вместе с обязательным полным V14.

**V1 — GREEN: 3 × 4400 cases, 8 workers/engine, 0 errors/failures; skips и assertions ниже.**

Команда: `scripts/t all`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C4; exit **0**. UTC: `2026-10-22T01:22:34.628748+00:00` → `2026-10-22T01:25:15.677569+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/V1.json`; raw log: `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/V1.log`; log SHA-256: `e26af9b8b222c64381a40981228e13f993cabdaf77a9c4a3eb83f85e96a90800`.

**V2 — GREEN: семь собственных vendors; 980 passed, 2 profile skips, 3737 assertions; package dependency analysis завершён.**

Команда: `bash scripts/test-packages.sh`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C2; exit **0**. UTC: `2026-10-22T00:11:04.888906+00:00` → `2026-10-22T00:12:46.716972+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualified-v2/V2.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualified-v2/V2.log`; log SHA-256: `c1cb44c87de8d5ac0b43fe253346d518520e5f9a0ff1ccc931a5687c939b86d8`.

**V3 — GREEN: весь точный static/generator chain; Pint passed, PHPStan без ошибок, Rector dry-run clean; config-schema 1 test / 2 assertions.**

Команда: `composer lint:check && composer analyse && composer refactor:check && composer test:contracts && composer test:error-codes && php scripts/generate-api-reference.php --check && php scripts/generate-schema-migrations.php --check && php scripts/generate-node-manifest.php --check && composer test:config-schema && composer test:pipelines-doc && composer test:data-model-doc && php scripts/docs/sync-package-docs.php --check && php scripts/docs/generate-commands-reference.php --check && composer test:perf-envelope`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C3; exit **0**. UTC: `2026-10-22T01:03:22.191515+00:00` → `2026-10-22T01:03:32.373557+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-skeleton-v3/V3.json`; raw log: `var/quality/plan5/operator-20261021/p61-skeleton-v3/V3.log`; log SHA-256: `2cde5e0207660cb569991d0cd623cd7a04245a978f92f94cd8cff982c07dce35`.

**V4 — GREEN с оговоркой V14: свежие 5382 cases / 8 suites, 0 errors/failures, 18940/21005 = 90.169%; исходный type warning не считается полным type PASS.**

Команда: `composer test:coverage && composer test:types`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C4; exit **0**. UTC: `2026-10-22T01:12:57.306219+00:00` → `2026-10-22T01:27:19.030459+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-clean-profile-v4/V4.json`; raw log: `var/quality/plan5/operator-20261021/p61-clean-profile-v4/V4.log`; log SHA-256: `018686f29387afedf80cc757e84b09e192536d076479f30dc79d53d4347c8941`.

**V5 — GREEN: все 11 positive cells, включая 2 PostgreSQL и 1 minimal; 11 фактических receipts.**

Команда: `bash scripts/test-consumer-install.sh`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C0; exit **0**. UTC: `2026-10-21T22:38:03Z` → `2026-10-21T22:48:02Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V5.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V5.log`; log SHA-256: `b7c6db8a14c55e4c8482343923e5b7b607b9d2e76e9ef5aa8bc03e99dacc53ba`.

**V6 — GREEN: quality:js и оба реальных packed reference consumers; 2 receipts; фактические JS coverage ниже.**

Команда: `pnpm quality:js && composer test:typescript-consumer && composer test:laravel-consumer`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C0; exit **0**. UTC: `2026-10-21T22:48:02Z` → `2026-10-21T22:49:22Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V6.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V6.log`; log SHA-256: `169267b050a75f5728769e5f733e7b9b7016707154b7d662605f05ceab0a5744`.

**V7 — GREEN: seed существовал; пустой лог и exit 0 относятся только к test -f, не к приёмке содержания U1.**

Команда: `test -f docs/reference/generated/qualification-1.0.0.md`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C0; exit **0**. UTC: `2026-10-21T22:49:22Z` → `2026-10-21T22:49:22Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V7.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V7.log`; log SHA-256: `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.

**V9 — GREEN: own attachments vendor; реальная PostgreSQL locked-row/blob race с двумя соединениями, 1 test / 9 assertions / 0 skips. Wrapper workers=12.**

Команда: `scripts/t pgsql -p attachments tests/Feature/AttachmentSweepPostgresRaceTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C4; exit **0**. UTC: `2026-10-22T01:30:26.600467+00:00` → `2026-10-22T01:30:32.476136+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualified-runtime-v9/V9.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualified-runtime-v9/V9.log`; log SHA-256: `0c9d63f26817e805524314647dc74ed29f1de2ea2dd5b42b50086b78f6d8a7f2`.

**V10 — GREEN: 3 tests / 65 assertions / 0 skips после новых V5/V6 outputs; strict receipt guards.**

Команда: `vendor/bin/pest tests/Consumers/Laravel/LaravelReferenceConsumerTest.php tests/Consumers/TypeScript/TypeScriptReferenceConsumerTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C0; exit **0**. UTC: `2026-10-21T22:49:29Z` → `2026-10-21T22:49:29Z`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/artifacts/evidence/V10.json`; raw log: `var/quality/plan5/operator-20261021/p61-qualification3-before-supplements/checks/V10.log`; log SHA-256: `a6425c9ddbdd51ee06dc7dfa577620bf0f0f0d883539e14b56210f1271e4d663`.

**V12 — GREEN: syntax + 45 tests / 114 assertions, включая stable-skeleton regression (23 assertions) и существующий ZonesMap.**

Команда: `bash -n scripts/db-test-env.sh scripts/test-db.sh && vendor/bin/pest tests/Unit/Quality/DbTestEnvironmentTest.php tests/Unit/Quality/TestRunnerTest.php tests/Unit/Quality/CiDbWorkersTest.php tests/Unit/Quality/RootTestSkeletonTest.php tests/Arch/ZonesMapTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C4; exit **0**. UTC: `2026-10-22T01:10:22.010215+00:00` → `2026-10-22T01:10:23.927152+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-skeleton-zones-v12/V12.json`; raw log: `var/quality/plan5/operator-20261021/p61-skeleton-zones-v12/V12.log`; log SHA-256: `7af0d0d2620c8bf6238c12523237734c6e8136f277d98e49fe03057215da3df3`.

**V13 — GREEN: 28 tests / 145 assertions; own-vendor bootstrap + mutation-report regressions; mutation не запускалась.**

Команда: `vendor/bin/pest tests/Unit/Quality/MutationAutoloadTest.php tests/Unit/Quality/MutationReportTest.php`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C1; exit **0**. UTC: `2026-10-21T23:34:33.663980+00:00` → `2026-10-21T23:34:34.328768+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-final-v13-bootstrap/V13.json`; raw log: `var/quality/plan5/operator-20261021/p61-final-v13-bootstrap/V13.log`; log SHA-256: `4db345b2ca815bfe730a4024717b35f38afb401721647f6510d249f994b86199`.

**V14 — GREEN: actual composer test:types; все 1113 eligible files возвращены родителю ровно один раз; 99.93% JSON (99.9% CLI), min 99.5, 0 warnings/errors.**

Команда: `python3 var/quality/plan5/operator-20261021/p61-type-coverage-complete.py`. Cwd: `/home/vostrikov/projects/packages/chatom`. Кандидат C4; exit **0**. UTC: `2026-10-22T01:36:10.665050+00:00` → `2026-10-22T01:36:17.493287+00:00`.

Engine evidence: `var/quality/plan5/operator-20261021/p61-complete-types-v14/V14.json`; raw log: `var/quality/plan5/operator-20261021/p61-complete-types-v14/V14.log`; log SHA-256: `58594193c3f385210d0f7bad412f5b699d8659c0848aab422f41eec2131f7fdd`.

V9 не входил в root/default-package SQLite как выполненная PostgreSQL race: owning SQLite suite его пропускал. Свежий V9 выполнен на квалифицированном PHP 8.4.26 image. V10 guards также покрыты latest root V1; отдельный сохранённый receipt 3/65 остаётся фактом собственного запуска.

V12 новый fixture исключает mutable vendor bootstrap/cache до обхода, сохраняет стабильные skeleton files и создаёт пустой bootstrap/cache; public signatures и worker safeguards сохранены. `tests/zones.json` получил только точную консервативную database classification этого fixture, validator не менялся. V13 выбирает coherent own Composer class/function loader для package coverage, отказывает при missing own vendor/foreign path, сохраняет root branch, prepend once и shared dev mappings. Stale own-vendor autoload исправлялся без смены lock policy.

Meaningful coverage regressions — 78 tests / 274 assertions: SQL catalog identity/parser, query-plan traversal/decoding, MySQL worker DB safety и durable webhook idempotency/space isolation. Это изменения тестов, без runtime rewrite, excludes или ослабления floor; proof `var/quality/plan5/operator-20261021/p61-coverage-behavior-integration-proof.json`, actual focused logs — `var/quality/plan5/operator-20261021/p61-focused-behavior-coverage/`. Неудачный aggregation helper `p61-focused-behavior-coverage.exit.json` имел exit 1 и не является PASS всей coverage.

## Фактические counts и line coverage

| V1 engine | Workers | Cases | Passed | Skipped | Assertions | Errors / failures | Actual JUnit |
| :-- | :-- | :-- | :-- | :-- | :-- | :-- | :-- |
| sqlite | 8 | 4400 | 4263 | 137 | 19716 | 0 / 0 | `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/db/sqlite-junit.xml` |
| mysql | 8 | 4400 | 4328 | 72 | 19496 | 0 / 0 | `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/db/mysql-junit.xml` |
| pgsql | 8 | 4400 | 4371 | 29 | 19736 | 0 / 0 | `var/quality/plan5/operator-20261021/p61-uninstrumented-v1/db/pgsql-junit.xml` |

Skipped cases — профильные пропуски конкретного engine; точные названия и сообщения сохранены в соответствующем JUnit. Они не прибавляются к passed. SQLite использует host PHP, серверные engines — own Docker runtime. Ни progress counters, ни старое число 4399 не используются как итог.

| Свежая V4 suite | Cases | Passed | Skipped | Assertions | Actual JUnit |
| :-- | :-- | :-- | :-- | :-- | :-- |
| root | 4400 | 4263 | 137 | 19716 | `var/coverage/root/junit.xml` |
| attachments | 97 | 96 | 1 | 407 | `var/coverage/attachments/junit.xml` |
| core | 558 | 558 | 0 | 1663 | `var/coverage/core/junit.xml` |
| forum | 38 | 37 | 1 | 144 | `var/coverage/forum/junit.xml` |
| poll | 43 | 43 | 0 | 172 | `var/coverage/poll/junit.xml` |
| testkit | 4 | 4 | 0 | 14 | `var/coverage/testkit/junit.xml` |
| voice-message | 46 | 46 | 0 | 556 | `var/coverage/voice-message/junit.xml` |
| webhooks | 196 | 196 | 0 | 781 | `var/coverage/webhooks/junit.xml` |

Объединённый `var/coverage/junit.xml`: **5382 cases, 5243 passed, 139 skipped, 23453 assertions, 0 errors/failures**. Own-vendor V2 даёт те же семь package counts: attachments 96 passed / 1 PostgreSQL-race skip, forum 37 passed / 1 MySQL-parent-guard skip; остальные package suites без skips. V9 отдельно закрывает PostgreSQL race, root MySQL V1 исполняет соответствующий серверный профиль.

| PHP package | Covered / total executable lines | Факт merged Clover |
| :-- | :-- | :-- |
| core | 12572/13620 | 92.305% |
| attachments | 599/655 | 91.450% |
| forum | 2814/3003 | 93.706% |
| poll | 406/458 | 88.646% |
| testkit | 932/1528 | 60.995% |
| voice-message | 204/213 | 95.775% |
| webhooks | 1413/1528 | 92.474% |

Native merge `var/coverage/clover.xml`: **18940/21005 = 90.169%**, неизменный общий floor **90.0%**. Это общий порог, отдельный testkit 932/1528 не описывается как 90% package PASS. Fresh `var/coverage/identity.json`: fingerprint `40208762c6d35b08ea48c515483dfdae8f5bd60d3128292aeaa8403afc46e722`, initialSuiteExit=0, tests=5382, parts=8. Raw `coverage.php`, per-suite JUnit/phpunit config/test-root и merged identity/Clover сохранены в `var/coverage/`; завершение подтверждено latest V4 log, а не прогрессом.

Полные **1129 XML** сохранены lossless в `var/quality/plan5/operator-20261021/p61-final-qualified-coverage-xml.tar.gz`, SHA-256 `9cb947d834ce5e4b4380496525d96589073282558abfb22bc2910765d9e22210` (U1 сверил фактический архив). Все file SHA-256 перечислены в `var/quality/plan5/operator-20261021/p61-final-qualified-coverage-xml-archive-proof.json`; audit подтверждает полный набор. Это текущий архив; прежний `p61-qualified-coverage-xml.tar.gz` относится к прежнему кандидату.

## Полное type coverage: отдельное строгое V14

Оригинальный current V4 command `composer test:coverage && composer test:types` действительно завершился exit 0. Однако его type log содержит `PHP Warning: foreach() argument must be of type array|object, null given` в `vendor/pestphp/pest-plugin-type-coverage/src/Analyser.php:140`. Этот вызов оставлен исторически неполным; его exit 0 не доказывает, что родитель получил все результаты. Line coverage от него независима.

V14 реально вызвал `composer test:types` на C4 через `python3 var/quality/plan5/operator-20261021/p61-type-coverage-complete.py`. Все три команды штатного script и `/usr/bin/php8.4` сохранены; добавлен только поддерживаемый JSON reporter последнего вызова:

1. `/usr/bin/php8.4 vendor/bin/phpstan analyse --configuration=phpstan.public.neon.php --no-progress`

2. `/usr/bin/php8.4 scripts/quality-policy.php --mode=public-types`

3. `/usr/bin/php8.4 vendor/bin/pest --type-coverage --min=99.5 --no-cache --type-coverage-json=/home/vostrikov/projects/packages/chatom/var/quality/plan5/operator-20261021/p61-types-complete-data/type-coverage.json`

Фактические `proof.json` и JSON reporter: **1113 eligible, 1113 parent-returned, 0 missing, 0 duplicates, 0 warnings/errors**, JSON total **99.93%**, CLI **99.9%**, unrounded mean **99.93261455525607**, min **99.5%** неизменен. Eligible Finder/config/trait exclusions штатные; sharding/skip/cache waiver не применялись, `--no-cache` сохранён. Host runtime 8.4.26 без загруженных PCOV/Xdebug; PDO mysql/pgsql/sqlite сохранены. U1 сверил равенство множеств eligible/returned и JSON/log SHA.

Файлы: `var/quality/plan5/operator-20261021/p61-types-complete-data/proof.json`, `var/quality/plan5/operator-20261021/p61-types-complete-data/types.log`, `var/quality/plan5/operator-20261021/p61-types-complete-data/type-coverage.json`, `var/quality/plan5/operator-20261021/p61-types-complete-data/eligible.json`, `var/quality/plan5/operator-20261021/p61-types-complete-data/invocations.jsonl`, `var/quality/plan5/operator-20261021/p61-types-complete-data/runtime.json`. JSON SHA-256 `cf851cac18fa5ba43ec28376d436927d9c11e709c07d78a7614bcc5016c368c7`; raw type log SHA-256 `ed4b1865c39d41d2d1743d6a8d3bce611849fbea20dac55b6170abaeee672564`. Полнота V14 закрывает то же обязательство V4 на неизменном кандидате без повторения coverage.

## JavaScript и packed reference consumers

V6 выполнил всю цепочку `quality:js`: build, lint, typecheck, lint:packages, knip, bundle graph, public types, coverage; затем оба consumer scripts. Фактический сводный артефакт `coverage/packages.json` содержит следующие проценты (lines / statements / functions / branches).

| JS package | Runtime files | Фактические % L / S / F / B | Floor % L / S / F / B |
| :-- | :-- | :-- | :-- |
| core | 103 | 95.3 / 95.3 / 96.71 / 88.49 | 90 / 90 / 90 / 85 |
| attachments | 8 | 98.86 / 98.86 / 100 / 85.98 | 80 / 80 / 80 / 75 |
| voice-message | 4 | 99.57 / 99.57 / 100 / 96.4 | 80 / 80 / 80 / 75 |
| poll | 4 | 96.96 / 96.96 / 100 / 91.11 | 80 / 80 / 80 / 75 |
| forum | 19 | 93.94 / 93.94 / 91.02 / 76.76 | 80 / 80 / 80 / 75 |
| testkit | 1 | 98.12 / 98.12 / 88.88 / 89.65 | 80 / 80 / 80 / 75 |

Пороги и source/test/config bindings задаёт `scripts/js-quality.mjs`; исходники JS и конфигурация после V6 не менялись. TypeScript receipt подтверждает ESM/core single instance, UX02 reconnect/retry/revoke/gap/two devices, UX03 store isolation, UX04 forum flows, **13 subpath bundles без violations**, пять реальных npm-pack archives. Laravel receipt подтверждает optional-absent install, UX01 PHP/HTTP send/history, UX03 две изолированные connections, UX05 custom identity/model/policy/driver/pipe, cached config/routes и установку core из zip. Это реальные consumer reports, не подмена root suite.

## Все 11 consumer cells и 13 outputs

Все 11 положительных строк из `tests/Consumer/matrix.json` реально выполнены V5 между 2026-10-21T22:38:03Z и 22:48:02Z. Две PostgreSQL строки и отдельный minimal runtime не пропущены. Все строки установили Laravel v13.38.0 / core 1.0.0; host receipt writer PHP 8.4.26 / Composer 2.8.3, фактический minimal PHP указан отдельно. Каждая receipt содержит archive-check ok (885 core files), real smoke, no-dev/authoritative runtime, source/archive hashes и status green. Это outputs конкретного C0 запуска, перенесённые только в пределах неизменных runtime/package/archive inputs.

Каждое имя ниже находится в `tests/Consumer/receipts/`; все строки связаны с raw V5 log, указанным в gate V5. UTC observed_at, actual runtime, smoke и SHA сверены с реальными JSON; хэши 13 outputs совпадают с frozen candidate.

| Receipt V5 | Профиль | DB / actual runtime | Observed UTC | Факт smoke |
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

Retained V5 log также содержит 11 `Undefined array key 3` warnings из command-line receipt bookkeeping; exit 0, архивы и реальные smokes сохранены. Этот запуск не называется warning-free. Поздний strict V14 относится к type completeness и не переписывает consumer log.

| Output V6 | Observed UTC | Runtime | Фактическая команда / доказательство |
| :-- | :-- | :-- | :-- |
| `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json` | `2026-10-21T22:48:57+00:00` | v24.12.0 | GREEN; `scripts/test-typescript-reference-consumer.sh`; raw V6 log |
| `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json` | `2026-10-21T22:49:22+00:00` | PHP 8.4.26 | GREEN; `scripts/test-laravel-reference-consumer.sh`; raw V6 log |

Всего **13 outputs**. `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json` имеет `p09_core_match=true` и совпадает с V5 core-cell по source SHA и zip SHA; V10 реально проверил strict guards после этих outputs (3/65), latest V1 повторно их покрыл. U1 receipts не создавал и не правил.

Общий core source SHA-256 всех PHP cells и Laravel reference: `cad88db28e6b2031bb6f727cc5a2471f95873c5ca9816a8996fda100a10c9cb4`. Core zip SHA-256: `6543353fb01155ec192d5dc0be519b22941fd25cac71b25504c874fc8742c216`.

Все реальные archives из `var/consumer-artifacts/` и `var/npm-pack/` проверены U1 против `artifact_sha256` каждой из 13 receipts; расхождений нет. Полный набор hashes:

| Локальный архив | SHA-256 |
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

| Сохранённый output | SHA-256 frozen receipt |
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

## История RED, неполных попыток и исправлений

Первый прогон `cnd-20261021T205216Z-b20ea9`, `checks.1`, выполнялся на HEAD
`621b012de3994f4a00035a823aa7d11078106de0` и завершился RED. Исходные JSON
evidence и логи сохранены в
`var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V1.json`;
предыдущий blocked executor.2 — в
`var/quality/plan5/operator-20261021/p61-blocked-checkfix-before-integration/reports-executor.2.json`.
Ни один результат первого прогона не переносится в PASS текущего кандидата.

| Исторический gate | Exit первого прогона | Сохранённый лог |
|:--|--:|:--|
| V1 | 2 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V1.log` |
| V2 | 2 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V2.log` |
| V3 | 2 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V3.log` |
| V4 | 1, coverage-процесс остановлен оператором после RED V1; type coverage не запускался | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V4.log` |
| V5 | 0 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V5.log` |
| V6 | 1; остановлен на lint, reference-команды V6 не запускались | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V6.log` |
| V7 | 0 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V7.log` |
| V9 | 0 | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V9.log` |
| V10 | 0; reference outputs V6 оставались от прежних прогонов | `var/quality/plan5/operator-20261021/p61-initial-g7-live-snapshot/V10.log` |

Интегрированы отдельные owning fix-коммиты:

| Владелец | Коммит | Изменение |
|:--|:--|:--|
| P3.7 | `abc217417197ac41e2055b8126a615d939180074` | Offline install, отложенная reconciliation registry, 20 config sections и Rector |
| P3.8 | `66789d97a6fca465ba483bbe558962d069387072` | Harness, readers пакетных metadata, schema fingerprint/journal и Rector |
| P4.2 | `97fcc797fa222df000a0721a5cf748fd656b8773` | Скобки в восьми void callbacks для ESLint |
| P5.4 | `d8d23cce0b0c242bf28d40da30c7ba6d82f93d8a` | Каноническое имя voice-message в README |
| P2.8 | `9549725edd3c9f82ae02b1a17b69d33b83212927` | Инвентаризация таблиц spike ограничена текущей MySQL worker DB |
| P3.8 | `4de25acbe6d1e8277c30d9e053edd6732557c4e1` | Проверка PostgreSQL preload перед созданием optional metrics extension и очистка только подтверждённых backend-процессов текущего run/БД |

Оператор зафиксировал интеграцию и зелёную адресную диагностику в
`var/quality/plan5/operator-20261021/p61-fixes-integrated.json`
и
`var/quality/plan5/operator-20261021/p61-owning-fix-commits-proof.json`.
Локальные ignored locks провалидированы без изменения manifests/vendors
(`var/quality/plan5/operator-20261021/p61-local-lock-refresh.json`);
обновление собственного test image сохранено в
`var/quality/plan5/operator-20261021/p61-project-test-image-promotion-proof.json`.

Вторая попытка, `checks.2` на `d8d23cce`, также завершилась RED. Её фактические
JSON, логи и JUnit трёх СУБД сохранены в
`var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/`.
Ниже указаны только действительно повторённые тогда команды; сохранённые
зелёные результаты `checks.1` не выдаются за новые запуски.

| Исторический gate `checks.2` | Exit / ограничение | Сохранённый лог |
|:--|:--|:--|
| V1 | 1; локализованы failures: SQLite — 1, MySQL — 4, PostgreSQL — 8 | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V1.log` |
| V2 | 0 на прежнем кандидате | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V2.log` |
| V3 | 0 на прежнем кандидате | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V3.log` |
| V4 | 1; оператор остановил только собственный coverage-процесс после известных root failures; type coverage не запускался | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V4.log` |
| V6 | 1; Laravel reference отказал из-за несовпадения нового core archive со старой receipt V5 | `var/quality/plan5/operator-20261021/p61-checks2-before-additional-fixes/V6.log` |

Во второй попытке V5 не выполнялся заново: его сохранённый JSON относился к checks.1 / HEAD 621b012d. Дополнительные owning fixes включали bounded MySQL worker DB scoping, PostgreSQL preload/owned backend cleanup и документацию; текущие V5/V6/V10 затем реально обновлены на 4de25acb. Исторические preparation diagnostics (PostgreSQL — 32/342 + 1 profile skip, MySQL — 4/327 при 8 workers, docs/glossary — 5/39) не подменяют текущие acceptance gates. Их доказательства остаются в `var/quality/plan5/operator-20261021/p61-additional-owning-fixes-integration-proof.json`, `p61-additional-pgsql.exit.json`, `p61-additional-mysql.exit.json`, `p61-additional-docs.exit.json` и `p61-additional-format-ast-proof.json` в том же каталоге. Причина самого первого MySQL падения не установлена; OOM ему не приписывается.

Дальнейшие реальные ограничения и их статус:

- Первоначальный XML merge с memory limit 1G завершился OOM; Sol изменил именно owning coverage process на 2G. Это отдельный подтверждённый OOM, не объяснение native worker fault.
- Stale own-vendor autoload и смешение root Composer function files с own Testbench вызвали package coverage bootstrap failure. Исправлен owning loader; root suite не подменяет семь package vendors, V13/V2 и свежий V4 подтверждают результат; lock policy не менялась.
- Фактические 18838/21005 = 89.683% были ниже неизменного floor 90% и остались RED. Meaningful tests дали новые наблюдения без excludes/threshold waiver. Неудачный focused coverage helper exit 1 сохранён отдельно.
- Прежняя coverage попытка встретила XML ENOSPC: `var/quality/plan5/operator-20261021/p61-qualified-v4.enospc-observation.json` фиксирует пустой original exit receipt; числовой exit задним числом не выводится. Прежний кандидат был принят только через проверенное equivalent aggregation continuation: все восемь raw suites / 5381 cases, native merge 90.169% и types CLI 99.9%, exit 0 продолжения. Это не exit исходной ENOSPC команды и не новый C4 V4.
- До skeleton change исходные raw/Clover/JUnit/identity сохранены lossless в `var/quality/plan5/operator-20261021/p61-v4-accepted-before-skeleton.tar.gz` (SHA-256 `4ddd487e6ba3f2757c47c2c2896b3ad296fbcb10c54f5d06302c0beed11813f2`) и per-file proof `var/quality/plan5/operator-20261021/p61-v4-accepted-before-skeleton-archive-proof.json`; прежние 1129 XML — в `p61-qualified-coverage-xml.tar.gz` с прежним archive proof. Эти архивы не переименованы в свежие доказательства.
- Native PHP 8.4.25 worker exit 139 воспроизводился даже при PCOV enabled=0. Kernel подтвердил native PHP fault; точная причина не установлена. Причинность PCOV/GD/mysqlnd или конкретного upstream PHP fix не доказана подходящим crashed stack.
- Proper rebuilt PHP 8.4.26 bundle и здоровый MySQL 8.4.13 — фактическое окружение квалификации. Один pre-fix 8.4.26 run не имел 139, но получил strict MySQL copy warning и exit 1 из-за исчезающего temporary vendor bootstrap/cache файла. Bounded stable-skeleton copy fix исключает mutable cache до traversal и сохраняет стабильные файлы/public signatures; после изменения fingerprint потребовался новый полный V4.
- Новый fixture сначала не был классифицирован существующим ZonesMap. Добавлена только его точная database entry; validator сохранён. Неудачный `p61-skeleton-v4` ограниченно остановлен SIGTERM только собственного leaf после известной ZonesMap ошибки, actual exit 1, не PASS. Другой SQLite fork run потерял `w0.ok`; принадлежность ближайшего kernel PID этому worker не доказана, ближайший export не является stack.
- Оценка прежнего Docker PCOV как отсутствующего была ошибочна: PCOV=0 означает загруженный модуль. Текущие execution profiles действительно исключают модуль. Обе clean-profile fork probes под strace (по 1 test / 8 assertions, 0 SIGSEGV) — только диагностика, не acceptance и не доказательство причинности.
- Full GDB diagnostic содержал 4400 cases, не exit 139, но один verbosity-output assertion failure из-за `--verbose`; он остаётся RED. Latest обычный V1 без GDB/verbose имеет actual exit 0 по всем трём engines.
- Свежий current V4 имеет полные восемь suites / 5382 cases и настоящий exit 0; его original partial type warning сохранён. Строгий полный V14 на том же C4 кандидате закрывает 1113/1113 результатов и 99.93% без PHP warning. Переатрибуции старых failed/incomplete команд в PASS нет.

## Пакеты кандидата

Composer-версии взяты из `composer.json` → `extra.chatom.packages`, npm-версии —
из `packages/<slug>/package.json`. У всех семи Composer-пакетов заголовок
CHANGELOG — `1.0.0 - Unreleased`. Это версии кандидата; публикация не выполнялась.

| Пакет | Composer | npm | Версия |
|:--|:--|:--|:--|
| core | `axiomasoft/chatom` | `@axiomasoft/chatom` | 1.0.0 |
| attachments | `axiomasoft/chatom-attachments` | `@axiomasoft/chatom-attachments` | 1.0.0 |
| forum | `axiomasoft/chatom-forum` | `@axiomasoft/chatom-forum` | 1.0.0 |
| poll | `axiomasoft/chatom-poll` | `@axiomasoft/chatom-poll` | 1.0.0 |
| testkit | `axiomasoft/chatom-testkit` | `@axiomasoft/chatom-testkit` | 1.0.0 |
| voice-message | `axiomasoft/chatom-voice-message` | `@axiomasoft/chatom-voice-message` | 1.0.0 |
| webhooks | `axiomasoft/chatom-webhooks` | — | 1.0.0 |

## Приёмка отчёта оператором

U1 завершил только интеграцию фактических доказательств в документ. В MAIN ROOT все 28 frozen files совпали до записи, все 12 JSON exit/log bindings проверены, current JUnit counts и Clover прочитаны, strict type eligible/results и SHA сверены, все 13 receipt hashes и их реальные archive hashes совпали. В worktree сохранены 13 прежних pending файлов; новый путь только один.

Первый операторский V11 на исходном документе завершился RED: exit 1, 4 passed / 1 failed / 39 assertions; единственное замечание G06 относилось к формулировке описания сборки PHP в строке 38. Формулировка исправлена на «модули PHP», validators и все G7 proof facts сохранены. Исходный RED: `var/quality/plan5/operator-20261021/p61-u1-initial-v11/V11.json` и `var/quality/plan5/operator-20261021/p61-u1-initial-v11/V11.log`; исправление текста само по себе не устанавливает результат следующего операторского V11.

**Процедура V8:** оператор вручную сверяет финальный документ с командами, окружениями, original candidates/scoped equivalence, raw logs/JUnit, coverage/types, 11 consumers/13 outputs и отсутствием product source changes после интеграции U1.

**Команда V11:** оператор выполняет `vendor/bin/pest tests/Consumers/Docs/DocsClaimGateTest.php tests/Arch/GlossaryTest.php` на интегрированном финальном документе. Тексты обоих validators и их substantive rules прочитаны; existing negative controls не изменены. Команда должна действительно исполнить ненулевые docs-claim/glossary tests, проверить public links и retired terms. U1 её не запускал и результата не заявляет.

Все ignored local evidence paths в этом документе приведены inline code. Новых публичных Markdown links на ignored artifacts нет. Результаты приёмки отчёта V8/V11 оператор регистрирует отдельно в каноническом planner. U1 не выполнял эти проверки и не заявляет их успешного завершения. Commit SHA и последующие R11/P6.2 и R12/P6.3 не входят в выполненную U1 работу; сведения о будущих этапах относятся к срезу создания отчёта от 2026-10-22.
