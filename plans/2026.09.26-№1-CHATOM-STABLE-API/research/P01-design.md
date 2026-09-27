# P01 — implementation dossier (дизайн 2026-09-26)

Нормативное приложение к `phases/P01/P01.md` и `P01.1`–`P01.5` по стандарту детализации
(`plan.md` §Rules). Исполнитель читает: свой item → §1 → §2 → §3 → свою секцию §4 →
`artifacts/P01-design/examples.md` (скелеты). Всё, что здесь названо фактом, получено командой
на коммите `18fdea8` (см. «Воспроизвести»); `VERIFY-AT-EXEC` — факт, который можно проверить
только в окружении исполнения, с предписанной реакцией на каждый исход.

## 0 Self-check (тест самодостаточности)

| Вопрос | Ответ |
|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Пакеты, провайдеры, таблицы, маршруты, события, команды, publish tags, нарушения namespace, использование удалённых API PHPUnit 13 — §3. Исключения помечены `VERIFY-AT-EXEC` (§1, §4) с реакцией. |
| Какие решения остаются исполнителю? | Нет. Развилки решены в §5 (D-P01-01…D-P01-12). Классификация падений — по playbook §4. |
| Чем доказывается готовность? | Validation items (точные команды) + ожидаемые значения из §3 (например, 47 маршрутов, 21 wire-тип, 37 нарушений namespace). |

## 1 Окружение исполнения

- P01.1 создаёт `tools/testing/php/Dockerfile` из `artifacts/P01-design/code/env/Dockerfile`.
  Это отдельный тестовый образ с `zip intl bcmath pdo_pgsql pdo_mysql pcov`, libpq/libzip/libicu и Composer;
  P00 measurement Dockerfile не используется для PG/MySQL acceptance. `docker build --build-arg PHP_VERSION=8.4 -t chatom-test-php84 tools/testing/php`;
  PHP 8.5 — тот же рецепт с `PHP_VERSION=8.5`, тег `chatom-test-php85`.
- Docker доступен при remediation 2026-09-27. Preflight исполнения: `docker version`;
  если daemon недоступен — исправить окружение до suites. Не делать вывод о текущем доступе из исторического P00 capture.
- Канонический исполнимый wrapper — `artifacts/P01-design/code/scripts/db-test-env.sh`,
  preflight — соседний `db-preflight.php`; P01.1 переносит оба в `scripts/` без смены поведения.
  Только собственная bridge network, aliases postgres/mysql, внутренние 5432/3306, без host ports/bind mounts БД;
  IDs собираются самим wrapper; cleanup удаляет только их и свою сеть (включая собственные anonymous DB volumes).
  Из корня checkout после сборки обоих PHP images:

```bash
set -euo pipefail
source scripts/db-test-env.sh
trap db_cleanup EXIT
db_setup
db_use pgsql
PHP84 php -v
PHP84 php vendor/bin/pest
PHP85 php vendor/bin/pest
db_use mysql
PHP84 php vendor/bin/pest --log-junit=var/mysql84.xml
PHP85 php vendor/bin/pest --log-junit=var/mysql85.xml
```

  Для запуска прямо design-рецепта source заменяется на
  `source plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P01-design/code/scripts/db-test-env.sh`.
  Параметры **до source**: `PHP84_IMAGE`, `PHP85_IMAGE`, `PG_IMAGE=postgres:17|18`, `MYSQL_IMAGE=mysql:8.4|9.7`;
  каждый matrix cell — отдельный вызов setup/cleanup. `db_setup` сам определяет TEST_NETWORK и все identity vars,
  создаёт обе DB с новым `chatom_<run>_test`, ждёт health. `db_use` меняет только driver/alias/internal port.
  PHP84/PHP85 — Bash functions, без `$` и без post-image `-e`; аргументы — полноценная команда (`php …`, `composer …`).
  Каждый вызов запускает `php scripts/db-preflight.php` (или design-путь) в том же контейнере с теми же DB_* перед командой:
  все реальные PDO drivers → configured identity → SELECT 1 → actual `_test` DB = configured DB. Ошибка прекращает запуск.
  CI на host runner использует job DB_HOST=127.0.0.1 и опубликованный service port; это отдельная топология от local bridge,
  но **тот же файл preflight**, явный шаг до любого DB suite и до known-red suppression (§23 examples).
- P01.5 создаёт `scripts/check-clients.sh` из design `code/scripts`: npm install → build строго
  `client vue poll voice forum react widget playground` → typecheck → test. check-affected и CI P01.4 вызывают ровно его.
  Проверка чистого checkout на Node 22/24 включает resources/contracts fixtures; до команды нет ни одного clients/*/dist.
  В P02.7 один общий entrypoint переводится на pnpm topological build; build остаётся перед проверками.
- `composer.lock` и `clients/package-lock.json` в `.gitignore` (факт) — каждая установка это
  `composer update`/`npm install`; версии фиксировать выводом `composer show` в Completion Notes.

## 2 Карта кода

| Файл | Что сейчас | Кто меняет |
|:--|:--|:--|
| `composer.json` | `php ^8.3`; dev: pest `^4.0`, type-coverage `^4.0`, testbench `^9\|^10\|^11`, phpstan `^2.0`, larastan `^3.0`; path-repo `packages/*` с `options.versions` (все `0.5.0`); scripts `test`, `analyse`, `check` … | P01.1, P01.2, P01.3, P01.5, P01.4 (scripts) |
| `packages/<p>/composer.json` ×9 | `php ^8.3`, `illuminate/* ^11.0\|^12.0\|^13.0`; нет `require-dev`, `scripts`, `autoload-dev`; `extra.laravel.providers` | P01.1 (constraints), P01.2 (dev/scripts), P01.3 (`extra.chatom.owns`) |
| `packages/full/composer.json` | metapackage без `php` | никто |
| `phpstan.neon` | level 6, paths: core/poll/forum/voice; `reportUnmatchedIgnoredErrors: true`; 1 ignore (`HasChatomPanel`) | P01.1 |
| `phpunit.xml` | suites Unit/Feature/Performance/Arch/Consumers; `<source>` = core/src; SQLite `:memory:` | P01.5 (suite Golden) |
| `tests/TestCase.php` | Orchestra TestCase, 9 провайдеров, `defineEnvironment` → `TestDatabaseGuard` | не менять |
| `tests/Support/Database/TestDatabaseGuard.php` | драйверы только `sqlite`/`pgsql`; `ALLOWED_HOSTS = [127.0.0.1, localhost, ::1, pgsql, postgres]`; destructive-guard только pgsql | P01.4 |
| `tests/Arch/Support/ArchitectureGateScanner.php` | `COMPANION_PREFIXES`, `IMPLEMENTER_PUBLIC_PREFIXES` (ADR-0004), сканеры принимают корень | не менять (P01.3 рядом) |
| `tests/Arch/ArchitectureGatesTest.php` | фикстуры `tests/Arch/fixtures/gates/*` через `p09ArchitectureFixtures()` | образец для P01.3 |
| `tests/Fixtures/Contracts/WireNormalizer.php` | нормализатор кейсов wire-фикстур (121 строка) | P01.5 переиспользует |
| `tests/Regression/run-baseline.py` + `scripts/test-regression-baseline.sh` | commit-bound known-red классификатор | образец для P01.4 |
| `scripts/test-quality-sensitivity.sh` | негативные контроли `GATE-*` на временных копиях | P01.1/3/4/5 добавляют секции |
| `scripts/docs-claim-gate.php` | 704 строки, manifest `tests/Consumers/Docs/claim-manifest.json` | не менять (D-P01-07) |
| `tests/Consumer/matrix.json` | 15 строк, из них `cell-php83-l11-sqlite-core`, `cell-php83-l12-sqlite-core` | P01.4 |
| `.github/workflows/ci.yml` | 11 jobs; PHP 8.3/8.4 × L11–13; `postgres:16`; Node 20 (EOL 2026-04-30); `npm ci` по несуществующему `clients/package-lock.json` | P01.4 |
| `pint.json` | `exclude: [vendor.broken-source, var, tests/Arch/__snapshots__]` | P01.2 проверяет, что `packages/*/vendor` не сканируется |
| `rector.php` | только `packages/core/src` | не менять (PLAN3.P12) |

## 3 Предвычисленные факты

Воспроизвести: `git worktree add --detach $SCRATCH/wt HEAD && cd $SCRATCH/wt && composer install`,
положить `artifacts/P01-design/FactsDumpTest.php` в `tests/Feature/ZzDump/`, `vendor/bin/pest tests/Feature/ZzDump` →
`facts.json` (сырой вывод — `artifacts/P01-design/facts.json`).

### 3.1 Пакеты

| p | Composer name (не менять) | PSR-4 | Провайдер | chatom-зависимости | config | migrations | routes |
|:--|:--|:--|:--|:--|:--|:--|:--|
| core | `axioma-studio/chatom` | `Chatom\` | `Chatom\ChatomServiceProvider` | — | `chatom` | 15 | 23 |
| attachments | `axioma-studio/chatom-attachments` | `Chatom\` | `Chatom\Attachments\AttachmentsServiceProvider` | core | — | 3 | 1 |
| delivery | `axioma-studio/chatom-delivery` | `Chatom\` | `Chatom\Delivery\DeliveryServiceProvider` | core | — | 6 | 0 |
| forum | `chatom/forum` | `Chatom\Forum\` | `Chatom\Forum\ForumServiceProvider` | core | `forum` | 11 | 18 |
| poll | `chatom/poll` | `Chatom\Poll\` | `Chatom\Poll\PollServiceProvider` | core | — | 3 | 0 |
| presence | `axioma-studio/chatom-presence` | `Chatom\` | `Chatom\Presence\Package\PresenceServiceProvider` | core | — | 0 | 4 |
| push | `axioma-studio/chatom-push` | `Chatom\Push\` | `Chatom\Push\PushServiceProvider` | core | — | 0 | 0 |
| search | `axioma-studio/chatom-search` | `Chatom\` | `Chatom\Search\SearchServiceProvider` | core | — | 0 | 1 |
| voice | `chatom/voice` | `Chatom\Voice\` | `Chatom\Voice\VoiceServiceProvider` | core, attachments (+`symfony/process ^7.0`) | `voice` | 0 | 0 |

Обратные рёбра для check-affected: core ← все 8; attachments ← voice; остальные — листья.

### 3.2 Таблицы (runtime: миграции пакета по порядку core→attachments→delivery→poll→forum→voice→presence→search→push, diff `Schema::getTableListing()`, SQLite, default panel)

- core (8): `chatom_audit_records chatom_channels chatom_members chatom_mentions chatom_messages chatom_pins chatom_reactions chatom_receipts`
- attachments (1): `chatom_attachments`
- delivery (3): `chatom_outbox chatom_webhook_deliveries chatom_webhook_endpoints`
- poll (2): `chatom_poll_extensions chatom_poll_votes`
- forum (22): `chatom_forum_{categories,category_tag_rules,flags,member_trust,message_vote_stats,message_votes,moderation,search_document,subscriptions,tag_group_members,tag_groups,tags,topic_tags,topic_user_state,topics}` + panel-таблицы forum-панели `forum_{attachments,channels,members,mentions,messages,reactions,receipts}`
- voice, presence, search, push: 0.

Важно: имена таблиц в коде **не литералы** — `PanelTablesBuilder->createTable($panel, '<entity>')`,
`createExtensionTable(tableName: PollExtension::TABLE)`, константы `*::TABLE`. Статический regex
по `Schema::create('…')` их не найдёт → ownership таблиц = runtime-факт (D-P01-04).

### 3.3 REST-маршруты (47; `facts.json.routes`)

- core (23): `chatom.channels.{index,store,show,update,destroy,archive,unarchive,recovery,pins}`,
  `chatom.channels.members.{store,destroy}`, `chatom.messages.{index,store,update,destroy}`,
  `chatom.mentions.index`, `chatom.reactions.{store,destroy}`, `chatom.extensions.actions`,
  `chatom.pins.{store,destroy}`, `chatom.reads.{store,unread}`.
- attachments (1): `chatom.channels.attachments` (POST multipart).
- presence (4): `chatom.presence.{heartbeat,online}`, `chatom.typing.{start,stop}`.
- search (1): `chatom.channels.search`.
- forum (18): `chatom.forum.categories.index`, `chatom.forum.tags.index`, `chatom.forum.topics.{store,index,show,accept,flags,read}`,
  `chatom.forum.search`, `chatom.forum.messages.{vote,flag,hide,restore}`, `chatom.forum.flags.resolve`,
  `chatom.forum.subscriptions.{index,store,update,destroy}`.
- Префикс URI у всех: `api/v1/chatom` (`Config::routePrefix()`, default). Пакет маршрута = файл
  контроллера. Имена `chatom.channels.*` делят core, attachments и search → ownership маршрутов
  только точными именами/узкими glob (D-P01-05).
- Аутентификация в тестах: header-driven `UserResolver` через `config('chatom.user.resolver')`
  и заголовок `X-Chatom-Actor` — образец `tests/Feature/ErrorContractTest.php:41-110` (и `HttpAccessLayerTest`).

### 3.4 Wire-события (21; `EventFamilyRegistry::all()`)

webhook=true, kind `domain_fact`, audience `shared` (15): `message.created message.updated message.deleted
channel.created channel.updated channel.archived member.added member.removed member.role_changed
message.read reaction.added reaction.removed message.pinned message.unpinned extension.updated`;
`viewer_projection`/viewer (2): `viewer.read viewer.extension_state`; `ephemeral`/presence (3):
`presence.changed typing.started typing.stopped`; `in_process` (1): `message.sending` (не wire → golden не нужен, exempt).
Все 21 объявлены в core (`packages/core/src/Events/EventFamilyRegistry.php`) → ownership event-types = core (presence-события в core — факт для P02/P08, не нарушение P01).

### 3.5 Команды, config, publish tags

- Команды (13): core — `chatom:{install,make-extension,make-panel,panel:migrations,prune,doctor,backfill-message-positions,repair,restore-rehearse}`;
  delivery — `chatom:{relay,redrive}`; attachments — `chatom:attachments:sweep`; forum — `chatom:forum:rerank`.
  Нарушение-кандидат: команды delivery без пакетного сегмента (`chatom:relay`) — не нарушение
  владения (единственный владелец), только naming (P03).
- Config: `chatom` (core), `forum` (forum), `voice` (voice) — через `mergeConfigFrom`.
- Publish tags (4): `chatom-config`, `chatom-migrations` (core `ChatomServiceProvider.php:212-218`),
  `chatom-delivery-migrations` (delivery `DeliveryServiceProvider.php:48`), `chatom-attachments-migrations`
  (attachments `AttachmentsServiceProvider.php:43`).
- npm (текущие): core ← `@chatom/{client,vue,react,widget}`; voice ← `@chatom/voice`; poll ← `@chatom/poll`;
  forum ← `@chatom/forum`; `clients/playground` (`playground`) — ничей, `unowned_allowed`.

### 3.6 Нарушения namespace (эталон baseline P01.3; `artifacts/P01-design/foreign-namespace.txt`)

37 классов: attachments 6 (`Chatom\{Drivers\Storage,Http\Controllers,Http\Requests,Models\Attachments,Repositories\Attachments,Services\Attachments}\…`),
delivery 25 (`Chatom\{Broadcasting,Console\Commands,Drivers\Broadcast,Jobs,Models\Webhooks,Services\Webhooks}\…`),
presence 2 (`Chatom\Http\Controllers\{Presence,Typing}Controller`), search 3
(`Chatom\Drivers\Search\DatabaseSearchDriver`, `Chatom\Http\Controllers\SearchController`, `Chatom\Services\Messages\SearchService`),
**и обратное**: core 1 — `Chatom\Presence\ArrayPresenceStore` лежит в `packages/core`, но в
namespace presence. Классы `Chatom\{Attachments,Delivery,Presence,Search}\…` в своих пакетах — не нарушения.

### 3.7 PHPUnit 13 / Pest 5

Удалённые в PHPUnit 13.0 API (`Assert::isType`, `assertContainsOnly`, `assertNotContainsOnly`,
`containsOnly`, `#[RunClassInSeparateProcess]`, `#[CoversNothing]` на методе, `--dont-report-useless-tests`,
`Configuration::include/excludeTestSuite`) и hard-deprecated `any()`:
`grep -rnE "isType\(|ContainsOnly|->any\(\)|RunClassInSeparateProcess|CoversNothing" tests` → **0 вхождений**.
Ожидание: апгрейд — правка manifests + `composer update`; падения, если будут, — из плагинов/конфига.

### 3.8 Node

Node 20 EOL 2026-04-30; 22 — maintenance до 2027-04-30; 24 — LTS (maintenance с 2026-10-20) до
2028-04-30 (`github.com/nodejs/Release` schedule.json, capture `artifacts/P01-design-rag/http-01`).

## 4 Runbooks и failure playbooks

### P01.1

1. `PHP84 php -v` → `PHP 8.4.*`. Иначе — §1.
2. Правка manifests строго по `examples.md §1` (корень) и `§2` (9 пакетов). `PHP84 composer validate --no-check-publish`
   в корне и `for p in …; do (cd packages/$p && …); done` → все `valid`.
3. `PHP84 composer update --no-interaction` → exit 0; `PHP84 composer show pestphp/pest | grep versions` → `v5.`;
   `composer show orchestra/testbench` → `v11.` (L13 по умолчанию).
4. `PHP84 composer test` → зелёный. `PHP84 composer test:types` → ≥ значения P00.1.
5. `phpstan.neon` → `examples.md §3`. `PHP84 vendor/bin/phpstan analyse --memory-limit=1G --generate-baseline=phpstan-baseline.neon`
   → файл создан. Затем `PHP84 composer analyse` → `[OK] No errors`.
6. Guard: `scripts/phpstan-baseline-guard.php` → `examples.md §4` (полный код). `PHP84 php scripts/phpstan-baseline-guard.php --base=HEAD`
   → `OK` (до коммита baseline в HEAD нет → «base пустой» → все записи новые → ожидается FAIL; поэтому
   проверять с `--baseline-base-file=phpstan-baseline.neon` → `OK`, а после коммита — `--base=HEAD` → `OK`).
7. Секция `GATE-PHPSTAN-BASELINE` → `examples.md §5`; `bash scripts/test-quality-sensitivity.sh` → зелёный.
8. `composer.json` scripts: `"analyse:baseline-guard": "@php scripts/phpstan-baseline-guard.php"`.

Playbook P01.1:
| Симптом | Реакция |
|:--|:--|
| `composer update` конфликт через `pest-plugin-*` 4.x | перечислить все `pestphp/*` в `require-dev` → каждый на `^5.0`; повтор |
| конфликт `larastan` ↔ `phpstan` | `larastan/larastan ^3.12` требует `phpstan ^2.2.14` — поднять phpstan constraint до `^2.2.14` |
| падения тестов с `Call to undefined method …isType` и т.п. | заменить по changelog PHPUnit 13 (эквиваленты: `assertIsArray()` и т.п.); не удалять тест |
| падение из-за поведения Laravel 12 vs 13 | не P01.1: в CI обе версии; локально L13 — записать и чинить тест, если он зависит от версии |
| PHPStan на новых пакетах падает с `Internal error`/memory | `--memory-limit=2G`; при повторе — стоп, эскалация (не исключать пакет из paths) |
| число записей baseline > 3× P00.1-значения level-6 для пакета | допустимо; записать число; не чинить код |
| `composer test:types` ниже P00.1 | найти новые/изменённые файлы тестов; иначе — Known Deviation с числами |
| красный `Tests\Consumers\P12\CandidateManifestTest` («candidate archive listing drift …0.5.0.zip») или `DocsClaimGateTest` «packed P12 core … different candidate bytes» | pre-existing на `18fdea8` / следствие любой правки `packages/core` (квалификация 0.5.0, дизайн P02 `facts/dryrun-P02.2.md`); не чинить: Known Deviation «retired by P02.1 (D-P02-06)», в CI этих двух тестов — `->skip('retired by P02.1')` с той же причиной |

### P01.2

1. Начать с `poll` (минимальный: 3 миграции, нет routes/config): создать файлы из `examples.md §6–§9`
   с подстановкой по таблице `examples.md §6.1`.
2. `.gitignore` += `packages/*/vendor/`, `packages/*/composer.lock`, `packages/*/.phpunit.cache/`.
3. `(cd packages/poll && PHP84 composer install && PHP84 composer test && PHP84 composer deps)` → зелёный.
4. Повторить для core (VERIFY-AT-EXEC ниже), attachments, delivery, forum, presence, push, search, voice.
5. Корневой `test:packages` → `examples.md §10`.
6. `PHP84 vendor/bin/pint --test -v | grep -c 'packages/.*/vendor'` → 0 (Pint игнорирует gitignored пути).

`VERIFY-AT-EXEC` core без attachments: F01 — core ссылается на `Chatom\Models\Attachments\Attachment`.
Если `composer test` core падает с `Class "Chatom\Models\Attachments\Attachment" not found` —
добавить `"axioma-studio/chatom-attachments": "^0.5"` в **`require-dev`** core с `"_comment"`-строкой
в `extra.chatom.temporary` = `["require-dev attachments: P02.4 removes core→attachments edge"]` и
перечислить в Known Deviations. Если core бутится без attachments — ничего не добавлять.

Playbook P01.2:
| Симптом | Реакция |
|:--|:--|
| `composer install` в пакете: `could not be found in any version` для `axioma-studio/chatom` | нет path-repo/versions — сверить с `examples.md §7` |
| analyser: `Shadow dependency: illuminate/<x>` | добавить `illuminate/<x>: ^12.0\|^13.0` в `require` пакета |
| analyser: `Unused dependency: illuminate/<x>` | `grep -rn "Illuminate\\\\<X>" packages/<p>/src`: 0 → удалить; >0 (строки/контейнер) → `ignoreErrorsOnPackage` + комментарий |
| analyser: `Unknown class Chatom\…` соседа не из `require` | `ignoreUnknownClasses([точные FQCN])` + `// P02.4: remove` (или P02 по пакету) + Known Deviations |
| analyser: `Dev dependency in production code` | перенести пакет в `require` |
| BootTest: миграции падают на SQLite | стоп: это расхождение с корневым suite (там они проходят) → сравнить провайдеры в `testbench.yaml` с `tests/TestCase.php` |
| voice boot: `ffprobe` | в `TestCase` пакета voice биндить `AttachmentProbe` на `Chatom\Voice\Testing\FakeAttachmentProbe` (уже в `packages/voice/src/Testing/`), как корень `tests/TestCase.php:100` |
| любая обходка ради зелёного (форс config, ручной биндинг вместо провайдера) | пометка `[POSSIBLE-DEFECT]` в Completion Notes (правило `.claude/rules/tests.md`) |

### P01.3

1. `extra.chatom.owns` в 9 manifests — **дословно** `examples.md §11`.
2. `OwnershipRegistry` + тест → `examples.md §12`. Таблицы — runtime (D-P01-04): тест бутит Testbench
   с 9 провайдерами и прогоняет миграции каждого пакета по порядку §3.2.
3. Первый прогон с `CHATOM_OWNERSHIP_BASELINE_WRITE=1` → `tests/Arch/ownership-baseline.json`.
   Сверка: 37 записей `kind=namespace` = `artifacts/P01-design/foreign-namespace.txt` (строка в строку);
   прочие kinds — 0 (эталон §3.5: владельцы уникальны). Любое отличие — объяснить или исправить сканер.
4. Фикстуры `tests/Arch/fixtures/ownership/*` → `examples.md §13`.
5. Секция `GATE-OWNERSHIP` → `examples.md §5` (шаблон секции).

Playbook P01.3:
| Симптом | Реакция |
|:--|:--|
| baseline ≠ 37 namespace-записей | diff с `foreign-namespace.txt`; лишнее — ошибка longest-prefix; недостающее — сканер не видит файл (проверить `git ls-files`) |
| overlap `Chatom\` (core) с `Chatom\Forum\` | ожидаемо не overlap: правило longest-prefix-wins, overlap = только идентичные префиксы/пересекающиеся glob одного уровня |
| `unresolved` > 0 | допустимо; число → `unresolved_count` в baseline |
| тест таблиц медленный (>10 c) | допустимо до 30 c; больше — вынести в отдельный тест с `@group slow`, не выключать |

### P01.5

1. `GoldenNormalizer` + unit-тест на worked examples `examples.md §14` → зелёный.
2. `GoldenWorld` (сид) → `examples.md §15`; REST-кейсы в порядке §3.3: сначала core GET, затем
   мутации, затем companions. Кейс = 1 успех + (для мутаций) 1 ошибка (403 чужой канал или 422).
3. `manifest.json` → `examples.md §16`: exempt ровно `message.sending` (events) и
   `chatom.channels.attachments` **только если** multipart на SQLite нестабилен (иначе golden с
   `UploadedFile::fake()`).
4. Events: конверт через реальное действие (сервис + `Event::fake`/перехват outbox) для 15
   webhook-типов; viewer/ephemeral — сборка `EventEnvelope` из детерминированных данных (`synthetic: true`).
5. Schema (PG): `examples.md §17` SQL-запросы; только при `DB_CONNECTION=pgsql`.
6. `scripts/golden.php` → `examples.md §18`; `scripts/check-affected.sh` → `examples.md §19` (полный).
7. Детерминизм: `PHP84 composer golden:update` ×2 → `git diff --exit-code tests/Golden`.

Playbook P01.5:
| Симптом | Реакция |
|:--|:--|
| golden дрейфует между прогонами | найти поле: не покрыто нормализатором → добавить правило + worked example; порядок списка из БД без ORDER BY → сортировать в нормализаторе только для документированных неупорядоченных коллекций (список в `manifest.json.unordered_paths`) |
| SQLite vs PG расходятся (числа как строки, bool 0/1) | это поведение продукта → Known Deviation со списком полей; golden фиксирует PG-вид, нормализатор приводит `"1"`→`1` только для полей из `manifest.json.driver_coercions` |
| маршрут требует внешнего сервиса | exempt с причиной; запрещено exempt ради скорости |

### P01.4

1. `docs/support-matrix.json` → `examples.md §20`.
2. `scripts/support-matrix-gate.php` → `examples.md §21`; negative → 3 контроля.
3. `TestDatabaseGuard` mysql → `examples.md §22` (diff).
4. MySQL прогоны: setup по §1 с `MYSQL_IMAGE=mysql:8.4`, затем
   `db_use mysql; PHP84 php vendor/bin/pest --log-junit=var/mysql84.xml`.
   Для 9.7 — новый setup с `MYSQL_IMAGE=mysql:9.7` и `PHP84 php vendor/bin/pest --log-junit=var/mysql97.xml`;
   alias mysql:3306 одинаков внутри каждой собственной сети. `scripts/db-known-red.php --seed` создаёт каталог из JUnit
   (одноразово), затем ручная классификация reason по §4 playbook → db-known-red.php без --seed → 0.
5. `ci.yml` → `examples.md §23` (полный целевой файл). `docker run --rm -v "$PWD":/repo -w /repo rhysd/actionlint:latest` → 0.
6. `tests/Consumer/matrix.json`: `cell-php83-l11-sqlite-core` → удалить; `cell-php83-l12-sqlite-core` →
   переименовать в `cell-php84-l12-sqlite-core` с `php: "8.4"`; прочие поля без изменений.
7. Mutation: прочитать `findings/P00/baseline.md §Mutation`. Если «Infection не исполнил мутации»
   (0 mutants/ошибка адаптера) → job по `examples.md §23` (Pest `--mutate`); иначе — job без изменений.

Playbook P01.4:
| Симптом | Реакция |
|:--|:--|
| MySQL падение: синтаксис/`RETURNING`/partial index/`ILIKE` | known-red, reason `sql-dialect`, owner P07.6 |
| MySQL: JSON-операторы/`jsonb` | known-red, `json`, P07.6 |
| MySQL: `SKIP LOCKED`/deadlock/lock wait | known-red, `locking`, PLAN3.P11.3 |
| MySQL: длина идентификатора > 64 | known-red, `identifier-length`, P07.6 |
| MySQL: collation/регистр/сортировка ULID | known-red, `collation`, P07.6 |
| MySQL: тест PG-only без skip | не known-red: добавить skip с причиной `TestDatabaseGuard::PGSQL_ONLY_REASON` (новая константа) |
| > 40% тестов падает на MySQL | не заводить каталог; стоп, эскалация владельцу: вероятно, harness-ошибка (кодировка/strict mode) |
| PG17/18 падение, которого нет на PG16 | реальный дефект → фикс + Known Deviation (разрешено контрактом фазы) |
| actionlint: `shellcheck` предупреждения в существующих run-блоках | исправлять только в изменённых jobs |

## 5 Решения дизайна (закрывают все развилки)

| ID | Развилка | Решение |
|:--|:--|:--|
| D-P01-01 | Где платформа D18 в manifests | P01.1 (всё дальше работает на Pest 5) |
| D-P01-02 | Где composer-dependency-analyser | P01.2 (нужен vendor пакета, E7) |
| D-P01-03 | Namespace тестов пакетов | `Chatom\<Pkg>\Tests\` (`Chatom\Core\Tests\` для core) → `packages/<p>/tests/` |
| D-P01-04 | Ownership таблиц | runtime diff миграций (§3.2), не regex |
| D-P01-05 | Ownership маршрутов | точные имена/узкие glob (`examples.md §11`), категория `routes` (не `routes-prefix`) |
| D-P01-06 | Правило перекрытия namespace-деклараций | longest-prefix-wins; overlap = идентичные префиксы |
| D-P01-07 | Gate платформы | отдельный `scripts/support-matrix-gate.php` (docs-claim-gate — другой manifest и 704 строки) |
| D-P01-08 | PG в consumer-install-postgres | только `postgres:18`; оба PG — в `test-postgres` |
| D-P01-09 | Node | support matrix `["22","24"]`; CI js/docs — `24`; lock клиентов не коммитится до P02.7 → `npm install` без `cache` |
| D-P01-10 | MySQL провал | shrink-only каталог `tests/Support/db-known-red/mysql.json`, исправления P07.6/P11.3 |
| D-P01-11 | Минимальные версии Testbench | `^10.12\|^11.3` (PHPUnit 13, E1) |
| D-P01-12 | Порядок items | P01.1 → P01.2 → P01.3 → P01.5 → P01.4 |
