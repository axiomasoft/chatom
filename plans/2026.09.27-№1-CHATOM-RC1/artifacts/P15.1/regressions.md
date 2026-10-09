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
