# P15.1 — регрессии, найденные полным прогоном

Источник-коммит указан для дефектов, внесённых в ходе RC1; «fixture» — дефект теста/окружения, не продукта.
Коммит исправления — коммит этого item (P15.1). Логи прогонов: `var/quality/P15.1/` (не коммитятся).

Версии (dev-resolve, `composer.lock` не коммитится) и инструменты: PHP 8.4.26 (shim `var/bin/php`), pnpm 12.6.0
(pin `packageManager`, локально через `var/pnpm12`; системный был 9.12.3), PostgreSQL 17, MySQL 8.4.

## Продукт

| # | Симптом | Причина | Источник | Исправление |
|---|---------|---------|----------|-------------|
| R1 | PG: `Schema\DoctorCapabilitiesTest` — `Undefined array key "on_update"` | `SchemaComparator::foreignKeys` читал `on_update`/`on_delete` без проверки; отсутствие метаданных должно давать fail-closed `definition-unverified` | P11 (D32) | `?? null` в `SchemaComparator`; тип `ForeignKey` в `SchemaInspector` делает оба ключа необязательными |
| R2 | PG: `ApplicationApiTest` — `QueryException invalid input syntax for type uuid` вместо `ChatomException` (not found) | `EloquentChannelRepository`/`EloquentMessageRepository::find*` отправляли произвольную строку в uuid-колонку | P09/P10 (Application API) | `Support\Internal\KeyShape` + проверка формы ключа по `idStrategyKey()` пространства: недопустимая форма → `null`; запись в `tests/Arch/mutation-zones.json` |
| R8 | MySQL: ~60 падений `Unknown column 'receipt_key_hash'` (AgentCycle, EchoBot, IdempotencyReproducer, ViewerProjection, RestGolden, PipelineSafetyMatrix M5/M6/M8) | V1 baseline потерял MySQL generated-колонку, а `ConnectionIdempotencyReceiptStore` фильтрует по ней; 5-колоночный unique при ci-коллации склеивал бы `Case`/`case` | `c0d67d4b` (P07 V1 baseline) | D38: `CreateReceipts` на MySQL — `receipt_key_hash BINARY(32) STORED = UNHEX(SHA2(CONCAT(OCTET_LENGTH(c),':',c,…),256))` по 5 частям ключа, unique `receipt_key` по нему; `MySqlReceiptKeyTest` (operation ≤ VARCHAR(64)) |
| R9 | MySQL: `MysqlIndexChoiceTest` — `webhook_deliveries` берёт `status_next_retry_idx` над всеми leased-строками / full scan | OR двух ветвей по одной ведущей `status`: оптимизатор покрывает обе ветви одним индексом и index_merge не рассматривает (optimizer trace) | `0fb63ae2` (P03.2) | `RelayCommand::redispatchDueRetries` — `UNION ALL` непересекающихся ветвей, каждая берёт свой индекс; testkit `QueryTrace::selects()` распознаёт `(select …) union …` (`QueryTraceTest`) |
| R10 | MySQL: `EchoBotScenarioTest` — повтор job поднимает ревизию черновика 2→3 | `MessageAgentReply::revise` сравнивал документы `===`, а MySQL JSON переупорядочивает ключи сохранённого content | `62987df5` (agents SPI) | сравнение `CanonicalJson::of()` (вынесено из `DocumentValidator`; `CanonicalJsonTest`, mutation-zones) |
| R11 | MySQL: Bench `DatasetGeneratorTest`/`DirectRunnerTest` — duplicate `reactions_message_user_emoji_unique` | при `utf8mb4_unicode_ci` (дефолт Laravel) эмодзи вне BMP равны (`'👍' = '😂'` на 8.4.11): вторая реакция пользователя отвергается, `WHERE emoji = ?` задевает чужую | `c0d67d4b` (V1 baseline) | D39: `CreateReactions` на MySQL — `emoji` с `utf8mb4_bin`; тест «разные эмодзи одного пользователя» (`BroadcastDomainEventsTest`); follow-up — аудит остальных идентификаторных колонок |

## Consumers (V6)

| # | Симптом | Причина | Источник | Исправление |
|---|---------|---------|----------|-------------|
| R3 | `laravel-comments`: `ChatManager::extend()` undefined | `extend()` удалён вместе с registration bridge | `356accea` (P08.5) | пример регистрирует `RecordingBroadcastPlugin` + `DriverFactory` через `Plugins::add` |
| R4 | `chatom:space:migrations` не существует | команда заменена на `chatom:schema:sync` | P03/P05 | `scripts/test-laravel-reference-consumer.sh`, README примера |
| R5 | сценарий вставлял `created_by`/`user_id` и передавал строку в `ScopeResolver::identity` | типизированные акторы (`ActorRef`) | P03.4 | `scripts/laravel-comments-scenario-runner.php` |
| R6 | UX05 ждал `message.created` в core-only установке | публикация сообщений перенесена в `chatom-broadcasting` | `356accea` (P08.5) | сценарий проверяет `typing.started` через `Realtime` core |
| R7 | `P11 core archive differs from the packed P09 core receipt` | хеш исходников core изменился после P09 | P12–P13 | пересобрана ячейка `cell-php84-l13-sqlite-core` (`scripts/test-consumer-install.sh`), обновлены receipts Laravel/TypeScript consumers |

## Fixtures / окружение (PG)

| # | Симптом | Исправление |
|---|---------|-------------|
| F1 | 607 падений `AuthorizationMatrixTest` / `…SensitivityTest`: `column "id" does not exist` | `MatrixFixture::snapshot()` сортирует строки составных ключей по содержимому, а не по `id` |
| F2 | `relation "users" already exists` (EchoBot, ActorEventConformance) | `EchoFixture::createActors()` делает `dropIfExists('users')` |
| F3 | `SpaceDefinitionDrift` для тестов без RefreshDatabase | `PackageTestCase` очищает защищённую PG/MySQL БД перед сборкой схемы |
| F4 | `HttpLifecycleTest` ожидал sqlite-файл | тест учитывает PG-схему (`ownsSqlite`) |
| F5 | `ProductionGuardTest`: `InvalidConfigurationException` в teardown | `afterEach` возвращает окружение `testing` |
| F6 | `StatefulExtensionStorageTest`: `current transaction is aborted` | нарушение уникальности в savepoint (`DB::transaction`) |
| F7 | `PipelineSafetyMatrixTest`: duplicate `chatom_audit_records` | убран ручной DDL, таблицу создаёт baseline |
| F8 | `MatrixSnapshotTest`: `chatom_receipts_retention_check` | `retention => 'active'` |
| F9 | `PostgresIndexUsabilityTest`: индекс использован, но ведущая колонка `(status)::text` не распознана | `PlanAssert::pgServes` допускает cast ведущей колонки |
| F10 | `ModelEntryPointsTest`: `Channel::find('missing')` на uuid-колонке | well-formed отсутствующий ключ (поведение Laravel на PG) |
| F11 | `composer check`: `LaravelReferenceConsumerTest` во время обновления receipts | перезапущен после R7 |
| F12 | MySQL: полный suite >8 ч (fsync на DDL) | `scripts/db-test-env.sh`: опция `DB_FAST=1` (tmpfs, без fsync); поведение по умолчанию не меняется |

## Fixtures / окружение (MySQL)

| # | Симптом | Исправление |
|---|---------|-------------|
| F13 | `SAVEPOINT trans2 does not exist` (ExtensionActionRoundTrip, BroadcastViewerExtensionState, IdempotencyReproducer, PipelineSafetyMatrix M14); строки тестов переживали teardown | `CounterExtensionFixture` на MySQL внутри транзакции RefreshDatabase завершает её rollback, выполняет DDL и открывает заново (DDL = implicit commit); M14 node.act ставит фикстуру до записей |
| F14 | REG-CH-004/006, MessagePayloadBudget: `InvalidSchema`/`InvalidConfiguration` в teardown (и на PG при другом порядке) | `tests/TestCase` восстанавливает загруженный chatom config/plugins перед `migrate:rollback` Testbench |
| F15 | JSON-атрибуты/`data`/`meta`/content из БД: порядок ключей MySQL ≠ отправленному | сравнение `toEqual` (NodeVersionPolicy, ExtensionActionRoundTrip/ReviewFixes, StatefulExtensionStorage, HttpAccessLayer, MessagePayloadBudget, SendMessageAttachments) |
| F16 | `MysqlIndexChoiceTest`: outbox/attachments/pins/members/unread на 12–42 строках, где фильтру отвечают все строки | `PerformanceDataset::seedBackground()` (чужие каналы, завершённая работа) как `seed` строк каталога (D26 §9.2); FORCE INDEX не используется |
| F17 | `QueryPathTest` пинил драйвер `sqlite`/`pgsql` | манифест допускает `mysql` |
| F18 | зависший чанк V4 integration-b прошлой сессии (44 мин, код менялся под ним) | контейнеры удалены по ID; его 15 файлов вошли в финальный V4 |
| F19 | первый полный прогон: `BaselineCapabilitiesTest`/`TwoSpaceMatrixTest` — `receipt_key_hash` unverified и nullable на MySQL | D38 доведён: шаг `LENGTH(...)` + `NOT NULL`; `SchemaInspector` снимает экранирование выражения MySQL и подтверждает его на 8.4; грамматика `SchemaExpression` — `unhex/sha2/concat/length` с арностью; `SchemaComparator`/`ColumnShape` проверяют `binary(32)`; golden `ddl-mysql.sql` перегенерирован |
| F20 | случайный порядок (PG и MySQL): `chatom_channels doesn't exist`, `users already exists`, teardown `InvalidSchema` | `tests/TestCase`: сброс `RefreshDatabaseState` после отката схемы Testbench, восстановление конфига только при некомпилируемых definitions; `EchoFixture` удаляет свою `users`; `SweepOutcomeTest` возвращает фасад Artisan |
| F21 | `REG-CH-007`: путь подпроцесса после переноса suites (`9a58bcad`) | cwd `packages/core`; `REG-N02` — known-red по ledger (вне default suites) |
| F22 | параллельные V1/consumers рядом с DB-чанками: разовый `Path must not be empty` (общий skeleton Testbench) | проверки выполняются последовательно; тест зелёный изолированно |
| F23 | ревью grok (ATTENTION, Major): `toEqual` для JSON из БД прощал и типы (`"2"`=`2`, `1`=`true`) | ожидание `toBeSameJson` (`tests/Pest.php`): `CanonicalJson::of()` с обеих сторон и строгий `toBe` — игнорируется только порядок ключей; 7 файлов перегнаны на SQLite и MySQL (117 passed) |

## Итоговые проверки (финальный код)

| Проверка | Результат | Лог |
|---|---|---|
| V1 `composer check` | exit 0; pest 2694 passed, 68 skipped | `var/quality/P15.1/final/V1.log` |
| V2 `test-quality-packages.sh --packages=all` | exit 0 (10 пакетов) | `var/quality/P15.1/final/V2.log` |
| V3 PostgreSQL 17 (6 чанков default suites) | exit 0; 2744 passed | `var/quality/P15.1/final/pgsql-*.log` |
| V4 MySQL 8.4 (6 чанков default suites) | exit 0; 2728 passed | `var/quality/P15.1/final/mysql-*.log` |
| V5 JS | exit 0 (JS не менялся с прогона) | `var/quality/P15.1/final-run2/V5.log` |
| V6 reference consumers | exit 0 после пересборки receipts core | `var/quality/P15.1/final/V6.log`, `P09-core-cell.log` |
| Ревью grok/grok-4.7/high | ATTENTION → находка исправлена (F23) | `review-grok.json`, `review-grok.jsonl` |

Чанки V3/V4: `tests/Unit tests/Arch tests/Consumers tests/Golden tests/Performance` + `tests/Feature` + `tests/Integration` (3 группы, Security отдельно); `tests/Regression` вне default suites (свой baseline, REG-N02 known-red). Feature-чанки запускались после остальных (InstallCommandTest пишет в общий skeleton Testbench).
