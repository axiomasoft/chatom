# P02 — implementation dossier (дизайн 2026-09-26)

Нормативное приложение к `phases/P02/P02.md` и `P02.1`–`P02.8` по стандарту детализации
(`plan.md` §Rules). Исполнитель читает: свой item → §1 → §2 → §3 (нужные подразделы) → свою
секцию §4 → §5 → `artifacts/P02-design/examples.md` (скелеты). Факты получены на коммите
`18fdea8` скриптом `artifacts/P02-design/scripts/facts.php` (сырой вывод —
`artifacts/P02-design/facts/*.tsv`) и сухим прогоном P02.2 (`facts/dryrun-P02.2.md`).
К моменту исполнения P00/P01 уже изменили manifests/тесты: **числа §3 — эталон для сверки**,
расхождение объясняется изменениями P00/P01 (журнал) либо → стоп по playbook.

## 0 Self-check (тест самодостаточности)

| Вопрос | Ответ |
|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Карта переносов (`move-map-p02.csv`, 96 строк), ссылки на каждый старый FQCN (`facts/refs.tsv`: 305 PHP-имён, 42 PHP-строки, 101 не-PHP), неявные соседи (5), рёбра core→companion (`facts/cross-package-edges.tsv`), владельцы тестов (`facts/test-owner.tsv`), пользователи helpers (`facts/support-users.tsv`), ссылки на Composer/npm-имена (`facts/composer-name-refs.tsv`, `npm-name-refs-outside-clients.tsv`), результаты сухого прогона P02.2 — §3. Остаток, зависящий от окружения, помечен `VERIFY-AT-EXEC` с реакцией. |
| Какие решения остаются исполнителю? | Нет. Развилки — §5 (D-P02-01…25). Типовые падения — playbook §4 каждой секции. |
| Чем доказывается готовность? | Validation items (точные команды + ожидаемые значения §3), ownership gate, `move-classes.php verify` (exit 0), golden P01 без изменений кроме перечисленных в item, per-package `composer test`, `pnpm -r …`. |

## 1 Окружение исполнения

- `PLAN=plans/2026.09.26-№1-CHATOM-STABLE-API` (все команды ниже — от корня репозитория).
- PHP — контейнер P00/P01 (`$PHP84`, `research/P01-design.md §1`). Хост PHP 8.3 без vendor
  непригоден (Pest 5). Все `composer`/`vendor/bin/*` команды ниже — через `$PHP84`.
- **Тесты только последовательно:** `vendor/bin/pest` (без `--parallel`; сухой прогон: parallel
  даёт массовые ложные ⨯ из-за общей БД). Полный прогон ≈ 2–3 мин (SQLite).
- JS (P02.7): pnpm 12 требует Node ≥ 22.13. `VERIFY-AT-EXEC`: `node -v`. Если < 22.13 или
  Node нет — все JS-команды через `$NODE24` =
  `docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" -e HOME=/tmp node:24 sh -c 'npm i -g --prefix /tmp/pn pnpm@12.6.0 >/dev/null && PATH=/tmp/pn/bin:$PATH "$@"' --`
  (пример: `$NODE24 pnpm install`). Если docker недоступен — §1 P01 (стоп, владелец).
- Инструмент переносов: `$PLAN/artifacts/P02-design/scripts/move-classes.php` (использует
  `nikic/php-parser` из `vendor/`, транзитивно через `phpunit/php-code-coverage`, P00 E4).
  Проверка: `$PHP84 php -r 'require "vendor/autoload.php"; var_dump(class_exists(PhpParser\ParserFactory::class));'` → `true`;
  иначе `$PHP84 composer require --dev nikic/php-parser:^5.4` и Known Deviation.
- Каждый item — отдельный коммит (или серия) в рабочей ветке исполнения; `var/p02/` — рабочий
  каталог инструмента (в `.gitignore` уже есть `var/`; `VERIFY-AT-EXEC`: `git check-ignore var/p02/x` → путь; иначе добавить `var/` в `.gitignore`).
- После любой правки `packages/*/composer.json` (autoload/require/name) —
  `$PHP84 composer update 'axiomasoft/*' --no-interaction` (до P02.1 — `'axioma-studio/*' 'chatom/*'`):
  PSR-4 path-пакетов кэшируется в `vendor/composer/installed.json`, `dump-autoload` не хватает (сухой прогон).

## 2 Карта кода

| Файл/каталог | Что сейчас (`18fdea8`) | Кто меняет |
|:--|:--|:--|
| `composer.json` (корень) | `axioma-studio/chatom-monorepo`; require 10 пакетов `^0.5`; path-repo `packages/*` versions `0.5.0`; autoload-dev `Chatom\Tests\`, `Chatom\Database\Factories\` | P02.1 (имена/версии), P02.3/P02.4/P02.6 (состав), P02.6 (autoload-dev) |
| `packages/<p>/composer.json` ×10 | vendors `axioma-studio/*`, `chatom/{forum,poll,voice}`; PSR-4 `Chatom\` у attachments/delivery/presence/search | P02.1, P02.2, P02.3 |
| `packages/full/composer.json` | metapackage: core, delivery, attachments, presence (`self.version`) | P02.1, P02.3 |
| `packages/push/` | 1 файл `PushServiceProvider` (16 строк), без драйвера | P02.1 (удалить) |
| `packages/delivery/` | 27 PHP + 6 миграций; PSR-4 `Chatom\` | P02.3 (удалить после разнесения) |
| `packages/core/src/Schema/PanelTablesBuilder.php` | `createAll` (:35), `dropAll` (:87), `createTable` (:110, ветка `'attachments'` :120), `defineAttachments` (:379), `createDeliveryLedger` (:462–537), `expectedTables` (:543), `operationalIndexes` (:580) | P02.3, P02.4 |
| `packages/core/src/Services/Messages/MessageService.php` | purge: `deliveryBlocksPurge` (:303–328, `webhook_deliveries`), `deleteAttachmentBlobs` (:332–372) | P02.3, P02.4 |
| `packages/core/src/Console/Commands/PruneCommand.php` | outbox (статус `dispatched`) + webhook deliveries prune | P02.3 |
| `packages/core/src/Diagnostics/DoctorReportBuilder.php` | `backlogSlice` (:236–275, webhook tables), webhook lease/timeout check (:370–380) | P02.3 |
| `packages/core/src/Support/Config.php` | `attachmentsDisk()` (:96), `webhook*()` ×10 (:106–192) | P02.3, P02.4 |
| `packages/core/src/ChatomServiceProvider.php` | binds `OutboundEventSink→NullOutboundEventSink` (:144), `AttachmentStoreRepository→Null…` (:143), `AttachmentProbe→Null…` (:174); `attachmentsInstalled: config('chatom-attachments.installed')` (:95) | P02.3, P02.4 |
| `packages/core/config/chatom.php` (440 строк) | секции `route user table_names models ids drivers presence pagination panels default_panel migrations extra_data messages attachments content_filters pipeline webhooks channel_types extensions idempotency operations`; строки-FQCN моделей (:90–96) | P02.2 (строки), P02.3 (`webhooks`, модели/таблицы webhook), P02.4 (`attachments`, модель/таблица attachment, pipes) |
| `packages/core/src/Configuration/ConfigurationCompiler.php` | список секций (:48 `attachments`, :51 `webhooks`), model keys (:84), `attachmentsInstalled` (:61, :232) | P02.3, P02.4 |
| `packages/core/src/Http/{Requests/SendMessageRequest,Controllers/MessageController,Resources/MessageResource}.php` | правила `attachments.*` (:45–50), `attachmentPayloads()` (:110); маппинг в `AttachmentData` (:115); поле `attachments` (:115) | P02.4 |
| `packages/core/src/{Capabilities/CapabilityCompiler,Diagnostics/ConfigurationDiagnostics,Support/ErrorRegistry}.php` | ветка `attachments()` (:87–100); коды `CAP-ATT-*` (:64–97); `instanceof Attachment*Exception` (:78–79) | P02.4 |
| `packages/core/src/Telemetry/LabelGuard.php` | `failure_class` ← `SuppressionReason::tryFrom` (:58) | P02.3 |
| Провайдеры companions | мутации чужого config: forum `chatom.channel_types` (:135), `chatom.panels` (:158); poll/voice `chatom.extensions` (:64/:65); attachments/presence/search дефолт драйвера | P02.5 |
| `tests/Arch/Support/ArchitectureGateScanner.php` | `COMPANION_PREFIXES` (:23–32), `IMPLEMENTER_PUBLIC_*` (:40–69), `OWNED_TABLES` (:86–110) | P02.2, P02.3, P02.4 |
| `tests/Arch/*` ownership gate (P01.3) | `OwnershipRegistry`, `ownership-baseline.json` (37 namespace-нарушений) | P02.1–P02.4 (декларации/сокращение), P02.8 (strict) |
| `tests/TestCase.php`, `tests/Pest.php`, `tests/Support/**`, `tests/Fixtures/**` | корневой harness (9 провайдеров, `fakeId()`) | P02.6 |
| `clients/*` | 8 npm workspaces (npm), `@chatom/*`, peers `"*"`, CJS у client/forum | P02.7 |
| `scripts/test-consumer-install.sh`, `tests/Consumer/{matrix.json,smoke.php,receipts}` | архивы `axioma-studio-*-0.1.0`, профили по старым именам/провайдерам | P02.1, P02.3, P02.8 |
| `scripts/test-consumer-upgrade.sh`, `tests/Consumer/upgrade.php`, CI `consumer-upgrade` | апгрейд с монолита 0.1.0 (`bf1710d`) | P02.1 (удалить, D16) |
| `scripts/{freeze-p12-candidate.sh,p12-*.php,p12-*.sh}`, `tests/Consumers/P12/**` | квалификация кандидата 0.5.0 (PLAN1); `CandidateManifestTest` уже красный на HEAD | P02.1 (удалить) |
| `scripts/docs-claim-gate.php` | `chatomDocsCheckPackedConsistency()` (:531–563) привязан к PLAN1.P12-квитанциям и архиву `axioma-studio-chatom-0.5.0.zip` | P02.1 |
| `docs/architecture/{structure,core-boundary,layering-rules}.md`, `docs/guide/installation.md` | старые имена/пути | P02.1 (имена), P02.8 (топология) |
| `.ai/guidelines/agent-entrypoint.md` → `CLAUDE.md`/`AGENTS.md` | «clients under `clients/<name>/`» | P02.8 (+ `bash scripts/build-agent-docs.sh`) |

## 3 Предвычисленные факты

Воспроизвести: `composer require --working-dir=$SCRATCH/pp nikic/php-parser:^5.4 && PHP_PARSER_AUTOLOAD=$SCRATCH/pp/vendor/autoload.php php $PLAN/artifacts/P02-design/scripts/facts.php`
(хост PHP 8.3 достаточно; скрипт read-only) → `facts/*.tsv`.

### 3.1 Пакеты после P02 (цель; D20, D17)

| Каталог | Composer | PSR-4 | Провайдер | require (chatom) | npm | Источник |
|:--|:--|:--|:--|:--|:--|:--|
| core | `axiomasoft/chatom` | `Chatom\` | `Chatom\ChatomServiceProvider` | — | `@axiomasoft/chatom` (`.`, `./vue`, `./vue/*.css`, `./react`, `./widget`) | существует |
| attachments | `axiomasoft/chatom-attachments` | `Chatom\Attachments\` | `Chatom\Attachments\AttachmentsServiceProvider` | core | — (нет JS) | P02.2 |
| webhooks | `axiomasoft/chatom-webhooks` | `Chatom\Webhooks\` | `Chatom\Webhooks\WebhooksServiceProvider` | core | — | новый, P02.3 |
| broadcasting | `axiomasoft/chatom-broadcasting` | `Chatom\Broadcasting\` | `Chatom\Broadcasting\BroadcastingServiceProvider` | core | — | новый, P02.3 |
| presence | `axiomasoft/chatom-presence` | `Chatom\Presence\` | `Chatom\Presence\PresenceServiceProvider` | core | — | P02.2 |
| search | `axiomasoft/chatom-search` | `Chatom\Search\` | `Chatom\Search\SearchServiceProvider` | core | — | P02.2 |
| forum | `axiomasoft/chatom-forum` | `Chatom\Forum\` | без изменений | core, **attachments** (D-P02-09) | `@axiomasoft/chatom-forum` (`.`, `./vue`, `./vue/style.css`) | P02.1/P02.7 |
| poll | `axiomasoft/chatom-poll` | `Chatom\Poll\` | без изменений | core | `@axiomasoft/chatom-poll` (`./vue`, `./vue/style.css`) | P02.1/P02.7 |
| voice | `axiomasoft/chatom-voice` | `Chatom\Voice\` | без изменений | core, attachments | `@axiomasoft/chatom-voice` (`./vue`, `./vue/style.css`) | P02.1/P02.7 (rename → voice-message — P03) |
| testkit | `axiomasoft/chatom-testkit` | `Chatom\Testkit\` | — (библиотека) | core | — | новый, P02.6 |
| full | `axiomasoft/chatom-full` | metapackage | — | core, attachments, webhooks, broadcasting, presence | — | P02.1 (имена) → P02.3 (состав D20) |
| delivery, push | удаляются | | | | | P02.3 / P02.1 |
| `apps/playground` | — | — | — | — | `playground` (private) | P02.7 |

Внутренние версии (D-P02-04): все chatom-require = `self.version`; path-repo `options.versions` =
`1.0.0-rc.1` для каждого пакета; корень require = `1.0.0-rc.1` (точная); `extra.chatom.release-version: "1.0.0-rc.1"`
в корне — единственный источник для `COMPOSER_ROOT_VERSION` в скриптах.

### 3.2 Карта переносов PHP (`artifacts/P02-design/move-map-p02.csv`, нормативно)

Колонки `item,action,old_fqcn,new_fqcn,new_package,note`; `action ∈ {path, move, move+rename, split, delete, new}`;
`path` — меняется только файл (FQCN прежний). Итого: P02.2 — 18 строк (8 attachments, 5 presence,
4 search, 1 core); P02.3 — 35 перенос/удаление/сплит + 17 новых; P02.4 — 16 перенос/удаление + 9 новых;
P02.5 — 1 новый. `facts/move-check.tsv`: все `old_fqcn` существуют (0 `ERROR`), ни один `new` не существует.
Путь нового файла: `packages/<new_package>/src/` + (`new_fqcn` без корня пакета) + `.php`
(core-корень `Chatom\`; companion — `Chatom\<Studly(new_package)>\`).

Глубина переноса (D-P02-02): корень пакета + прежний «слой» (`Http\Controllers`, `Models`,
`Services`…) без избыточного доменного сегмента (`Models\Attachments\Attachment` →
`Attachments\Models\Attachment`). Модульная раскладка D21 и `Internal\` — P03.1/P03.2.

### 3.3 Ссылки на переносимые FQCN (`facts/refs.tsv`)

- PHP-имена (Rector перепишет): 305 вхождений (файл×класс).
- PHP-строки (Rector **не** видит; `move-classes.php strings`): 42 — `packages/core/config/chatom.php:90,94,95,96`
  (модели attachment/outbox/webhook_endpoint/webhook_delivery), `tests/Arch/__snapshots__/api-surface.snapshot.php` (26),
  `tests/Arch/Support/PublicApiSnapshot.php:158–161`, `tests/Consumer/smoke.php:70,79`, `scripts/docs-claim-gate.php:450`,
  `scripts/laravel-comments-scenario-runner.php:63,75`, `scripts/p12-candidate-gate.php` (удаляется P02.1).
- Не-PHP: 101 — `docs/**` (47), `docs/reference/generated/*` (перегенерируются `composer generate:api-reference`),
  `tests/Consumers/Docs/api-reference-inputs.json` (19), `packages/*/composer.json` `extra.laravel.providers` (4),
  `scripts/test-consumer-install.sh` (9), `scripts/p12-*` (удаляются), `tests/Consumers/P12/**` (удаляются).
- Интерполированные (не находит ни Rector, ни `strings`) — найдены сухим прогоном:
  `tests/Feature/MakePanelCommandTest.php:73` (`"use Chatom\\Models\\{$import};"`). Прочие — ловит `verify` + тесты.

### 3.4 Неявные соседи (`facts/implicit-siblings.tsv`; шаг `imports`)

| Файл | Добавить `use` |
|:--|:--|
| `packages/attachments/src/Http/Controllers/AttachmentController.php` | `Chatom\Http\Controllers\Controller` |
| `packages/attachments/src/Http/Requests/UploadAttachmentRequest.php` | `Chatom\Http\Requests\ChatomFormRequest` |
| `packages/presence/src/Http/Controllers/{Presence,Typing}Controller.php` | `Chatom\Http\Controllers\Controller` |
| `packages/search/src/Http/Controllers/SearchController.php` | `Chatom\Http\Controllers\Controller` |

Для P02.3/P02.4 соседей нет (все классы из одного старого namespace переносятся вместе
либо импортируют явно) — `imports` выведет пусто; это ожидаемо.

### 3.5 Рёбра core→companion, которые проявятся после переносов (`facts/cross-package-edges.tsv`)

- После P02.2 (attachments-модель уходит в `Chatom\Attachments\`): core `Models/Messages/Message.php`,
  `Http/Resources/AttachmentResource.php`, `Console/Commands/MakePanelCommand.php`,
  `Capabilities/CapabilityCompiler.php` → L1-гейт краснеет (сухой прогон) → временный allowlist
  (D-P02-12), обнуляет P02.4. Forum: `Models/Panel/ForumAttachment.php extends Attachment` → D-P02-09.
- P02.3: `ChatomServiceProvider` (Null-sink → удалён), `Telemetry/LabelGuard.php` (`SuppressionReason`) — швы §4 P02.3.
- P02.4: 27 строк (config pipes, ServiceProvider-биндинги, контракты/DTO/ресурсы/пайпы — переезжают сами;
  `SendMessageData`, `MessageController`, `MessageResource`, `MessageService`, `ErrorRegistry`, `ExtensionPresets` — швы §4 P02.4).

### 3.6 Импорты core из будущих companion-файлов (L2/L3 гейты ADR-0004)

Из `packages/delivery/src` импортируются core-классы вне `IMPLEMENTER_PUBLIC_*`:
`Chatom\Services\Members\ReadReceiptService` (в `BroadcastDomainEvents` → broadcasting). Остальные
(`Operations\ActorIdentity`, `Audit\Audits`, `Telemetry\Signals` — явные public-классы; `Support\*`,
`Panels\*`, `Events\*`, `Enums\*`, `Contracts\*`, `Models\Concerns\*`, `ChatManager`, `Data\Audit\*`) — разрешены.
После P02.3 core-типы `Chatom\Outbox\*` и `Chatom\Plugins\*` импортируются companions → добавить префиксы
`Chatom\Outbox\`, `Chatom\Plugins\` в `IMPLEMENTER_PUBLIC_PREFIXES` и класс `Chatom\Services\Members\ReadReceiptService`
в `IMPLEMENTER_PUBLIC_CLASSES` (P04.4 выносит вердикт).

### 3.7 Миграции delivery (владение после P02.3)

| Файл | Таблицы | → |
|:--|:--|:--|
| `2024_01_01_000008_create_chatom_outbox_table.php` | outbox | `packages/core/database/migrations/` |
| `2024_01_01_000009_create_chatom_webhook_endpoints_table.php` | webhook_endpoints | `packages/webhooks/database/migrations/` |
| `2024_01_01_000010_create_chatom_webhook_deliveries_table.php` | webhook_deliveries | webhooks |
| `2026_09_24_120000_add_delivery_intent_identity.php` | endpoints + deliveries | webhooks |
| `2026_09_24_130000_add_delivery_attempt_lease.php` | deliveries | webhooks |
| `2026_09_24_140000_add_endpoint_audience_policy.php` | endpoints | webhooks |

Имена файлов миграций не меняются (журнал `migrations` фиксирует имя; установок нет, но golden
schema P01.5 сравнивает DDL — форма неизменна). Таблицы читаются как `config('chatom.table_names.<x>')`
— ключи `outbox` остаются в core; `webhook_endpoints`/`webhook_deliveries` → `config('chatom-webhooks.table_names.*')` (P02.3, examples §P02.3-config).

### 3.8 Тесты (`facts/test-owner.tsv`, 253 файла; pre-state классификация)

| Владелец | Файлов | Примечание |
|:--|--:|:--|
| root (остаются: Arch, Consumer(s), Performance, Regression, Golden, Fixtures, Support, TestCase, Pest) | 75 | PLAN1.P12 (2 файла) удаляются в P02.1 |
| core | 95 | |
| attachments | 15 | |
| webhooks | 17 | после P02.3 часть «core outbox» остаётся core (playbook P02.6) |
| forum | 17 | |
| poll | 5 | |
| voice | 6 | |
| presence | 6 | |
| search | 2 | |
| broadcasting | 2 | |
| root-integration (≥2 companions) | 13 | → `tests/Integration/` |

Классификатор (`facts.php` §5): пакет = пакеты классов, на которые ссылается файл (после карты), ∪
строковые эвристики (маршруты `chatom.channels.attachments|search`, `chatom.(presence|typing).*`,
таблицы `webhook_(deliveries|endpoints)`, `chatom_attachments`, команды `chatom:(relay|redrive)`,
`drivers.broadcast => redis|echo`), минус транзитивно покрытые (`voice ⊇ attachments`).
В P02.6 классификатор **перезапускается на post-P02.4 дереве** (эталон — этот, расхождения объясняются изменёнными P02.3/P02.4 тестами).

Helpers (`facts/support-users.tsv`): общие для ≥2 пакетов → testkit: `Support/Database/{TestDatabaseGuard,UnsafeTestDatabaseException,TestDatabaseIdentity,IsolatedPanelDatabase}`,
`Support/Concurrency/**` (+ `bin/*`), `Support/ContractSchema`, `Support/RecoveryFixtures`, `Fixtures/Extensions/Counter*`,
`Support/Performance/QueryProbe`; одно-пакетные: `Support/Forum/RenamesForumPanel` → forum, `Support/StagedAttachment` → attachments
(используют attachments и voice → testkit? нет: voice зависит от attachments → положить в attachments `tests/Support` нельзя (не автозагружается в voice) → **testkit**),
`Support/SendMessageJob` → core; root-only (`Performance/*`, `FaultInjection/*`, `Fixtures/Performance/*`, `Fixtures/Contracts/*`) — остаются.

### 3.9 Имена Composer/npm (`facts/composer-name-refs.tsv`: 339 строк в 96 файлах; npm вне `clients/`: 100 строк в 25 файлах)

Крупнейшие: `docs/architecture/structure.md` (34), `composer.json` (21), `tests/Consumers/Docs/claim-manifest.json` (16),
`scripts/test-consumer-install.sh` (12), `tests/Arch/ArchitectureGatesTest.php` (10), `tests/Feature/PackageGraphTest.php` (7),
receipts `tests/Consumer/receipts/*.json` (18 файлов, перегенерируются), `CHANGELOG.md` (4 — **не трогать**, история).

### 3.10 Базовый прогон и сухой прогон P02.2 (`facts/dryrun-P02.2.md`)

HEAD: `1726 passed, 36 skipped, 1 failed` (`Consumers\P12\CandidateManifestTest`, устаревший).
После инструмента P02.2: phpstan OK, `verify` 0, тесты — 6 красных, все с предписанной реакцией (§4 P02.2 playbook).

### 3.11 JS (`clients/`)

| Пакет | Файлов (src/тесты) | Сборка | Импортирует | Куда |
|:--|:--|:--|:--|:--|
| client | 21/9 | tsup esm+cjs | — (`laravel-echo` optional peer, только типы) | `packages/core/js/core` |
| vue | 73/10 | vite + vue-tsc; plugin `emit-theme-css` | `@chatom/client` | `packages/core/js/vue` |
| react | 25/2 | tsup esm | `@chatom/client` | `packages/core/js/react` |
| widget | 5/1 (+`demo/`) | vite iife+es, всё инлайн | `@chatom/client`, `@chatom/vue` | `packages/core/js/widget` |
| forum | 25/5 | tsup (`.`) + vite (`./vue`) | client, vue; тест — poll | `packages/forum/js/{core,vue}` |
| poll | 4/2 | vite | client, vue | `packages/poll/js/vue` |
| voice | 4/2 | vite | client, vue | `packages/voice/js/vue` |
| playground | 12/4 (+e2e) | vite app | все | `apps/playground` |

Импорты по имени: `@chatom/client` 86, `@chatom/vue` 18, `@chatom/poll` 4, `@chatom/voice` 2, `@chatom/forum` 3, `@chatom/forum/vue` 2.
Тесты живут в `src/**/__tests__` → правило репо: `js/**/__tests__` (D-P02-17). `clientSurface.test.ts`
вычисляет корень репо как `../../../..` от `clients/client/src/__tests__` → после переноса
`packages/core/js/core/__tests__` — `../../../../..`. CI js-шаги: `ci.yml:78–90` (Node 20, npm ci) и
`typescript-reference-consumer` (:374–400). Скрипты: `scripts/test-typescript-reference-consumer.sh` (npm pack client/forum).

## 4 Runbooks и failure playbooks

Общие правила: каждый шаг «команда → ожидание»; расхождение — по playbook; «стоп» = остановить item,
записать Escalation Needed + факты. Изменение `tests/Golden/{rest,events,schema}/**` допустимо **только**
с причиной в Completion Notes (правило P01.5) — в P02 ожидаемые изменения golden перечислены в items;
любое иное изменение golden = регресс → откат и разбор.

### P02.1 — Composer vendor/имена, версии, push, ретайр 0.5.0-квалификации

1. `git grep -c` эталон: `wc -l < facts/composer-name-refs.tsv` = 340 (с заголовком). Если в дереве больше
   ссылок — это новые файлы P00/P01: включить их в замену.
2. Manifests → `examples.md §P02.1-manifests` (корень, core, companions, full). Замены имён — таблица
   `examples.md §P02.1-names` (скрипт `P02.1-rename-names.php` там же, заменяет в tracked-файлах кроме `CHANGELOG.md`,
   `plans/`, `audits/`, `planning/`, receipts `tests/Consumer/receipts/*`).
3. Удалить push: `git rm -r packages/push`; убрать из корня (require, versions), `ArchitectureGatesTest`/`Scanner`
   (`Chatom\Push\`), `tests/TestCase.php` провайдер, `ownership` декларации (`extra.chatom.owns` push),
   consumer matrix (профиль `push`), docs (`docs/reference/drivers.md` — push-строка остаётся про core `PushDriver`).
4. Ретайр 0.5.0 (D-P02-06): `git rm scripts/freeze-p12-candidate.sh scripts/p12-*.php scripts/p12-*.sh`,
   `git rm -r tests/Consumers/P12`, `git rm scripts/test-consumer-upgrade.sh tests/Consumer/upgrade.php`,
   CI job `consumer-upgrade` + шаги `consumer-install-postgres` c `test-consumer-upgrade.sh` — удалить (diff в examples);
   `docs/upgrade/packed-extraction.md` — удалить и убрать из навигации `docs/.vitepress/config.ts`;
   `scripts/docs-claim-gate.php`: удалить `chatomDocsCheckPackedConsistency()` и её вызов в `chatomDocsClaimGateRun`
   (+ одноимённый negative control, если есть: `grep -n PackedConsistency scripts/docs-claim-gate.php`);
   `claim-manifest.json`: `artifact.receipt` `tests/Consumers/P12/receipts/<x>` → `tests/Consumer/receipts/<x>`,
   `archive` → `axiomasoft-chatom[-<p>]-1.0.0-rc.1.zip` (examples `§P02.1-claims`).
5. `scripts/test-consumer-install.sh` → examples `§P02.1-consumer` (PACKAGE_VERSION `1.0.0-rc.1`, новые имена,
   `composer config minimum-stability RC` в приложении-потребителе).
6. `$PHP84 composer validate --no-check-publish` корень + 9 пакетов → valid. `$PHP84 composer update --no-interaction` → exit 0,
   `composer show 'axiomasoft/*'` → 9 строк версии `1.0.0-rc.1` (chatom, -attachments, -delivery, -forum, -full, -poll, -presence, -search, -voice).
7. `scripts/test-packages.sh` (P01.2): экспорт `COMPOSER_ROOT_VERSION` (examples) → `$PHP84 composer test:packages` зелёный.
8. `$PHP84 composer check` зелёный; `vendor/bin/pest tests/Arch` зелёный; ownership baseline — без изменений состава нарушений (37).
9. Consumer matrix: для каждой строки `tests/Consumer/matrix.json` (после P01.4) — `$PHP84 env CONSUMER_ROW=<id> bash scripts/test-consumer-install.sh`
   (или способ запуска строки из `ci.yml` job `consumer-install`) → receipts перезаписаны, `status: green`.
   Удалить receipts строк, которых нет в matrix (`cell-php82-*`, `cell-php83-*`, `*-push`).
10. `php scripts/docs-claim-gate.php && php scripts/docs-claim-gate.php negative` → OK.

Playbook P02.1:
| Симптом | Реакция |
|:--|:--|
| `composer update`: `requires axiomasoft/chatom 1.0.0 (exact version match …)` | нет `COMPOSER_ROOT_VERSION` при изолированной установке (E1) → экспорт из `extra.chatom.release-version` |
| `… found axiomasoft/chatom[1.0.0-rc.1] but … minimum-stability` в consumer app | в приложении-потребителе не выставлен `minimum-stability RC` → шаг 5 |
| Тест/гейт сравнивает Composer-имя (`PackageGraphTest`, `ArchitectureGatesTest:54`, `SupportConfigTest`) | обновить ожидаемое значение на новое имя (замена имён — не изменение поведения) |
| docs claim gate: `receipt does not name archive …` | receipts не перегенерированы (шаг 9) или `archive` в claims не совпадает с именем в receipts |
| Упоминание имени в `CHANGELOG.md`/архиве плана | не менять (история) |
| Любой тест, связанный с 0.5.0/P12, кроме удалённых | стоп: перечислить, эскалация (не удалять молча) |

### P02.2 — Namespace-корни attachments/presence/search (+ core `ArrayPresenceStore`)

0. Кросс-чек карты P00.5: `php -r` из examples `§P02.2-crosscheck` — для каждой строки P02.2–P02.4 `move-map-p02.csv`
   найти `old_fqcn` в `artifacts/P00/move-map-packages.csv` и сравнить `new_package`. Ожидание: 0 расхождений
   (P00.5 строит эти строки из нашей карты, D-P02-02). Расхождение → стоп, эскалация (две нормы противоречат).
1. `export P02_MOVE_MAP=$PLAN/artifacts/P02-design/move-map-p02.csv; T=$PLAN/artifacts/P02-design/scripts/move-classes.php`
2. `$PHP84 php $T imports --item=P02.2` → 5 строк `imports …` (§3.4).
3. `$PHP84 php $T rector --item=P02.2` → `wrote var/p02/rector-P02.2.php (13 renames)`;
   `$PHP84 vendor/bin/rector process --config=var/p02/rector-P02.2.php` → `[OK] ~35 files`.
4. `$PHP84 php $T relocate --item=P02.2` → 18 строк `relocate`, пересчёт `__DIR__`-путей (провайдеры).
5. `$PHP84 php $T strings --item=P02.2` → ~49 файлов.
6. Manifests attachments/presence/search: PSR-4 `Chatom\<Pkg>\` (one-liner `examples.md §P02.2-psr4`); forum: `require`
   += `axiomasoft/chatom-attachments: self.version` (D-P02-09) + path-repo versions без изменений.
7. `$PHP84 composer update 'axiomasoft/*'` → OK; `$PHP84 vendor/bin/pint`.
8. `$PHP84 php $T verify --item=P02.2` → exit 0.
9. Исправления, найденные сухим прогоном (§3.10): allowlist `TEMPORARY_CORE_COMPANION_EDGES` (4 пути, examples `§P02.2-allowlist`);
   `MakePanelCommandTest` кейс `CrmAttachment` → полный FQCN; `PackageGraphTest` ожидания; `COMPANION_PREFIXES`:
   `Chatom\Presence\Package\` → `Chatom\Presence\`.
10. Ownership: `extra.chatom.owns.namespaces` без изменений (`Chatom\Attachments\` и т.д. уже объявлены, P01.3 §11);
    baseline: удалить 12 записей (attachments 6, presence 2, search 3, core `ArrayPresenceStore` 1) → останется 25 (delivery).
11. `$PHP84 composer check`, `vendor/bin/pest tests/Arch`, `composer test:golden`, per-package `composer test` для
    attachments/presence/search/forum/voice/core → зелёные; `vendor/bin/rector process --dry-run` — не больше файлов, чем на базе (2 pre-existing).
12. Docs: `composer generate:api-reference` (перегенерировать `docs/reference/generated/*`, `php-exports.md`) → claim gate OK.

Playbook P02.2:
| Симптом | Реакция |
|:--|:--|
| phpstan: «Laravel framework bootstrap failed … routes/api.php: Failed to open stream» | `relocate` не пересчитал `__DIR__` (путь не существовал в момент переноса) → исправить путь вручную по новой глубине |
| `Class "Chatom\…" not found` после переноса | `composer update 'axiomasoft/*'` не выполнен (PSR-4 в installed.json) |
| `Class "Chatom\Attachments\Http\Controllers\Controller" not found` | неявный сосед не импортирован — шаг 2 пропущен/новый файл → добавить `use` |
| L1-гейт: core → `Chatom\Attachments\` вне 4 путей §3.5 | стоп: новое ребро, не из P02.2 (сверить с `cross-package-edges.tsv`) |
| `verify` LEFTOVER в `CHANGELOG.md`/`plans/` | не должно быть (исключены) — проверить аргументы; в прочих — дочистить `strings` вручную |
| Golden REST/events изменился | регресс: перенос не меняет поведение → откат шага, разбор |
| forum per-package test: attachments-провайдер не загружен | добавить `Chatom\Attachments\AttachmentsServiceProvider` в `packages/forum/testbench.yaml` (следствие D-P02-09) |

### P02.5 — Config per package + `LegacyRegistration`

1. Создать `packages/core/src/Plugins/LegacyRegistration.php` (examples `§P02.5-legacy`, полный код).
2. Переписать 7 мутаций (§2 «Провайдеры companions») на вызовы `LegacyRegistration::*` — before/after в examples.
   Поведение неизменно («явная настройка хоста побеждает»).
3. Config rename: `packages/forum/config/forum.php` → `packages/forum/config/chatom-forum.php`, ключ `forum` → `chatom-forum`;
   `packages/voice/config/voice.php` → `chatom-voice.php`, `voice` → `chatom-voice`. Замена ключей в коде/тестах/docs:
   `config('forum.` → `config('chatom-forum.`, `'forum.` в `config([...])`/`Config::set`/`$config->set` — скрипт examples `§P02.5-keys`
   (73 вхождения src forum, 21 tests; voice 4/5). `.env`-имена не меняются. Publish tag: `chatom-forum-config`, `chatom-voice-config` (если публикуются; сейчас — нет → не добавлять).
4. Ownership: `extra.chatom.owns.config` forum → `["chatom-forum"]`, voice → `["chatom-voice"]`.
5. Гейт единственной точки: `tests/Arch/LegacyRegistrationTest.php` (examples) — вне `packages/core/src/Plugins/LegacyRegistration.php`
   ни один файл `packages/*/src` не пишет `chatom.*`-ключи (`->set('chatom.`, `config(['chatom.`, `Config::set('chatom.`); негативный контроль-фикстура.
6. `$PHP84 composer check`; per-package tests forum/poll/voice/presence/search/attachments; golden без изменений.

Playbook P02.5:
| Симптом | Реакция |
|:--|:--|
| `config('forum.x')` → null после переименования | пропущенное вхождение: `git grep -n "'forum\." packages tests docs` |
| тест проверяет порядок/наличие ключа в `chatom.extensions` | поведение то же; если тест читает внутреннюю структуру — обновить ожидание |
| гейт единственной точки находит запись в `tests/` | тесты вне скоупа гейта (он сканирует только `packages/*/src`) — проверить аргумент сканера |

### P02.3 — delivery → core Outbox + webhooks + broadcasting

1. Каркас пакетов: `packages/webhooks/{composer.json,src,database/migrations,config/chatom-webhooks.php,tests,phpunit.xml,testbench.yaml,composer-dependency-analyser.php}`,
   `packages/broadcasting/{…без database/config}` — по examples `§P02.3-manifests` и harness P01.2 (`artifacts/P01-design/examples.md §6–§9`).
   Корень: require + versions + `COMPANION_PREFIXES` (`Chatom\Webhooks\`, `Chatom\Broadcasting\`; убрать `Chatom\Delivery\`).
2. Миграции (§3.7): `git mv` 000008 → core; остальные 5 → webhooks; `config('chatom.table_names.webhook_*')` в них →
   `config('chatom-webhooks.table_names.*')` (examples).
3. Инструмент: `imports` (ожидаемо пусто) → `rector` (29 renames) → Rector → `relocate` (30 строк `move`/`path`/`move+rename` P02.3) → `strings`.
   **Внимание:** `relocate` переносит только строки с `new_package ∈ {core, webhooks, broadcasting}`; файлы-сплиты и удаляемые остаются в `packages/delivery/src` до шага 5.
4. Новые core-файлы (examples `§P02.3-outbox`): `Outbox/Contracts/OutboxConsumer.php`, `Outbox/OutboxWriter.php`,
   `Outbox/OutboxStageResult.php`; переписать `Outbox/OutboxRelay.php` (generic loop); `Plugins/Legacy/{MessagePurgeParticipant,Pruner,DoctorSliceContributor,PanelSchemaContributor}.php`;
   методы `LegacyRegistration::{outboxConsumer,purgeParticipant,pruner,doctorSlice,panelSchema,telemetryLabelValues}` + резолверы.
5. Сплиты/удаления: `EventIntentFanout` → `OutboxWriter` (core: intent insert/status/idempotency) + `Webhooks\Services\WebhookFanout`
   (eligibleEndpoints, insertDelivery, afterCommit dispatch) — алгоритм examples; `DeliveryServiceProvider` → `WebhooksServiceProvider` + `BroadcastingServiceProvider`;
   удалить `DeliveryIntent` (2 теста → `OutboundIntent::stage`), `DispatchingOutboundSink`, `NullOutboundEventSink`;
   `WebhookDispatcher::dispatch` делегирует `OutboxWriter::stage` и возвращает `FanoutOutcome` из результата консюмера `webhooks`.
6. Швы core (before/after — examples `§P02.3-seams`): `ChatomServiceProvider` (bind `OutboundEventSink → OutboxWriter`),
   `PanelTablesBuilder` (outbox остаётся, webhook-таблицы → `Webhooks\Legacy\WebhookPanelSchema`, `expectedTables`/`operationalIndexes` + контрибьюторы),
   `MessageService::deliveryBlocksPurge` → `WebhookPurgeGuard`, `PruneCommand::pruneDeliveries` → `WebhookDeliveryPruner`,
   `DoctorReportBuilder::backlogSlice` + lease-check → `WebhookBacklogDoctorSlice`, `LabelGuard` → `LegacyRegistration::telemetryLabelValues('failure_class')`,
   `Support\Config::webhook*` → `Webhooks\WebhooksConfig` (ключи `chatom-webhooks.*`), config секция `webhooks` + модели/таблицы webhook → `packages/webhooks/config/chatom-webhooks.php`,
   `ConfigurationCompiler` (секция `webhooks`, model keys `webhook_endpoint|webhook_delivery`).
7. `git rm -r packages/delivery`; корень/full/matrix/test-consumer-install (профиль `delivery` → `webhooks` и `broadcasting`); `tests/TestCase.php` провайдеры.
8. `verify --item=P02.3` → 0; `composer update 'axiomasoft/*'`; pint; `composer check`.
9. Ownership: декларации webhooks (`namespaces Chatom\Webhooks\`, `tables chatom_webhook_*`, `config chatom-webhooks`, `commands chatom:relay chatom:redrive`, publish-tag `chatom-webhooks-migrations`),
   broadcasting (`namespaces Chatom\Broadcasting\`), core (+`chatom_outbox`, `-delivery`); baseline: удалить 25 записей delivery → baseline пуст по namespace.
10. Проверки поведения: golden REST/events/schema без изменений **кроме** `schema`: владение `chatom_outbox` (секция пакета в schema-golden, если golden группирует по пакету — ожидаемое перемещение, причина в Completion Notes).
    Тесты: `OutboxRelayTest`, `EventIntentFanoutTest` (→ переименовать в `OutboxWriterTest` + `WebhookFanoutTest` по разделению ответственности), `PostgresOutboxFanoutCrashTest`, `DeliverWebhookTest`, `MessageIdempotencyOutcomeTest` — зелёные.
    Новый тест core-only: send без webhooks-провайдера пишет строку outbox со статусом `settled` (examples).
11. Consumer rows: `webhooks`, `broadcasting`, `batteries` (full) → green receipts; строка `delivery` удалена.

Playbook P02.3:
| Симптом | Реакция |
|:--|:--|
| Двойная строка deliveries / нарушение уникальности | консюмер вызван дважды для одного intent: `OutboxWriter` должен вызывать консюмеры только при `existing === null` или статусе `open`/`pending` (examples) |
| `afterCommit` джобы не отправлены в тесте без транзакции | `OutboxWriter` открывает транзакцию сам при `transactionLevel() === 0` (как было) — сверить |
| Тест ожидает отсутствие outbox-строки при `webhooks.enabled=false` | ожидаемое изменение (D-P02-08): строка пишется со статусом `settled`; обновить ожидание + Completion Notes |
| L2/L3 гейт: webhooks импортирует internal core | см. §3.6; иное — стоп (новый импорт не из delivery) |
| `chatom:prune` вывод изменился | ожидаемо: generic строка + строки pruners (examples); обновить тест вывода |
| golden REST/events изменился | регресс → откат/разбор (outbox-семантика не должна менять wire) |
| PG crash-тест (`PostgresOutboxFanoutCrashTest`) краснеет | стоп, эскалация: нарушена атомарность intent+deliveries |

### P02.4 — attachments вон из core

1. Инструмент: `imports` → `rector` (15 renames) → Rector → `relocate` (15 строк) → `strings`.
2. Новые core-швы `Plugins/Legacy/{MessageContribution,CapabilityEvaluator,ProvidesErrorCode}.php` + методы `LegacyRegistration`
   (examples `§P02.4-seams`); переписать core-места (таблица examples `§P02.4-core-sites`: 19 файлов, before/after по каждому).
3. Attachments-стороны: `AttachmentTables` (из `defineAttachments`), `AttachmentsConfig`, `Legacy/{AttachmentMessageContribution,AttachmentPurgeParticipant,AttachmentsCapabilityEvaluator,AttachmentPanelSchema}`,
   регистрации в `AttachmentsServiceProvider::register()`; `Message::resolveRelationUsing('attachments', …)`; пайпы через `LegacyRegistration::insertSendPipe`;
   пресет `chatom.image` через `LegacyRegistration::extension`; биндинги `AttachmentProbe → NullAttachmentProbe` (если не забинден), `AttachmentStoreRepository → Eloquent…`.
4. Config: секция `attachments` + `models.attachment` + `table_names.attachments` → `packages/attachments/config/chatom-attachments.php` (`installed` ключ удалить — заменён `LegacyRegistration::provideFeature('attachments')`).
5. Удалить `ArchitectureGateScanner::TEMPORARY_CORE_COMPANION_EDGES` (P02.2) — `PackageBoundaryTest` зелёный без allowlist.
6. Core residue: `git grep -niE "attachment" packages/core/src` → только строки из `examples.md §P02.4-residue` (enum-кейсы/фича-флаги/storage kind, владельцы P04.3/P08.1/P08.2); комментарии с «Attachment» переписать без упоминаний.
7. P01.2 времянка: удалить `require-dev` core → attachments и `extra.chatom.temporary` запись (если P01.2 её добавил). `(cd packages/core && composer test)` без attachments — зелёный.
8. Проверки: golden REST (send с `attachments[]`, history, edit, upload) — **идентичны**; events — идентичны; schema — идентичны (DDL тот же).
   `verify --item=P02.4` 0; `composer check`; per-package core/attachments/voice/forum; consumer rows `core-only`, `attachments`, `batteries`.

Playbook P02.4:
| Симптом | Реакция |
|:--|:--|
| REST golden: пропало поле `attachments` в message | контрибьюция не зарегистрирована/eager-load не выполнен → `LegacyRegistration::messageContribution` в `register()` attachments |
| core-only send с `attachments[]` раньше давал `message_rejected`/`attachments_disabled`, теперь 201 без вложений | не реализован guard `MessageController::store`: при непустом `attachments` и отсутствии контрибьюции `attachments` → `MessageRejectedException(reason: 'attachments_disabled')` (examples `§P02.4-core-sites` строка MessageController; residue-строка, владелец PLAN3.P08.3); тест `CoreOnlyCapabilityTest` + новый кейс |
| Порядок пайпов изменился | `insertSendPipe` вставляет относительно якоря (`after: AuthorizeSender`, `after: PersistMentions`); проверка — `config('chatom.pipeline.send_message')` = прежний список (тест в examples) |
| `ErrorRegistry` не маппит `AttachmentTooLargeException` | исключение не реализует `ProvidesErrorCode` |
| voice: `AttachmentProbe` not found | voice импортирует новый FQCN (Rector) — выполнить `composer update 'axiomasoft/*'` |
| residue-гейт: лишняя строка | переписать комментарий без слова; если код — это недоделанный шов (стоп, если шов не описан в examples) |

### P02.6 — перенос тестов по пакетам

1. До переноса: `$PHP84 vendor/bin/pest --list-tests | grep -c '::'` → `N_before` (записать).
2. Перегенерировать классификацию на текущем дереве: `$PHP84 env PHP_PARSER_AUTOLOAD=vendor/autoload.php P02_FACTS_OUT=var/p02/facts php $PLAN/artifacts/P02-design/scripts/facts.php`
   (классы уже на новых местах → `pkgAfter` = текущий пакет) → `var/p02/facts/test-owner.tsv` (рабочий, не коммитится).
   `diff <(cut -f1,2 $PLAN/artifacts/P02-design/facts/test-owner.tsv) <(cut -f1,2 var/p02/facts/test-owner.tsv)` — различия только в файлах, изменённых/разделённых P02.3/P02.4 и удалённых P02.1 (PLAN1.P12). Цикл §P02.6-move читает `var/p02/facts/test-owner.tsv`.
3. testkit: создать `packages/testkit` (examples `§P02.6-testkit`), перенести helpers §3.8 → `Chatom\Testkit\…` (tool: `move-classes.php`
   не подходит (tests/ не в `packages/*/src`) → `git mv` + sed-замена namespace по таблице examples `§P02.6-helpers`).
4. Package TestCase (P01.2) каждого пакета → extends `Chatom\Testkit\PackageTestCase` (examples); root `tests/TestCase.php` → extends
   тот же базовый класс с полным списком провайдеров.
5. Перенос: для каждой строки owner ∉ {root} — `git mv tests/<rel> packages/<owner>/tests/<rel без сегмента Forum|Poll|Voice>`;
   owner `root-integration` → `tests/Integration/<rel без Unit|Feature>`. Скрипт-цикл examples `§P02.6-move`.
6. `Pest.php` каждого пакета: `uses(TestCase::class)->in('Unit', 'Feature')` + `require` `fakeId` из testkit (`Chatom\Testkit\fakeId` через `autoload.files`).
7. Прогон каждого пакета в изоляции (`composer test:packages`) + корень (`vendor/bin/pest`).
8. `N_after` = сумма `--list-tests` корня и 10 пакетов = `N_before` (минус 0). Иначе — найти потерянные.

Playbook P02.6:
| Симптом | Реакция |
|:--|:--|
| Тест в пакете X падает: нет класса/провайдера/таблицы пакета Y (Y ≠ зависимость X) | переклассифицировать в `tests/Integration` (+ строка в Completion Notes) |
| Тест пакета X падает из-за отсутствия FakeAttachmentProbe/драйвера | перенести биндинг в `TestCase` пакета (как корень `tests/TestCase.php:100`) |
| Тест проверяет и core, и companion (например, `PanelTablesBuilderTest`: outbox + webhook-таблицы) | разделить файл: core-ассерты остаются в core, companion-ассерты — новый файл в companion с тем же каркасом; число тестов учесть в N |
| `--list-tests` расходится | сравнить списки по имени файла; потерянный — вернуть |
| PG/concurrency тест пакета не находит `bin/actor.php` | путь к бинарю берётся из testkit (`Chatom\Testkit\Concurrency\ProcessWorker::bin()`), не относительный |

### P02.7 — JS-колокация

1. Перенос файлов: `git mv clients/client/src packages/core/js/core` (аналогично vue→`js/vue`, react→`js/react`, widget/src→`js/widget`,
   widget/demo→`packages/core/js/widget-demo`, forum/src→`packages/forum/js` (core-часть `js/core`, vue-часть `js/vue`), poll/src→`packages/poll/js/vue`,
   voice/src→`packages/voice/js/vue`, `clients/playground`→`apps/playground`). Точная таблица — examples `§P02.7-moves`.
2. Импорт-переписыватель `artifacts/P02-design/scripts/rewrite-js-imports.mjs` (examples): `@chatom/client`→`@axiomasoft/chatom`,
   `@chatom/vue`→`@axiomasoft/chatom/vue`, `@chatom/react`→`@axiomasoft/chatom/react`, `@chatom/poll`→`@axiomasoft/chatom-poll/vue`,
   `@chatom/voice`→`@axiomasoft/chatom-voice/vue`, `@chatom/forum`→`@axiomasoft/chatom-forum`, `@chatom/forum/vue`→`@axiomasoft/chatom-forum/vue`,
   `@chatom/vue/style.css`→`@axiomasoft/chatom/vue/style.css` и т.д.; то же в `*.md`, stubs (`packages/core/stubs/extension/extension-renderer-vue.stub`).
3. Файлы пакетов: `package.json`, `tsconfig*.json`, `vite.*.config.ts`, `vitest.config.ts` — examples (полные) для core, forum, poll, voice, playground;
   корень: `package.json` (private, `packageManager`), `pnpm-workspace.yaml`, `.npmrc` не нужен.
4. `.gitattributes` в core/forum/poll/voice (examples) + `.gitignore` (`packages/*/dist`, `packages/*/node_modules`, `apps/*/…`, `node_modules`).
5. `$NODE24 pnpm install` → `pnpm-lock.yaml` создан; `pnpm -r build` → dist у 4 пакетов; `pnpm -r typecheck`; `pnpm -r test`;
   `pnpm -r --filter './packages/*' exec publint`; `pnpm -r --filter './packages/*' exec attw --pack . --profile esm-only`.
6. `git rm -r clients` (оставшееся: package.json корня clients, configs) — `ls clients` → нет каталога.
7. CI/скрипты: `ci.yml` JS-шаги и `typescript-reference-consumer` (examples), `scripts/test-typescript-reference-consumer.sh` (pnpm pack),
   `scripts/generate-api-reference.php` + `tests/Consumers/Docs/api-reference-inputs.json` (источники `packages/<p>/package.json`),
   `examples/*/README.md`, `docs/reference/ts-exports.md` (генерируется), snapshot `client-surface` (путь репо, §3.11).
8. Ownership: `extra.chatom.owns.npm`: core `["@axiomasoft/chatom"]`, forum/poll/voice `["@axiomasoft/chatom-<p>"]`; `unowned_allowed.npm` = `["playground"]`;
   сканер npm (P01.3) читает `packages/*/package.json` + `apps/*/package.json` (правка `OwnershipRegistry::staticFacts` npm-ветки).
9. `git archive HEAD packages/core | tar -t | grep -cE '^packages/core/(js|package.json|tests)'` → 0 (после коммита).

Playbook P02.7:
| Симптом | Реакция |
|:--|:--|
| `pnpm install`: ERR про неразрешённые build scripts пакета X | X=`esbuild` → уже `true`; иное → `allowBuilds: {X: false}`; если после этого тест/сборка падают из-за X → `true` + Known Deviation |
| `ERR_PNPM_… Unknown setting` в `pnpm-workspace.yaml` | опечатка/лишний ключ — только `packages` и `allowBuilds` |
| typecheck vue: `Cannot find module '@axiomasoft/chatom'` | нет `paths` в `js/vue/tsconfig.json` (examples) |
| Сборка vue инлайнит core (размер dist/vue резко вырос, `grep -c ChatomClient dist/vue/index.js` > 0) | external regex не сработал — сверить `rollupOptions.external` |
| attw: `InternalResolutionError`/`NoResolution` для `./vue` (self-import) | `VERIFY-AT-EXEC` риск E5: заменить в `js/vue|react` импорты `@axiomasoft/chatom` на относительные к `../core` **только** для типов нельзя → стоп, эскалация (решение формы пакета) |
| publint: `FILE_DOES_NOT_EXIST` для CSS | `emit-theme-css` пишет в `dist/vue/` — сверить пути exports |
| playwright e2e | не входит в Validation (как сейчас в CI) |
| widget bundle тянет `@axiomasoft/chatom` как external | в `vite.widget.config.ts` должны быть `resolve.alias` на исходники и **без** external |

### P02.8 — Docs/topology + ownership strict + reconciliation

1. Docs: `docs/architecture/structure.md` (переписать под §3.1), `core-boundary.md` (outbox в core, companions через `Legacy`-швы до PLAN3.P08),
   `layering-rules.md` (рёбра D20 + forum→attachments D-P02-09), `docs/guide/installation.md` (имена, `minimum-stability` для RC); nav.
2. `.ai/guidelines/agent-entrypoint.md`: «PHP+JS under `packages/<name>/` (`js/`), apps under `apps/`» → `bash scripts/build-agent-docs.sh`.
3. Ownership strict: удалить `tests/Arch/ownership-baseline.json`; `OwnershipGateTest` — режим без baseline (examples `§P02.8-strict`), негативные фикстуры остаются.
4. Core residue-гейт `tests/Arch/CoreCompanionResidueTest.php` + `tests/Arch/core-companion-residue.json` (из P02.4 §residue) — shrink-only.
5. `LegacyRegistration` инвентарь: `tests/Arch/LegacyRegistrationTest.php` проверяет, что все классы `Chatom\Plugins\Legacy\*` перечислены
   в `docs/architecture/core-boundary.md` §«Временные швы» с владельцем удаления (P07/P08/P04.3).
6. Reconciliation: полный `composer check`, `composer test:packages`, `pnpm -r build typecheck test`, publint/attw, consumer matrix целиком,
   docs claim gate, `git archive` проверка ×4, `python3 <task>/scripts/plan-lint.py $PLAN` без новых ошибок.

## 5 Решения дизайна

| ID | Развилка | Решение |
|:--|:--|:--|
| D-P02-01 | Порядок items | P02.1 → P02.2 → P02.5 → P02.3 → P02.4 → P02.6 → P02.7 → P02.8 (LegacyRegistration нужен P02.3/P02.4; тесты двигаются после всех PHP-переносов; JS независим, но делит `ci.yml`/docs) |
| D-P02-02 | Глубина переноса и связь с P00.5 | P02 переносит в `Chatom\<Pkg>\<прежний слой>\` (карта `move-map-p02.csv`); D21-модули/`Internal` — P03.1/P03.2. P00.5 обязан взять `new_package` этих строк из нашей карты (правка Inputs P00.5); P02.2 шаг 0 — кросс-чек |
| D-P02-03 | Инструмент | `move-classes.php` (imports→rector→relocate→strings→verify), E2 |
| D-P02-04 | Внутренние версии | `self.version` + `1.0.0-rc.1` (versions map, корень, npm) + `COMPOSER_ROOT_VERSION` в изолированных установках (E1) |
| D-P02-05 | npm-имена | только P02.7 (P02.1 — Composer); P02.1 не трогает `clients/*/package.json` |
| D-P02-06 | Артефакты PLAN1 0.5.0 | удаляются в P02.1: PLAN1.P12-скрипты/тесты/квитанции, consumer-upgrade (D16: нет пути апгрейда), `docs/upgrade/packed-extraction.md`, packed-consistency проверка claim gate; claims переукореняются на перегенерированные consumer receipts |
| D-P02-07 | push | пакет удалён (D20); core сохраняет `PushDriver`, `NullPushDriver`, `PushNotificationData`, `drivers.push` |
| D-P02-08 | Семантика outbox | core `OutboxWriter` — дефолтный `OutboundEventSink`: идемпотентная вставка intent (`open`) → консюмеры (`OutboxConsumer`, регистрация через `LegacyRegistration::outboxConsumer`) в той же транзакции → `fanned` (есть работа) / `settled` (нет); core-only и `webhooks.enabled=false` теперь пишут `settled`-строку (D20: outbox — механизм core); статусы/колонки прежние; `OutboxRelay` — generic claim (SKIP LOCKED) + те же консюмеры |
| D-P02-09 | forum → attachments | существующая скрытая зависимость (`ForumAttachment extends Attachment`) объявляется `require` (`self.version`); отклонение от правила рёбер R2 §2 → `decisions/D32` (proposed), решение — PLAN3.P08.4 |
| D-P02-10 | Временные швы | один фасад `Chatom\Plugins\LegacyRegistration` + интерфейсы `Chatom\Plugins\Legacy\*`; удаление: P07 (`PanelSchemaContributor`), P04.3 (`ProvidesErrorCode`), PLAN3.P08 (остальные) |
| D-P02-11 | Config-ключи companions | `chatom-<pkg>` (файл `config/chatom-<pkg>.php`): `chatom-forum`, `chatom-voice`, `chatom-webhooks`, `chatom-attachments`; `drivers.*` и `presence.*` (TTL) — core (их читает core) |
| D-P02-12 | L1-гейт между P02.2 и P02.4 | shrink-only `ArchitectureGateScanner::TEMPORARY_CORE_COMPANION_EDGES` (4 пути §3.5), удаляется P02.4 |
| D-P02-13 | Остаточные упоминания в core | residue-список `examples.md §P02.4-residue` (enum `ErrorCode::Attachment*`, `Capability::Attachments` и его ветки в `ConfigurationDiagnostics` (`CAP-ATT-*`), фича-флаг `attachments` в `Panel`/`ChannelTypeDefinition`/`ChannelTypePresets`, `ExtensionTypeDefinition::STORAGE_ATTACHMENT`, guard `attachments_disabled` в `MessageController`, `EventFamily::$webhook`) — shrink-only гейт P02.8; владельцы P04.3/P08.1/P08.2/P08.3/P10.1 |
| D-P02-25 | `SendMessageData::$attachments` | заменяется `public array $contributions = []` (`array<string, list<object>>`, ключ = `MessageContribution::key()`); вызовы `attachments:` в коде/тестах → `contributions: ['attachments' => [...]]` (Rector не покрывает — replace по `git grep -n "attachments: "` в `new SendMessageData(`); `with()` переносит `contributions`; wire не меняется |
| D-P02-14 | Тесты | владелец = алгоритм §3.8; `packages/testkit` (`axiomasoft/chatom-testkit`, `Chatom\Testkit\`) для общих helpers и `PackageTestCase`; кросс-пакетные — `tests/Integration` |
| D-P02-15 | JS-форма core | один npm-пакет, 4 отдельные Vite-сборки (`core`, `vue`, `react`, `widget`) в `dist/<sub>`; d.ts — `vue-tsc`/`tsc --emitDeclarationOnly`; межподпутевые импорты по имени (`@axiomasoft/chatom[/vue]`) + external; widget инлайнит всё через alias; tsup удалён; CJS удалён (D27 ESM-only) |
| D-P02-16 | poll/voice экспорт | только `./vue` (+`./vue/style.css`); headless `.` появится с PLAN3.P08.3/P08.6; forum — `.` + `./vue` |
| D-P02-17 | Расположение JS-тестов | `js/**/__tests__` (как сейчас в `src/**/__tests__`) |
| D-P02-18 | Node/pnpm | `packageManager: pnpm@12.6.0`, `engines.node: ">=22"`, CI Node 24; `allowBuilds: {esbuild: true}` |
| D-P02-19 | Версии JS-тулчейна | мажоры не повышаются (vite ^5.4, vitest ^2.1, typescript ^5.7, vue-tsc ^2.2); + `publint`, `@arethetypeswrong/cli` |
| D-P02-20 | `DeliveryIntent`, `WebhookDispatcher` | `DeliveryIntent` удалён (дубль `OutboundIntent`); `WebhookDispatcher` перенесён, `dispatch()` делегирует `OutboxWriter` |
| D-P02-21 | Команды webhooks | `chatom:relay`, `chatom:redrive` сохраняют имена (переименование — P03 по glossary); `chatom:prune` остаётся core, webhook-часть — `Pruner` |
| D-P02-22 | Prune outbox по статусу `dispatched` | не исправляется в P02 (поведение сохраняется); находка F-P02-01 → P06.5 (outbox after-commit) — записать в Completion Notes P02.3 |
| D-P02-23 | Receipts consumer | перегенерируются скриптом в P02.1/P02.3/P02.8; ручная правка receipts запрещена |
| D-P02-24 | `apps/docs` | не вводится (решение PLAN3.P13); `docs/` остаётся |

Находки дизайна (не блокируют P02): F-P02-01 — `PruneCommand::pruneOutbox` удаляет только `status = 'dispatched'`,
а writer ставит `fanned|settled` → outbox не чистится (владелец P06.5). F-P02-02 — `consumer-upgrade`/P12-квалификация
несовместимы с D16 (устранено D-P02-06). F-P02-03 — forum зависит от attachments без require (D-P02-09).
F-P02-04 (найдено дизайном P03, 2026-09-27) — `git grep -F` (git 2.43, PCRE `\Q…\E`) молча не находит строки с `\E`
(`Chatom\Enums\…`), поэтому прежний `move-classes.php verify` давал ложное «чисто» для P02.3/P02.4; `verify` переписан на PHP-скан
(`artifacts/P02-design/scripts/move-classes.php`, `artifacts/P03-design/facts/dryrun-P03.md`). Команды items не меняются.


DA-04 transition: сохранить общий entrypoint `scripts/check-clients.sh` из P01.5; в P02.7 заменить npm install/build на frozen pnpm install и topological build всех пакетов до typecheck/test. Local check-affected и CI вызывают этот же entrypoint; Node 22/24 clean dist acceptance сохраняется.
