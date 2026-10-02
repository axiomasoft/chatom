# P07 — implementation dossier (дизайн 2026-09-27)

Нормативное приложение к `phases/P07/P07.md` и `P07.1`–`P07.6` по стандарту детализации (`plan.md` §Rules). Исполнитель читает:
свой item → §1 → §2 → нужные подразделы §3 → свою секцию §4 → §5 → `artifacts/P07-design/examples.md` (свой раздел) и `artifacts/P07-design/code/`.
Факты получены на коммите `18fdea8` (до P02): runtime-дамп текущей схемы (Testbench, SQLite) и скрипт `artifacts/P07-design/scripts/p07-facts.php`,
**спроецированы на имена после P04** (`artifacts/P04-design/facts/inventory-final.tsv`). После P06 исполнитель перегенерирует факты (`--tree=final`)
и работает по свежим строкам; числа §3 — эталон формы.

`D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P07-design`, `A=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P07` (каталог исполнения,
создаётся в P07.1). Команды — от корня репозитория.

## 0 Self-check (тест самодостаточности)

| Вопрос | Ответ |
|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Текущая схема (36 таблиц default-установки + 11 prefixed, колонки/индексы/FK) — `$D/facts/schema-current.{json,txt}`; целевая схема — **готовый код шагов** `$D/code/packages/*/src/**/Steps/V1/*` + результат их исполнения `$D/facts/baseline-sqlite.txt` (72 таблицы в 4 spaces) и DDL PG/MySQL `$D/facts/ddl-{pgsql,mysql}.sql`; сайты дискриминатора (158: 26 чтений атрибута, 3 фильтра), акторных колонок (650: 188 src), легаси-схемы (367), констант `::TABLE` (160) — `$D/facts/*.tsv` с итоговым FQCN и item; тесты, которые меняются/удаляются — §3.7; находки F-P07-01…09 — §3.2. |
| Какие решения остаются исполнителю? | P07.1 (frontier) — финальная форма SPI в пределах §4 P07.1 (варианты/критерии; отклонение — `D-P07-X<nn>`). P07.2–P07.6 — нет (§5 D-P07-01…27); зависящее от фактического результата P02–P06 (имена после `D-P04-X*`, glossary-переименования колонок P03.4) — командой §3.0/§3.9 и правилом «имя — фактическое, форма — из кода `$D/code`». |
| Чем доказывается готовность? | Validation items: `php $D/facts/schema-worked-example.php \| diff - $D/facts/schema-worked-example.out` → пусто; `tests/Unit/Schema/*` (без контейнера, G-07); `tests/Integration/Schema/*` (SQLite + PG job + MySQL job): миграция всех spaces, doctor по DA-03 capability contract, негативные контроли, repair/drift/uninstall, реальный migrator; golden DDL `tests/Golden/schema/ddl-{sqlite,pgsql,mysql}.sql` (pretend, без серверов); two-space матрица и fresh≡upgraded на PG/MySQL/SQLite; `git grep` пустой по легаси-символам; `composer check`, `composer test:packages`, `composer test:golden`, `scripts/generate-api-manifest.php --check`, `scripts/generate-schema-migrations.php --check`, docs claim gate. |

## 1 Окружение исполнения

- Как P06 (`research/P06-design.md §1`): `PHP84` (Bash function без `$`, `PHP84 php …` / `PHP84 composer …`; из P01 dossier §1, source/setup/db_use до вызова), свой `vendor/` на worktree, тесты последовательно. Хост PHP 8.3
  годится для read-only скриптов плана (`p07-facts.php`, `schema-worked-example.php`) и для харнесса `$D/facts/SchemaHarnessTest.php` в scratch-worktree.
- **PostgreSQL job и MySQL job (P01.4, D19) обязательны** для Validation P07.3–P07.6: DDL-транзакции, CHECK, триггеры, `TypeMap` PG/MySQL
  проверяются только там. Локально — `docker compose` сервисы P01; недоступны → CI-прогон ветки, ссылка на прогон в Completion Notes (без этого item не GREEN).
- Порядок items (D-P07-01): **P07.1 → P07.2 → B07-C (P07.3 + P07.4) → P07.5 → P07.6**; серия коммитов на item, кроме общей B07-C; до первого закрытия B07-C — объединённые Validation .3/.4 целиком.
  Между P07.1 и P07.3 старая схема (`SpaceTablesBuilder`, старые миграции) продолжает работать — новое ядро добавляется рядом; P07.3/P07.4 заменяют.
- Рабочий каталог — `var/p07/` (игнорируется); каталог исполнения `$A/` — факты `--tree=final`, решения frontier (`$A/decisions-P07.md`).
- Готовый код: `$D/code/packages/**` — копируется в `packages/**` **как есть** (namespaces уже финальные), затем адаптируется только в точках,
  перечисленных в runbook item (связь с P04/P05/P06-кодом). Пути `$D/code/…` ↔ `packages/…` совпадают 1:1.

## 2 Карта кода (что меняется и кем; имена после P06)

| Файл/каталог | Что сейчас (после P06) | Item |
|:--|:--|:--|
| `packages/core/src/Schema/{Contracts/SchemaComponent,Contracts/SchemaStep,Data/SchemaSpace,Enums/IdStrategy,SpaceSchema,Exceptions/*}.php` | нет (есть `Schema\Contracts\IdStrategy` — интерфейс стратегии) | P07.1 (из `$D/code`) |
| `packages/core/src/Schema/Internal/{Services/{SchemaNames,ConnectionIdentity,StorageCollisionDetector,SchemaCompiler,SchemaSpaces,LiveSchemaWriter,RecordingSchemaWriter,TypeMap,ColumnShape,ObjectDefinition,SchemaStatus,SchemaComparator},Data/{CompiledSchema,PlannedStep,SchemaObject,ExpectedSchema,SchemaFinding},Contracts/SchemaWriter}.php` | нет | P07.1 (чистые классы и их unit-тесты) |
| `packages/core/src/Schema/{SpaceTablesBuilder,IdStrategyResolver,Uuid7Ids,UlidIds,AutoIncrementIds}.php`, `Schema/Contracts/IdStrategy.php`, `Schema/Internal/Services/ChatomSchema.php` | 637-строчный builder (`createAll/createTable/createExtensionTable/expectedTables/operationalIndexes/receiptKeyConstraint`), static `ChatomSchema`, 3 стратегии + resolver по `chatom.ids.strategies` | P07.3 (удаление; стратегия → `Enums\IdStrategy`) |
| `packages/core/src/Spaces/Internal/{Services/SpaceMigrationGenerator,Console/SpaceMigrationsCommand}.php`, `packages/core/stubs/space/space-migration.stub` (после P03) | `chatom:space:migrations` — генератор «create_{prefix}_chat_tables» с датой «сейчас» | P07.3 (удаление; замена — `chatom:schema:sync`) |
| `packages/core/src/Spaces/Space.php` (после P05: frozen definition, `table()`, `idStrategyKey()`, `connectionName()`, `storageFingerprint()`, `aliasOfId()`, `featureEnabled()`, `tablePrefixValue()`) | таблица: map → prefix → `StorageSettings` | P07.1 (`SchemaSpaces::from(Space)`), P07.3 (default space prefix `chatom`, map только overrides) |
| `packages/core/src/Spaces/Models/Concerns/HasChatomSpace.php`, `packages/core/src/Support/Models/Concerns/HasChatomKey.php` | `initializeHasChatomSpace()` штампует `space` в channels/messages; `HasChatomKey` берёт strategy из `IdStrategySettings` | P07.3 (штамп удалить; `chatomSpaceId()`; ключ по `Enums\IdStrategy`) |
| `packages/core/src/Configuration/Internal/Services/{ConfigurationCompiler,RuntimeDefinitions,DefinitionsLoader}.php`, `Configuration/Data/CompileContext.php` (P05/P06) | compile stage 2 `build()`, `pipelines` в definitions, `assertStorageIsolation()` (fingerprint channels/members/messages) | P07.1 (компиляция схемы → `CompiledSchema` в definitions; identities соединений; `assertStorageIsolation` заменяется `StorageCollisionDetector` по всем таблицам всех компонентов) |
| `packages/core/src/Plugins/LegacyRegistration.php` (P02.5/P05/P06) | `stage()`, `configSections()`, … | P07.1 (`schemaComponent(class-string)`) |
| `packages/core/src/Errors/Enums/ErrorCode.php` (P04.3) | коды | P07.1 (`invalid_schema`, `schema_conflict`, `space_definition_drift`; `repair_refused` уже есть) |
| `packages/core/src/Schema/Migrations/StepMigration.php`, `Schema/Internal/Services/{SchemaStepRunner,SchemaMigrationFiles}.php`, `Schema/Internal/Data/SchemaPaths.php`, `Schema/Internal/Console/{MigrationJournal,SchemaSyncCommand,SchemaStatusCommand}.php` | нет | P07.2 |
| `packages/core/src/ChatomServiceProvider.php` | `loadMigrationsFrom(database/migrations)`, `publishes([... migrations])`, биндинги `IdStrategyResolver` | P07.2 (биндинги ядра схемы, `loadMigrationsFrom(SchemaPaths)`, команды, **удалить publishes миграций**), P07.3 (удалить биндинги старого) |
| `packages/core/src/Internal/Console/InstallCommand.php` | публикует config/миграции | P07.2 (вызывает `chatom:schema:sync`; публикацию миграций удалить) |
| `packages/core/database/migrations/*.php` (15 + outbox из P02.2 = 16) | исторические миграции через builder/`ChatomSchema`, `(new Space)->id('default')` | P07.3 (удаление; 10 тонких файлов default space генерирует `scripts/generate-schema-migrations.php`) |
| `packages/core/src/Schema/Internal/{Components/{CoreSchemaComponent,AuditSchemaComponent},Steps/V1/*}.php` | нет | P07.3 (из `$D/code`) |
| `packages/core/src/Operations/Internal/Persistence/ConnectionIdempotencyReceiptStore.php` | ловит unique-нарушение по `SpaceTablesBuilder::receiptKeyConstraint()`; пишет `space`/`actor_namespace` | P07.3 (имя — `SchemaNames::identifier($schemaSpace->databaseTable('receipts'), 'receipt_key')`; колонки `actor_type`, без `space`) |
| `packages/core/src/Audit/DatabaseAuditRecorder.php` (после P03 — модуль Audit) | `chatom_audit_records` на `db->connection()` | P07.3 (таблица/соединение default space: `SchemaSpace->table('audit_records')`, `actor_type`) |
| `packages/core/src/Diagnostics/Internal/Services/DoctorReportBuilder.php` | `expectedTables()`/`operationalIndexes()` builder-а | P07.3 (схемный срез → `SchemaDoctor` после P07.5; до P07.5 — только `hasTable` по `CompiledSchema`), P07.5 (финально) |
| `packages/core/src/Schema/Internal/Services/{SchemaInspector,SchemaDoctor}.php`, `Schema/Internal/Console/{SchemaDoctorCommand,SchemaRepairCommand,SchemaUninstallCommand}.php` | нет | P07.5 |
| `packages/attachments/{database/migrations/*,src/Internal/Schema/{AttachmentTables,AttachmentLifecycleSchema,AttachmentStagingSchema},src/Legacy/AttachmentSpaceSchema}` (P02.4) | 3 миграции, lifecycle/staging-хелперы с `hasColumn`, шов `SpaceSchemaContributor` | P07.4 (удаление; `AttachmentsSchemaComponent` + шаг из `$D/code`) |
| `packages/webhooks/{database/migrations/*,src/Internal/Schema/WebhookTables,src/Legacy/WebhookSpaceSchema}` (P02.3) | 5 миграций, шов | P07.4 |
| `packages/poll/{database/migrations/*,src/Internal/Schema/{PollTables,PollIntegritySchema},src/Models/{PollExtension,PollVote}.php,src/Handlers/PollHandler.php}` | общая для всех spaces таблица, FK на messages снят на PG (F-P07-07), `::TABLE` константы | P07.4 |
| `packages/forum/{database/migrations/*,src/Internal/Schema/*,src/ForumSpaceProvider.php}` + 15 моделей forum | 11 миграций, 9 schema-классов, 15 моделей с `TABLE = 'chatom_forum_*'`, space с картой `{name}_channels…` | P07.4 |
| `packages/core/src/Plugins/Legacy/SpaceSchemaContributor.php` (P02) | шов «companion добавляет таблицы в `createAll`» | P07.4 (удаление вместе с последним реализатором) |
| `docs/reference/data-model.md`, `docs/concepts/spaces.md` (после P03), `docs/guide/installation.md`, `docs/reference/{config-schema,commands}.md` | builder-модель, «все индексы явно именованы» (неправда, F-P07-09), `chatom:space:migrations` | P07.3 (команды/установка), P07.6 (data-model полностью) |
| `tests/Golden/schema/pgsql-default.json` (P01.5) | PG-дамп старой схемы | P07.3/P07.4 (обновить через `composer golden:update`, diff обоснован) |

## 3 Предвычисленные факты

### 3.0 Воспроизведение

```bash
php $D/scripts/p07-facts.php --out=var/p07/facts            # design-time (pre-P02, projected): discriminator 158, actor 650, legacy 367, table 160
php $D/scripts/p07-facts.php --tree=final --out=$A/facts    # execution time, after P06 (files already final; column `space`)
php $D/facts/schema-worked-example.php | diff - $D/facts/schema-worked-example.out   # пусто (pure, без vendor)
# харнесс ядра+baseline в любом checkout с vendor/ (Laravel 12/13):
cp $D/facts/SchemaHarnessTest.php tests/Feature/ && P07_CODE=$PWD/$D/code P04_CODE=$PWD/plans/…/artifacts/P04-design/code vendor/bin/pest tests/Feature/SchemaHarnessTest.php
diff p07-out/harness.out $D/facts/harness.out && diff p07-out/ddl-pgsql.sql $D/facts/ddl-pgsql.sql   # пусто (детерминирован)
```
`unprojected_src_files: 2` — `delivery/src/Delivery/DeliveryServiceProvider.php`, `delivery/src/Services/Webhooks/EventIntentFanout.php`
(файл-сплит P02.3: → `WebhooksServiceProvider` / `Outbox\Internal\Services\OutboxWriter` + `Webhooks\…\WebhookFanout`); на `--tree=final` их нет.

### 3.1 Текущая схема (дамп `$D/facts/schema-current.{json,txt}`, SQLite, Testbench, все провайдеры)

- 38 миграций; default-установка — 36 таблиц: core 8 (`chatom_{channels,members,messages,reactions,pins,mentions,receipts,audit_records}`),
  attachments 1, delivery 3 (`chatom_{outbox,webhook_endpoints,webhook_deliveries}`), poll 2, forum 15 `chatom_forum_*` + 7 таблиц forum-space
  `forum_{channels,members,messages,reactions,attachments,mentions,receipts}` (outbox/webhook forum-space делит с default — `hasTable`-guard).
- Prefixed space через builder (`crm_chat`, bigint) — 11 таблиц; **расходится** с default-установкой (F-P07-01…04).
- Автоимена индексов у 90 % индексов; `reference()` добавляет индекс на каждую ссылку → дубли (`messages.channel_id` при unique `(channel_id, position)`,
  `forum_search_document.category_id` ×2, `message_vote_stats.message_id` при PK).

### 3.2 Находки дизайна

| # | Находка (RAG:—, дамп/код) | Реакция |
|:--|:--|:--|
| F-P07-01 | `title`/`locked_at` у `channels` добавляет только миграция default (`…000011`) и forum; builder их не создаёт → в prefixed space `ChannelService::create()` пишет `title` в несуществующую колонку | baseline: колонки в `create_channels`; two-space матрица создаёт канал с `title` в prefixed space (P07.6 M3) |
| F-P07-02 | `outbox.status` default `'pending'` (миграция) vs `'open'` (builder) | baseline: без default, писатель всегда задаёт статус (P07.3 runbook шаг 9) |
| F-P07-03 | `webhook_deliveries` default-установки имеет индексы `(status,next_retry_at)`, `(status,lease_expires_at)`, `event_id`; builder — нет; unique назван по-разному | baseline: единый набор (`status_next_retry_idx`, `status_lease_idx`, unique `event_destination_unique`; отдельный `event_id` — дубль левого префикса unique, удалён) |
| F-P07-04 | Discriminator: alias-spaces делят таблицы, но строки штампуются **владельцем хранилища** (`HasChatomSpace` штампует объявленный space модели; default-модели получают DB default `'default'`; `PanelConnectionIsolationTest`: строка alias `crm-alias` сохранена как `alpha`) → колонка не различает alias-строки и не несёт информации сверх таблицы | колонка `space` удаляется из channels/messages/poll_extensions/receipts (D-P07-02); owner строки — `chatomSpaceId()` модели; `space` остаётся **данными** в outbox (id space-эмиттера) и webhook_endpoints (подписка) |
| F-P07-05 | `receipts` unique из 6 × `varchar(255)` (до 6120 байт) — на MySQL не создаётся (лимит 3072, E5); таблица без PK | baseline 2680 байт; PK не вводится (store адресует по имени unique; D-P07-15) |
| F-P07-06 | `ForumIntegritySchema` добавляет CHECK `parent_id <> id` и на MySQL, где он запрещён для колонки с `ON DELETE SET NULL` (E4) — MySQL-установка форума упала бы | CHECK только на PG |
| F-P07-07 | `chatom_poll_extensions` — одна таблица для всех spaces; FK на `chatom_messages` снят на PG, чтобы принять id forum-сообщений | per-space `poll_extensions` с настоящим FK на messages своего space |
| F-P07-08 | `attachments.size_bytes` — 32-bit (`unsignedInteger`), а P05 допускает лимит до 10 GiB; `channel_id`/`actor_*` — строки вне id strategy | `size_bytes` bigint; `channel_id` — reference + FK; актор — пара |
| F-P07-09 | `docs/reference/data-model.md` утверждает «все индексы явно именованы» и равную поддержку PG/MySQL/SQLite — неправда (F01 §Схема) | P07.6 переписывает data-model по baseline + таблица «запрос → индекс» (G-03) |

### 3.3 Baseline v1 — каталог (нормативно — код `$D/code/packages/*/src/**/Steps/V1/*.php`; результат — `$D/facts/baseline-sqlite.txt`, `ddl-{pgsql,mysql}.sql`)

Правила формы (D-P07-06/07/08): ключ — `SpaceSchema::key()` (uuid7 → `uuid`, ulid → `char(26)`, bigint → `bigIncrements`); ссылки — `reference()` без
неявного индекса; актор — `actor($t, role)` = `{role}_type varchar(32)` + `{role}_id varchar(64)`; счётчики/позиции/ревизии/попытки/размеры —
`counter()` = `unsigned bigint`; время — `time()`/`timestamps()` = `dateTime`; все индексы/unique/FK — через `SpaceSchema` с суффиксом (имя
`{таблица}_{suffix}` ≤ 63); каждый FK покрыт ведущими колонками индекса; CHECK — `checkIn()`/`check()` (PG/MySQL).

| Компонент (пакет) | Step id | Логическая таблица | Ключевое (сверх правил формы) |
|:--|:--|:--|:--|
| core | `2026_10_01_000001_create_space_state` | `space_state` | PK `space`; `id_strategy, table_prefix, table_map json?, fingerprint char(64)`; строка space пишется `backfill` |
| core | `…000002_create_channels` | `channels` | `type(64), name?, title?, description?, avatar_url(2048)?, created_by_{type,id}, settings json?, extra_data json?, frozen, revision, next_message_position, last_message_id?, last_message_at?, member_count, archived_at?, locked_at?, deleted_at?`; idx `type_idx, last_message_at_idx, last_message_id_idx` |
| core | `…000003_create_members` | `members` | `channel_id, user_{type,id}, channel_role(32) CHECK(owner,moderator,member,guest), revision, joined_at, left_at?, muted_until?, last_read_message_id?, last_read_at?, last_read_position?, unread_count, notifications`; unique `channel_user_unique(channel_id,user_type,user_id)`; idx `user_left_at_idx, roster_idx(channel_id,id), last_read_message_id_idx`; FK channels |
| core | `…000004_create_messages` | `messages` | `channel_id, position, position_source(16) CHECK(commit,backfill), revision, sender_{type,id}, type(64), content json?, body?, status(16) CHECK(sending,sent,delivered,read,pending,hidden), silent, reply_to_id?, parent_id?, thread_root_id?, reply_count, quoted_message_id?, client_message_id?, reaction_summary json?, extra_data json?, edited_at?, deleted_at?`; unique `channel_position_unique`, `channel_sender_client_unique`; idx `channel_created_at_idx`, по ссылкам reply/parent/thread_root/quoted; FK channels. **Дубль `index(channel_id, position)` удалён** |
| core | `…000005_create_reactions` | `reactions` | `message_id, user_{type,id}, emoji(64), created_at?`; unique `message_user_emoji_unique`; FK messages |
| core | `…000006_create_pins` | `pins` | `channel_id, message_id, pinned_by_{type,id}, pinned_at`; unique `channel_message_unique`; idx `message_id_idx`; FK channels, messages |
| core | `…000007_create_mentions` | `mentions` | `message_id, user_{type,id}, created_at?`; unique `message_user_unique`; idx `user_idx(user_type,user_id)` (выдача mentions пользователя — очевидный запрос); FK messages |
| core | `…000008_create_receipts` | `receipts` | без `space`; `actor_{type,id}, operation(64), target_key, client_key, fingerprint_version tinyint, fingerprint char(64), state CHECK(in_flight,committed,rolled_back), outcome? CHECK(created,unchanged), resource_type(64)?, resource_id(64)?, delivery_intent_id(64)?, retention CHECK(active,resource_deleted,resource_purged), attempt`; unique `receipt_key` (2680 байт) |
| core | `…000009_create_outbox` | `outbox` | `event_id(64) unique, space(64)` (данные), `topic?, event(128), payload json, available_at, dispatched_at?, attempts, status(24)` **без default и CHECK**; idx `status_available_at_idx` |
| audit (core) | `…000010_create_audit_records` | `audit_records` (только default space) | PK `id uuid` (генерирует recorder); `action(32), actor_{type,id}, target json, outcome(32), correlation_id(64)?, occurred_at`; idx `action_occurred_at_idx` |
| attachments | `…000101_create_attachments` | `attachments` | `message_id?, channel_id?` (FK обе), `actor_{type,id}?, type(32), url(2048), size_bytes bigint, name?, meta json?, state(16) default finalized CHECK(staging,validated,finalized,failed,deleted), storage_key(1024)?, storage_driver(64)?`; idx `message_id_idx, channel_id_idx, state_created_at_idx` |
| webhooks | `…000201_create_webhook_endpoints` | `webhook_endpoints` | `url(2048), events json, data_allowlist json?, signing_secret text, previous_signing_secret?, secret_version, previous_secret_version?, previous_secret_expires_at?, is_active, revision, space(64)` (данные), `storage_connection(64)?, delivery_scope(24) default storage CHECK(storage,space,trusted_global), scope_allowlist json?, allow_cross_scope, allow_private_network, revoked_at?, last_triggered_at?, failure_count` |
| webhooks | `…000202_create_webhook_deliveries` | `webhook_deliveries` | `endpoint_id, event_id(64)?, destination_revision(64)?, event(128), payload json, status(24)` без default/CHECK, `attempts, next_retry_at?, last_error?, lease_token(64)?, lease_expires_at?, failure_class(64)?`; unique `event_destination_unique`; idx `endpoint_id_idx, status_next_retry_idx, status_lease_idx`; FK endpoints |
| poll | `…000301_create_poll_extensions` | `poll_extensions` | без `space`; `message_id, instance_id(64), version smallint, data json?, source_type(64)?, source_id(64)?`; unique `message_instance_unique`; idx `instance_id_idx, source_idx`; FK messages (F-P07-07) |
| poll | `…000302_create_poll_votes` | `poll_votes` | `poll_instance_id, user_{type,id}, option_id(64), created_at?`; unique `instance_user_option_unique`; idx `instance_option_idx`; FK poll_extensions; CHECK `option_id <> ''` |
| forum | `…000401…000415` | `categories, tags, tag_groups, tag_group_members, topics, topic_tags, category_tag_rules, message_votes, message_vote_stats, topic_user_state, subscriptions, flags, moderation, member_trust, search_document` | как в 0.5 + правила формы; акторы `accepted_by_member, member, flagger_member, resolved_by_member, actor, author`; PK композитные для votes/topic_user_state/member_trust включают `member_type`; CHECK: `forum_mode`, `vote IN (-1,1)`, bounds, `tags.type`, `subscriptions.{target_type,level}`; PG-only: `parent_check`, cycle-guard функция+триггер (`CycleGuard`), `search_vector tsvector` + GIN |

Размеры unique на MySQL (utf8mb4, байт): receipts 2680; messages `channel_sender_client` ≤ 1548 (uuid) ; forum subscriptions 1660; остальные < 1100.
Нормированные имена: `$D/facts/ddl-pgsql.sql` (max 56 байт на baseline с префиксом `chatom_forum`).

### 3.4 Дискриминатор (`discriminator-sites.tsv`, 158 строк: 92 src, 66 tests)

| kind | Строк (src) | Действие (P07.3 core, P07.4 companions) |
|:--|--:|:--|
| `read-attribute` (`->getAttribute('space')`) | 26 | → `$row->chatomSpaceId()` (владелец хранилища строки, `HasChatomKey`; §examples P07.3-space) |
| `filter` (`->where('space', …)`) | 3 | удалить условие (`ExtensionActionService`, `ExtensionChildWriter`, `MessageExtensionResolver`): таблица узлов per space |
| `write-or-array-key` (`'space' =>`) | 55 | запись в channels/messages/узлы/receipts — удалить; outbox/webhook_endpoints/envelope/audit target/config/DTO — **не менять** (колонка-данные или не колонка); правило по таблице-цели в examples P07.3-space |
| `property-read-row` | 4 | `$endpoint->space`/`$row->space` webhook_endpoints — не менять (данные) |
| `property-read-other`, `array-read` | 70 | DTO/переменные (`$data->space`, `$context->space`) — не колонка, не менять |
| `HasChatomSpace::initializeHasChatomSpace` + `SPACE_DISCRIMINATOR_ENTITIES` | 1 файл | удалить штамп и константу |

### 3.5 Акторные колонки (`actor-column-sites.tsv`, 650 строк: 188 src в 70 файлах, 462 tests)

Правило R-ACTOR (D-P07-07): для каждой ссылки на актора колонка `N` (имя **после** P03.4 — `tests/Golden/rename-map.json` `columns`; без
переименования — имя 0.5) превращается в пару: id = `N` если оканчивается на `_id`, иначе `N_id`; type = (`N` без `_id`)`_type`.
Таблица 0.5 → baseline: `members/reactions/mentions/poll_votes.user_id → user_{type,id}`; `messages.sender_id → sender_{type,id}`;
`channels.created_by → created_by_{type,id}`; `pins.pinned_by → pinned_by_{type,id}`; `receipts/attachments/audit_records.actor_namespace+actor_id →
actor_{type,id}` (namespace **становится** type); forum: `accepted_by_member_id`, `member_id` (votes, topic_user_state, subscriptions, member_trust),
`flagger_member_id`, `resolved_by_member_id`, `moderation.actor_id`, `search_document.author_id` → `…_type` рядом.
Действие по kind: `array-key` (402, запись) — писать обе колонки из `ActorRef` (`'sender_type' => $ref->type, 'sender_id' => $ref->id`); `query`
(78) — фильтр/уникальность по паре (`where('user_type', $ref->type)->where('user_id', $ref->id)`); `property` (46) — чтение пары →
`ActorRef::of($row->x_type, $row->x_id)`; `string` (124) — сообщения/ключи массивов вне SQL → по месту (правило examples P07.3-actors). Удалить
`ActorRefs::fromStoredId()` и `chatom.actors.default_type` (P04 D-P04-11).

### 3.6 Легаси-схема и константы таблиц

`legacy-schema-refs.tsv` — 367 строк (191 src в 29 классах + миграции, 176 tests в 39 файлах); `table-constant-sites.tsv` — 160 (`::TABLE` forum/poll:
120 src — из них 101 в удаляемых Schema-классах, 19 в моделях/репозиториях/`PollHandler`/`ForumCompanionContext`). После P07.4:
`git grep -nE "SpaceTablesBuilder|ChatomSchema|SpaceMigrationGenerator|SpaceMigrationsCommand|IdStrategyResolver|Uuid7Ids|UlidIds|AutoIncrementIds|Schema\\\\Contracts\\\\IdStrategy|ForumTables|PollTables|ForumIntegritySchema|PollIntegritySchema|AttachmentLifecycleSchema|AttachmentStagingSchema|SpaceSchemaContributor|receiptKeyConstraint|expectedTables|operationalIndexes|createExtensionTable|chatom:space:migrations|::TABLE\\b" -- packages tests docs` → пусто.

### 3.7 Тесты: меняются / удаляются / должны остаться зелёными

- **Удаляются (заменяются тестами P07)**: `tests/Unit/IdStrategyTest.php`, `tests/Feature/IdStrategySchemaTest.php`, `…/SpaceTablesBuilderTest.php`,
  `…/SpaceMigrationGeneratorTest.php`, `…/AttachmentStagingMigrationTest.php`, `…/AltIdStrategyMigrationsTest.php` (после P03 — имена `Space*`).
- **Меняются (форма, не ожидания)**: `…/SpaceConnectionIsolationTest.php` (создание таблиц через runner вместо `createAll`; ожидание alias → строка в
  таблицах владельца сохраняется), `…/SpaceConsoleCommandsTest.php` (`chatom:space:migrations` → `chatom:schema:sync`), `…/MakeExtensionCommandTest.php`,
  `…/StatefulExtensionStorageTest.php`, `packages/core/tests/Feature/IdempotencyReceiptStoreTest.php` (имя constraint), `…/HasChatomSpaceTest.php` (штамп удалён → `chatomSpaceId()`),
  `…/SpaceWorkerRehydrationTest.php`, `…/SpaceScopeBoundaryTest.php`, `…/SpaceAwareSendTest.php`, `…/SpaceAwareModelTest.php`, `…/CoreOnlyCapabilityTest.php`,
  `…/SpaceRecoverySnapshotTest.php`, `…/SpaceWebhookDeliveryTest.php`, `…/NamingRetainTest.php`, `tests/Support/Forum/RenamesForumSpace.php`,
  `tests/Fixtures/Extensions/CounterExtensionFixture.php`, `tests/Arch/{ForumStructureTest,Support/ArchitectureGateScanner}.php`, `…/ContainerBindingsTest.php`,
  `…/MakeSpaceCommandTest.php`, и все тесты с акторными колонками (462 строки) — пары колонок.
- **Должны остаться зелёными без изменения ожиданий**: `packages/core/tests/Feature/Evidence/Postgres*` (11 файлов; меняется только способ создать таблицы
  prefixed space), `…/MessagePipelineAtomicityTest.php`, `packages/poll/tests/Feature/PollPostgresRaceTest.php`, `packages/forum/tests/Feature/ForumNamedPostgresTest.php`,
  golden REST/events (`composer test:golden`: wire не меняется — колонки не выходят наружу, P04.6 Resources на views).
- Базовый `tests/TestCase.php`: миграции spaces тестов — `chatom:schema:sync` во временный каталог + `loadMigrationsFrom` (examples P07.2-testcase).

### 3.9 VERIFY-AT-EXEC

| Факт | Команда проверки | Исход → реакция |
|:--|:--|:--|
| `TypeMap` pgsql/mysql | P07.6 PG/MySQL jobs: `vendor/bin/pest tests/Integration/Schema/DoctorCleanTest.php` | 0 findings на доказуемой fixture → ок; baseline unverified — по DA-03; `column-type … expected [X] actual [Y]` на неизменённой базе → исправить строку `TypeMap` на Y **для этого Blueprint-типа** (никогда не ослаблять до «любой»), запись в Completion Notes |
| `getForeignKeys()['on_delete']` на PG/MySQL — строчные `cascade`/`set null` | тот же тест | иной регистр/вид (`CASCADE`, `SET NULL`) → нормализация уже `strtolower`; иное слово (`no action` для restrict) → добавить отображение в `SchemaComparator::foreignKeys()` + unit-кейс |
| Имена CHECK на MySQL в `information_schema.table_constraints` | тот же тест (MySQL) | CHECK не найден → читать `information_schema.check_constraints` (`constraint_schema = database()`) с join на `table_constraints`; правка `SchemaInspector` + тест |
| `tests/Golden/rename-map.json` содержит `columns` P03.4 | `jq .columns tests/Golden/rename-map.json` | есть акторные колонки → применить R-ACTOR к новым именам (скрипт `apply-column-map` не нужен: шаги копируются и правятся по таблице §3.5 вручную, `git grep` старого имени в `Steps/` → пусто); нет → имена 0.5 |
| Имя класса настроек forum и ключ space после P05.3 | `git grep -n "chatom-forum.space\|class .*Settings" packages/forum/src/Internal` | конструктор `ForumSchemaComponent(string $forumSpace)` получает фактическое свойство settings |
| `Space` после P05 имеет `tablePrefixValue()`, `tableMapValue()` (или аналог) и `connectionName()` | `git grep -n "function tablePrefixValue\|function tables\b\|tableMap" packages/core/src/Spaces/Space.php` | нет публичного доступа к карте → добавить `tableOverrides(): array` (frozen) в P07.1 |
| Статусы outbox/deliveries всегда задаются писателем | `git grep -nE "insert\(|create\(" packages/core/src/Outbox packages/webhooks/src \| grep -v status` | вставка без `status` → добавить явный статус (`'pending'` для outbox, фактический начальный для deliveries) |

## 4 P07.1 (frontier) — варианты, критерии, acceptance; P07.2–P07.6 — runbooks и playbook

### P07.1 — SPI схемы, нейминг, компиляция, коллизии (frontier/high, review full)

Готовое ядро — `$D/code/packages/core/src/Schema/**` (прогнано: worked example 141 строка + харнесс `harness.out`). Frontier решает форму SPI в пределах вариантов:

| Развилка | Варианты | Критерий выбора | Рекомендация |
|:--|:--|:--|:--|
| Идентичность шага | (a) ключ `YYYY_MM_DD_HHMMSS_<name>` в `steps()`; (b) атрибут `#[Step(at:)]` на классе; (c) имя класса | стабильность имени миграции при рефакторинге класса; детерминированный порядок | (a): класс шага internal и переименовываем, id — навсегда |
| Где шаги | (a) `src/Internal/Schema/Steps/V1/*` (autoload, PHPStan); (b) `database/schema/V1_*` (каркас) | анализ/автозагрузка без доп. карты | (a) (D-P07-04; отклонение каркаса) |
| id strategy | (a) закрытый `enum IdStrategy`; (b) SPI-интерфейс стратегий | неизменность DDL выпущенных миграций | (a): кастомная стратегия меняла бы форму колонок вне шагов |
| `appliesTo` вход | (a) `SchemaSpace` (решения хранилища); (b) `Space` целиком | узкий стабильный SPI, чистая функция | (a) |
| Регистрация компонентов до PLAN3.P08 | `LegacyRegistration::schemaComponent(Application, class-string)` → PLAN3.P08.1 `PluginRegistrar::schema()` | минимальный шов | как рекомендовано |
| Где компилируется | stage 2 `ConfigurationCompiler::build()` (P05) → `RuntimeDefinitions->compiledSchema` (codec/кэш) | один компилятор, кэш под `optimize` | как рекомендовано |

Acceptance P07.1: ядро скопировано и интегрировано; `tests/Unit/Schema/{SchemaNamesTest,SchemaCompilerTest,StorageCollisionDetectorTest,ConnectionIdentityTest,
SchemaComparatorTest}.php` — кейсы worked example §1–§9 без контейнера; `tests/Integration/Schema/SpaceSchemaRulesTest.php` (Testbench, SQLite): fluent index
отклонён, FK без покрытия отклонён, чужая таблица отклонена, `checkIn` отклоняет литерал `'A B'`; boot с двумя spaces на одних таблицах →
`InvalidSchemaException` со строкой коллизии; `chatom:optimize` → `CompiledSchema` в кэше, повторная загрузка равна; `php-api.json` содержит
`SchemaComponent`, `SchemaStep` (Spi IMPLEMENT), `SpaceSchema`, `SchemaSpace` (Spi CALL), `IdStrategy`, исключения (Api). Отклонение формы — `D-P07-X<nn>`
в `$A/decisions-P07.md` + пересчёт worked example (`.out` перегенерирован, diff объяснён).

### P07.2 — исполнитель по D25 + `sync/status` (implementation/high, review full)

1. Скопировать из `$D/code`: `Schema/Migrations/StepMigration.php`, `Schema/Internal/Services/{SchemaStepRunner,SchemaMigrationFiles}.php`,
   `Schema/Internal/Data/SchemaPaths.php`, `Schema/Internal/Console/{MigrationJournal,SchemaSyncCommand,SchemaStatusCommand}.php` → `php -l` каждого → OK.
2. Биндинги в `ChatomServiceProvider::register()` — ровно `examples §P07.2-provider` (runner/doctor из `RuntimeDefinitions->compiledSchema`; `SchemaPaths` из
   `MigrationSettings->path ?? database_path('migrations/chatom')`; `MigrationJournal` с `database_path('migrations')`). → `vendor/bin/pest tests/Feature/ContainerBindingsTest.php` зелёный.
3. `boot()`: `loadMigrationsFrom(SchemaPaths->spaceMigrations)` (если каталог существует); команды `chatom:schema:{sync,status}`; **удалить** `publishes(... migrations)`
   во всех провайдерах (`git grep -n "publishes.*migrations\|publishesMigrations" packages` → пусто).
4. `InstallCommand`: после публикации config — `$this->call('chatom:schema:sync')`; публикацию миграций убрать (examples §P07.2-install).
5. `scripts/generate-schema-migrations.php` (код — examples §P07.2-generator): пишет тонкие файлы **default space** в `packages/<pkg>/database/migrations/`
   для компонентов пакета, `--check` → exit 1 при расхождении. До P07.3 компонентов нет → скрипт выводит `0 files` и exit 0.
6. `tests/TestCase.php` — `defineDatabaseMigrations()` по examples §P07.2-testcase (sync во временный каталог + `loadMigrationsFrom`), пока пустой план.
7. Тесты `tests/Integration/Schema/{StepMigrationTest,SchemaSyncCommandTest,SchemaStatusCommandTest}.php` (examples §P07.2-tests; фикстурные компоненты
   `tests/Fixtures/Schema/*`): thin files → `migrate` → журнал в порядке имён; повтор → «Nothing to migrate»; потерянная строка журнала → `schema_conflict`;
   sync `--check` = exit 1 до записи и 0 после; status: applied/pending/missing-file/orphaned/missing-object/unexpected-object.
8. Validation item целиком.

### P07.3 — baseline v1 core (B07-C, implementation/xhigh, review full)

DA-02: P07.3 + P07.4 — обязательная группа B07-C с общей атомарной приёмкой. До первого закрытия обоих items
выполнить объединение Scope/Files и Validation .3/.4. Разделение ниже обозначает владельцев файлов, а не допустимый промежуточный продукт.
P07.4 implementation начинается от принятого P07.2 совместно с P07.3, без ожидания GREEN P07.3; оба состояния остаются незакрытыми
до общего зелёного diff и full review. Закрытие .3, затем .4 допускается только с одной общей evidence-ссылкой; принимать сломанный suite запрещено.

Runbook B07-C: сначала подготовить шаги и все consumers обоих items; удалить вместе старые 16+22 миграции и legacy helpers; сгенерировать полный набор 15 default migrations; проверить глобальный timestamp order; выполнить объединённые Validation и full review. Локальные шаги ниже не являются границами закрытия.


1. `php $D/scripts/p07-facts.php --tree=final --out=$A/facts` → сравнить summary с §3 (порядок величин; расхождение > 20 % по kind — стоп, проверить P03/P06).
2. Скопировать `Schema/Internal/{Components/{CoreSchemaComponent,AuditSchemaComponent},Steps/V1/*}.php` (10 шагов); при переименованиях P03.4 — §3.5 R-ACTOR.
   Зарегистрировать компоненты в `ChatomServiceProvider` (`LegacyRegistration::schemaComponent`). → `php $D/facts/schema-worked-example.php` не нужен; `vendor/bin/pest tests/Unit/Schema` зелёный.
3. `php scripts/generate-schema-migrations.php` → 10 файлов `packages/core/database/migrations/2026_10_01_0000{01..10}_chatom_default_{core,audit}_*.php`;
   `git rm` 16 старых миграций core (список: `git ls-files packages/core/database/migrations` до шага). → `--check` exit 0.
4. Удалить `SpaceTablesBuilder`, `ChatomSchema`, `SpaceMigrationGenerator`, `SpaceMigrationsCommand` + stub, `IdStrategyResolver`, `Uuid7Ids`, `UlidIds`, `AutoIncrementIds`,
   `Schema\Contracts\IdStrategy`, `chatom.ids.strategies` (секция P05 `IdsSection`: `default` → `oneOf(['uuid7','ulid','bigint'])`, `IdStrategySettings->default` → `IdStrategy` enum);
   `HasChatomKey` — по examples §P07.3-keys. → `git grep` легаси core-символов (§3.6, без companion-имён) → пусто в `packages/core`.
5. Дискриминатор — таблица §3.4 и examples §P07.3-space: 26 `getAttribute('space')` → `chatomSpaceId()`; 3 фильтра удалить; записи в channels/messages/узлы/receipts удалить;
   `HasChatomSpace` штамп удалить. → `git grep -n "getAttribute('space')" packages` → пусто; `git grep -n "where('space'" packages` → только outbox/webhooks (данные).
6. Акторы — §3.5 R-ACTOR, examples §P07.3-actors по kind; удалить `ActorRefs::fromStoredId()`, `chatom.actors.default_type`. →
   `git grep -nE "fromStoredId|actors\.default_type|actor_namespace" packages tests docs` → пусто.
7. Receipt store: имя unique — `SchemaNames::identifier(...)` (examples §P07.3-receipts); колонки `actor_type`/без `space`. → `PHP84 composer --working-dir=packages/core test -- tests/Feature/IdempotencyReceiptStoreTest.php`; PG job после preflight: `composer --working-dir=packages/core test -- tests/Feature/Evidence/PostgresIdempotencyReceiptRaceTest.php`.
8. Audit recorder: default space таблица/соединение (examples §P07.3-audit).
9. Outbox: вставки задают `status` явно (VERIFY §3.9); `space` пишется (данные).
10. `SchemaSpaces::from()` default space: prefix `chatom`, map = только overrides `chatom.table_names` (default `[]`); `assertStorageIsolation` удалить (коллизии — компилятор P07.1).
11. `DoctorReportBuilder`: схемный срез = `hasTable` каждой таблицы `CompiledSchema` для default space (до P07.5).
    `BackfillMessagePositions` + `chatom:backfill-positions` (единственный продуктовый вызов — удалённая миграция `…000015`; D16 — нет строк без позиции) → удалить
    вместе с тестами команды (`git grep -n BackfillMessagePositions packages` → пусто; D-P07-27).
12. Тесты §3.7 (core-часть) — удалить/адаптировать; `tests/Integration/Schema/BaselineDdlTest.php` + goldens `tests/Golden/schema/ddl-{sqlite,pgsql,mysql}.sql`
    (examples §P07.3-golden-ddl) для компонентов core+audit. → `vendor/bin/pest tests/Integration/Schema/BaselineDdlTest.php` зелёный; `composer golden:update` для
    `tests/Golden/schema/pgsql-default.json` в PG job; diff в Completion Notes (ожидаемые классы изменений: колонки `_type`, bigint, datetime, имена индексов, без `space`).
13. Docs: `docs/guide/installation.md` (sync + migrate), `docs/reference/commands.md`, `docs/concepts/spaces.md` (удалить `chatom:space:migrations`, alias = та же таблица владельца).
14. Validation item целиком (PG + MySQL jobs).

### P07.4 — baseline v1 companions (часть общей B07-C) (implementation/high, review full)

1. Скопировать компоненты/шаги attachments, webhooks, poll, forum из `$D/code`; зарегистрировать в провайдерах пакетов (`LegacyRegistration::schemaComponent`;
   forum — фабрика с настройками, examples §P07.4-forum).
2. `php scripts/generate-schema-migrations.php` → attachments 1, webhooks 2, poll 2 файла default space; `git rm` старые миграции attachments 3 + webhooks 5 + poll 3 + forum 11 (+ `.gitkeep` forum); итого с P07.3 — 38.
3. Удалить `AttachmentTables`, `AttachmentLifecycleSchema`, `AttachmentStagingSchema`, `AttachmentSpaceSchema`, `WebhookTables`, `WebhookSpaceSchema`, `PollTables`,
   `PollIntegritySchema`, 9 forum Schema-классов, `ForumSchemaConnection`, `Plugins\Legacy\SpaceSchemaContributor`; секции config `chatom-webhooks.table_names`,
   `chatom-attachments.table_names` (переопределение — карта space).
4. Poll per space: модели/хэндлер резолвят таблицу по space операции (examples §P07.4-poll); `ExtensionChildWriter` без `where('space')`.
5. Forum: space по умолчанию `->tablePrefix("chatom_{$id}")` без карты; 15 моделей — `getTable()` из forum-space (`UsesForumSpace` + логическое имя; examples §P07.4-forum);
   `::TABLE` константы удалить (19 src-сайтов §3.6 → `ForumTables::physical()` недопустим — только модель/space).
6. Attachments: `channel_id` reference (запись — id канала space), актор — пара; `size_bytes` int→bigint в DTO/валидации без изменений.
7. Тесты §3.7 (companion-часть); goldens DDL перегенерировать (все компоненты) → `BaselineDdlTest` зелёный; `$D/facts/baseline-sqlite.txt` = дамп SQLite теста
   `tests/Integration/Schema/BaselineDumpTest.php` (examples §P07.4-dump) — **равенство** (кроме порядка строк — нормализовано).
8. `git grep` §3.6 → пусто. Validation item целиком (PG + MySQL jobs).

### P07.5 — doctor/repair/uninstall, partial failure (implementation/high, review full)

1. Скопировать `Schema/Internal/Services/{SchemaInspector,SchemaDoctor}.php`, `Console/{SchemaDoctorCommand,SchemaRepairCommand,SchemaUninstallCommand}.php` (`SchemaComparator`/`SchemaFinding` — с P07.1); зарегистрировать команды.
2. `DoctorReportBuilder` схемный срез → `SchemaDoctor::inspect()` по каждому space (finding → `DoctorFinding` код `schema.<kind>`).
3. Тесты `tests/Integration/Schema/{DoctorCleanTest,DoctorNegativeControlsTest,RepairTest,DriftTest,UninstallTest,PartialFailureTest}.php` = сценарии `$D/facts/harness.out` §1–§7
   (ожидаемые строки findings — оттуда); PG: партиальный сбой шага откатывает DDL целиком (шаг с исключением после `create` в фикстуре); MySQL: таблица остаётся →
   `objectsExist` → repair refused (индекс не создан) → ручное удаление в тесте → migrate проходит.
4. Validation item целиком.

### P07.6 — two-space матрица, fresh≡upgraded, docs (implementation/high, review full)

1. `tests/Integration/Schema/TwoSpaceMatrixTest.php` — M1–M8 (examples §P07.6-matrix): shared DB + разные prefix; разные connections; одинаковые/разные модели;
   uuid7 vs bigint; разные features (схема одинакова); плагин добавлен позже (sync+migrate) = fresh; queue job сохраняет space (`chatomSpaceId()` после
   десериализации); два lifecycle в процессе (P05 `ContainerLifecycleTest` шаблон); падение миграции space B не трогает A (фикстурный шаг бросает).
2. `tests/Integration/Schema/FreshUpgradedTest.php` — нормализованный дамп (`SchemaDump::normalize()`, examples §P07.6-dump) (a) всё сразу vs (b) core → migrate →
   регистрация остальных компонентов → sync → migrate; равенство на SQLite, PG job, MySQL job.
3. G-01: `UninstallTest` по каждому компоненту (poll, webhooks, attachments, forum, audit): uninstall → нет остатков (таблиц/функций/триггеров) → повторный migrate восстанавливает.
4. JSON-правило: `tests/Arch/SchemaJsonColumnsTest.php` — множество JSON-колонок baseline = allowlist examples §P07.6-json (с причиной); лишняя → fail (негативная фикстура).
5. Docs: `docs/reference/data-model.md` генерируемый блок (таблицы/колонки/индексы из `RecordingSchemaWriter`, `scripts/generate-data-model-doc.php --check`) + ручная
   таблица «запрос → индекс-владелец» (G-03, examples §P07.6-queries); `docs/advanced/schema.md` (steps, sync, status/doctor/repair/uninstall, forward-fix, custom columns).
6. VERIFY §3.9 на PG/MySQL — строки Completion Notes.
7. Validation item целиком.

### Failure playbook (все items)

| Класс падения | Реакция |
|:--|:--|
| `LogicException … must be declared through SpaceSchema` / `lead no index` в тесте | шаг нарушает правило формы → исправить **шаг** по каталогу §3.3 (не ослаблять правило) |
| `InvalidSchemaException` при boot тестов | прочитать строки проблем; коллизия в фикстуре теста → дать space свой `tablePrefix()`; в продуктовой конфигурации — стоп и эскалация (дизайн §3.3 неверен) |
| doctor на свежей базе содержит неоговорённые findings на PG/MySQL | VERIFY §3.9 строка `TypeMap`/FK/CHECK; иное — стоп, запись находки |
| `schema_conflict … already exist` в тестах | тест не изолирует базу (`RefreshDatabase` + sync-каталог); не глушить исключение |
| `space_definition_drift` в тестах | тест меняет определение space после migrate — пересоздать базу в тесте или использовать новый space id |
| MySQL `Specified key was too long` | unique каталога превышает 3072 байта → стоп: пересчитать §3.3, решение `D-P07-X*` (сократить длину колонки) |
| PG `no unique constraint matching given keys` | self-FK до PK: шаг не вызывает `key()` первым → исправить шаг |
| golden REST/events изменился | колонка утекла в Resource/событие → вернуть форму wire (P04.6 views), не обновлять golden |
| Evidence PG-тест изменил ожидание | запрещено; только способ создать таблицы/колонки пар |
| Иное непредусмотренное | стоп, `Escalation Needed: yes` с командой воспроизведения |

## 5 Решения дизайна

| # | Тема | Решение |
|:--|:--|:--|
| D-P07-01 | Порядок | P07.1 → P07.2 → B07-C (P07.3 + P07.4) → P07.5 → P07.6, последовательно |
| D-P07-02 | Дискриминатор | F-P07-04: alias-spaces делят таблицы, но строки несут id владельца хранилища → колонка не различает строки; удалить `space` из channels/messages/poll_extensions/receipts (и их индексов); владелец строки — `chatomSpaceId()` модели. `space` в outbox (эмиттер) и webhook_endpoints (подписка) — данные. `aliasOf` сохраняется |
| D-P07-03 | Схема = f(хранилище) | схема space = функция (id strategy, prefix/map, применимые компоненты); feature flags схему **не** меняют: все core-таблицы и `extra_data` создаются всегда |
| D-P07-04 | Шаги и компоненты | классы шагов `src/Internal/Schema/Steps/V1/*` (internal); идентичность — step id `YYYY_MM_DD_HHMMSS_<name>` (навсегда); компонент — `SchemaComponent` SPI (`id/tables/steps/dependsOn/appliesTo`); регистрация до PLAN3.P08 — `LegacyRegistration::schemaComponent()` |
| D-P07-05 | Владение таблицами | шаг создаёт/меняет только `tables()` своего компонента; FK — только на таблицы своих `dependsOn`; `SpaceSchema` бросает `LogicException` |
| D-P07-06 | Id strategy | закрытый `enum IdStrategy {uuid7, ulid, bigint}`; формы колонок заморожены в `SpaceSchema`; интерфейс/классы стратегий и `chatom.ids.strategies` удаляются; стратегия space неизменна (space_state) |
| D-P07-07 | Акторы | пара `{role}_type varchar(32)` + `{role}_id varchar(64)` независимо от стратегии space (D31, `ActorRef` лимиты); правило R-ACTOR §3.5 |
| D-P07-08 | Типы | счётчики/позиции/ревизии/попытки/размеры — unsigned bigint; время — `dateTime` (E6); DB `enum` не используется; строки с явной длиной там, где участвуют в ключах |
| D-P07-09 | Публикация миграций | не публикуются ни одним пакетом (E8); default space — `loadMigrationsFrom` пакета |
| D-P07-10 | Имя миграции | `{step timestamp}_chatom_{spaceSlug}_{component}_{name}`; slug `[a-z0-9_]`, 1..32, уникален; default space id — только `default` |
| D-P07-11 | Где файлы | default space — статические файлы в пакетах (`scripts/generate-schema-migrations.php --check`); остальные (включая forum-space) — `chatom:schema:sync` в `MigrationSettings->path ?? database/migrations/chatom` (регистрируется `loadMigrationsFrom`); `chatom:install` вызывает sync; никогда не перезаписывает |
| D-P07-12 | Отпечаток space | строка `space_state` (одна на space, в базе space): id strategy, prefix, map, sha256; соединение не входит; каждый шаг после первого проверяет → `space_definition_drift`; смена определения — только `repair --accept-definition` после doctor = 0 |
| D-P07-13 | Коллизии | компиляция: `(ConnectionIdentity, connection prefix + таблица)` уникальны по всем spaces × компонентам; identity = driver+host+port+database(+search_path PG); shared storage не поддерживается (отказ PLAN1 сохранён) |
| D-P07-14 | Partial failure | один шаг = одна таблица с индексами/FK/CHECK; PG — транзакция мигратора; «объект есть, журнала нет» → `schema_conflict` с командой repair; никакой авто-починки |
| D-P07-15 | receipts | без PK (store адресует unique по имени `…_receipt_key`, детерминированному через `SchemaNames`); 2680 байт на MySQL |
| D-P07-16 | Doctor | ожидаемая схема = запись шагов из журнала через `RecordingSchemaWriter`; сравнение таблиц/колонок (полный тип `ColumnShape`, nullability)/PK/индексов по имени/FK (имя; SQLite — сигнатура)/объектов по определениям (или unverified); default-значения — не doctor (fresh≡upgraded) |
| D-P07-17 | Repair/uninstall | repair: только запись журнала при точном совпадении объектов шага или `--accept-definition`; uninstall: down() в обратном порядке, отказ при применённых зависимых, `--force` в production/non-interactive |
| D-P07-18 | audit_records | компонент `audit` (пакет core) только в default space; recorder пишет в default space |
| D-P07-19 | JSON-правило | JSON только для колонок вне order/filter/unique/authorization/retention; allowlist с причиной — arch-тест P07.6 |
| D-P07-20 | Forum | логические имена без `forum_`; forum-space prefix по умолчанию `chatom_{id}`; модели резолвят таблицу из forum-space (не константы); PG cycle guard — функция+триггер, имена через `name()`; CHECK parent только PG (F-P07-06) |
| D-P07-21 | Poll | per-space таблицы, FK на messages восстановлен (F-P07-07); таблица — по space операции |
| D-P07-22 | Хелперы шагов | шаг не зовёт изменяемые хелперы; `SpaceSchema` заморожен (новая форма — новый метод); общий для двух шагов код (forum `CycleGuard`) — часть V1, не редактируется после релиза; golden DDL (`tests/Golden/schema/ddl-*.sql`) ловит любое изменение вывода выпущенных шагов |
| D-P07-23 | Golden-схема P01.5 | `pgsql-default.json` обновляется в P07.3/P07.4 через `composer golden:update` с классами изменений в Completion Notes |
| D-P07-24 | Индексы | только в каталоге §3.3: дубли (левый префикс unique/PK) удалены, очевидные добавлены (`mentions.user_idx`, `attachments.state_created_at_idx`, `channel_id_idx`); профильные — PLAN3.P11 |
| D-P07-25 | Space prefix | каждый не-default schema space обязан иметь `tablePrefix()` (карта только переопределяет); default — `chatom` |
| D-P07-26 | Маршруты items | После DA-02, синхронно §3 Routing: P07.1 solo frontier/high full; P07.2 solo impl/high full; B07-C required = P07.3 + P07.4 impl/xhigh full (максимум группы), атомарная приёмка; B07-D recommended = P07.5 + P07.6 impl/high full |
| D-P07-27 | Backfill позиций | `BackfillMessagePositions` и его команда удаляются (единственный вызов — сквошенная миграция; установок нет, D16); `PositionSource::Backfill` и CHECK-значение `backfill` остаются (enum публичен, P04) |

## 6 Для последующих фаз

- PLAN3.P08.1: `LegacyRegistration::schemaComponent()` → `PluginRegistrar::schema(SchemaComponent)`; манифест плагина объявляет компонент; компилятор P07 не меняется.
- PLAN3.P08.2: хранение состояния узлов (`poll_extensions` → общий механизм узлов) — через `SchemaComponent` плагина; `ExtensionChildWriter` уже per space.
- PLAN3.P08.4: forum на SPI — `ForumSchemaComponent` переезжает в регистрацию плагина без изменения шагов.
- PLAN3.P08.8: внешний плагин доказывает SPI схемы (`SchemaComponent` в `examples/`), включая sync + migrate + doctor.
- PLAN3.P08.9: таблица `bots` примера — компонент примера; акторы уже парами.
- PLAN3.P11: профильные индексы — **новые шаги** (`2026_…_add_*`), никогда правка V1; `EXPLAIN`-тесты по таблице «запрос → индекс» P07.6.
- PLAN3.P13: `docs/advanced/schema.md` — вход plugin author guide (свои компоненты, префикс логических имён плагина).
- PLAN3.P14.2: матрица комбинаций пакетов: install/migrate/rollback/uninstall каждого компонента = `UninstallTest` P07.6 на артефактах.

## DA-03: границы доказательства doctor/repair (нормативно)

RecordingSchemaWriter сохраняет все атрибуты Blueprint колонок и `{kind, definition}` объектов.
ColumnShape сравнивает полный physical type: varchar/char length, numeric precision/scale, temporal precision/timezone,
MySQL unsigned и effective collation (PG schema-qualified identity / MySQL collation name); auto_increment сравнивается отдельно. Неизвестный тип/модификатор, generated column или отсутствующая
полная metadata даёт `column-definition-unverified`, а не совпадение. Defaults/comments исключены явно (проверяет fresh≡upgraded).
SchemaInspector получает полный `type` Laravel introspection, PG pg_get_expr/pg_get_triggerdef/pg_get_functiondef,
MySQL check_clause + enforced и action_statement. Только CHECK с одним lowercase identifier, оператором сравнения и integer
имеет доказанную нормализацию (внешние скобки/кавычки identifier); другая SQL-форма, IN/ANY/casts, trigger/function
возвращает `object-definition-unverified`, даже при одинаковом имени/тексте. Это намеренное сужение auto-repair;
неподдерживаемая эквивалентность не предполагается. CHECK NOT ENFORCED/NOT VALID тоже не совпадает.
SQLite не доказывает varchar/decimal limits: такие колонки дают unverified. Пробелы/скобки внутри произвольного SQL не стираются.

Каждый finding, включая unverified, блокирует repairStep и acceptDefinition (`repair_refused`); journal не меняется.
На полностью доказуемой fixture doctor = 0, repair пишет ровно один migration row. На полном V1 baseline возможны
unverified findings (IN checks, cycle guard, SQLite lengths); doctor сообщает их и exit 1. Это не повод переписать DDL
или пометить их как совпадающие: оператору доступна диагностика/ручная проверка, автоматическое принятие запрещено.
Контракт DoctorCleanTest теперь означает: 0 на доказуемой fixture; на V1 — точный ожидаемый список unverified без других
расхождений. DoctorCapabilitiesTest отдельно фиксирует эти границы; fresh≡upgraded остаётся обязательным независимым DDL-тестом.
Текущий harness.out перегенерирован на SQLite с unverified/refusal; прежний вывод сохранён как artifacts/design-remediation-2026-09-27/harness-before-da03.out и больше не является эталоном.

PG/MySQL acceptance: RepairProofTest содержит positive exact schema; varchar(64)→varchar(1), decimal scale, timestamp precision, collation,
same-name CHECK(true), same-name CHECK(score >= -1), missing metadata, unsupported identical definition; дополнительно
MySQL unsigned и NOT ENFORCED, PG NOT VALID. Каждый negative — repair_refused и неизменный migrations journal.
Дизайн-проба: `php plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/design-remediation-2026-09-27/schema-proof.php pgsql` (или mysql)
в тестовом PHP-образе P01, на собственных БД по README evidence. Не заменяет full product suite.


Окружение DB acceptance: тестовый Dockerfile P01 (`artifacts/P01-design/code/env/Dockerfile`), оба PDO драйвера и preflight research/P01-design.md §1 обязательны. P00 measurement image не подходит для DB suites.

## DA03 round2 — FK actions и граница constraint proof

Recorder сохраняет полные FK `definition` attrs и обе actions (неявная action = NO ACTION только в expected Blueprint,
никогда не подставлять default вместо отсутствующей actual metadata). Inspector читает обе actions через Laravel,
дополняет catalog metadata: schema target, MATCH, deferrability/deferred, validation/enforcement, inheritance и
PG delete-column subset. Comparator: mismatch → foreign-key-shape; missing/unsupported → foreign-key-definition-unverified;
оба пути → repair_refused до записи MigrationJournal. MySQL InnoDB RESTRICT ≡ NO ACTION (немедленные constraints);
для PostgreSQL эквивалентность не заявляется. Обычный validated/nondeferrable MATCH SIMPLE FK поддержан;
expected deferrable/notValid/любые неизвестные attrs (даже если грамматика их проигнорировала) консервативно refused.
SQLite pragma не доказывает deferrability: FK unverified. Defaults/comments остаются вне proof scope.

Иные modifiers не теряются: recorder хранит index_definitions. Ordinary nonunique btree индекс доказуем только с catalog
проверкой отсутствия predicate/expression/INCLUDE/custom opclass/collation/order/prefix/invisible/invalid flags.
PK/UNIQUE modifiers (включая deferrable и NULLS NOT DISTINCT) пока не имеют полного proof: **все PK/UNIQUE unverified**,
даже при совпадении имени/колонок. Это сознательное сужение repair; ordinary FK positive fixture имеет только nonunique
индекс, referenced parent — уже существующая fixture dependency. Полный baseline doctor=0 / auto-repair не обещается.
CHECK сохраняет прежнюю узкую grammar + enforcement и теперь отказывает для PG NO INHERIT/inherited metadata.
Functions/triggers и недоказуемые catalog definitions также refused, общего SQL parser нет.

Future `tests/Integration/Schema/RepairProofTest.php` и `DoctorCapabilitiesTest.php` обязаны покрывать PG/MySQL:
положительный ordinary FK, same-name ON UPDATE CASCADE vs expected NO ACTION, ON DELETE drift, отсутствующие action/proof
metadata, неизвестные expected attrs; PG deferrable/deferred/NOT VALID/MATCH FULL/delete-column subset и NO INHERIT CHECK;
PK/UNIQUE unsupported modifiers; journal до/после каждого отказа идентичен. Идти через настоящий
RecordingSchemaWriter → SchemaInspector → SchemaComparator → SchemaDoctor → SchemaRepairCommand → MigrationJournal.
Сохраняются length/precision/scale/collation/CHECK regression proofs. Local env — P01 dossier §1, exact PHP84/PHP85 wrapper;
CI — `php scripts/db-preflight.php` с теми же DB_* перед suites.

Исполнимые design proofs и точные логи — `artifacts/design-remediation-2026-09-27-round2/`; прежние evidence исторические,
их hashes не перезаписываются. PHP8.5/PG18/MySQL9.7 и future product suites остаются execution commitments.

Catalog positive proof ограничен проверенными server families PG17 / MySQL8.4. PG18/MySQL9.7 остаются matrix targets; пока их metadata proof не подтверждён в P07.6, inspector возвращает unverified для constraints, а не молча переносит equivalence.

### Расширение реализации DA-03 (2026-10-01)

По поручению владельца расширено каталожное доказательство полного V1 на PG17/MySQL8.4. Это заменяет ограничения round2 выше для ordinary PK/UNIQUE, V1 IN-CHECK, PostgreSQL stored tsvector/GIN и V1 functions/triggers: правильно установленный default и forum имеют findings=0, корректный `--accept-definition` разрешён без изменения DDL или migration journal. Сравнение учитывает методы индексов, validation/enforcement, collation/unsigned и существенные PostgreSQL function/trigger modifiers; unsupported modifiers, неизвестная grammar и отсутствующие metadata по-прежнему дают unverified и запрещают repair.

Положительное доказательство и неизменность DDL/journal проверяются в `BaselineCapabilitiesTest`, `RepairTest`, `DriftTest`; отказы и неизменность journal — в `DoctorCapabilitiesTest` и `CatalogObjectsProofTest`. Two-space матрица на поддерживаемых PG/MySQL families теперь требует пустой список всех findings, включая unverified. SQLite и другие server families сохраняют прежнюю fail-closed границу. Исторические логи DA-03 выше остаются свидетельствами прежней реализации.


## D-P07-28 — DA11-01: P05 bootstrap/definitions совместимость (2026-09-29)

Owning author correction PLAN1.P07.1, dependent PLAN1.P07.2/PLAN1.P07.4 examples.
`examples.md §P07.1-integration` нормативно определяет отдельные `schema` (config reference array) и
`compiledSchema` (DDL output), static `LegacyRegistration` с Application, registration в `register()`,
stage-1 compiled settings → transient factory materialization → codec-safe copied component inputs →
static pure stage-2 compiler. Forum factory получает `CompiledSections` через `makeWith`, не settings
binding на RuntimeDefinitions. `SchemaComponentInputs` фиксирует constructor/metadata/source inputs
до cache lookup; FORMAT 3 безопасно инвалидирует delivered P06 format 2 до decode (формат 1 также отвергается). Digest включает compiled schema output;
P06 pipeline data/arguments сохраняются. Новая интеграционная acceptance suite названа в PLAN1.P07.1.

Это не новая форма публичного SPI и не повтор P05 исполнения; corrections затрагивают будущие P07
контракты/примеры. Прежние worked-example/harness/DA proofs остаются историческими. Точечная
proof `artifacts/P07-design/facts/p06-schema-integration-proof.php` + `.out` раскрывает in-memory
projection и предел проверки: реальный P05 constructor/static compiler/codec/cache shape,
после P06 сохраняет реальные 20 compiled operation graphs; не полный будущий DefinitionsLoader/Testbench/operation execution suite. Историческая pre-P06 proof `p05-schema-integration-proof.php/.out` сохранена без изменения и не является текущим capture. Historical metadata recovery
не доказывает product write-site gates; оговорка findings/11 сохраняется.

## D-P07-29 — DA13-01–03: reconciliation после delivered P06 (2026-09-30)

Owner разрешил исправления и finish в этой же сессии этой моделью; источник —
`artifacts/post-p06-design-repair-2026-09-30/owner-authorization.md`.
P07 Validation/Files/runbook используют фактические root Integration и package-owned suites
core/poll/forum через их собственный Composer/Pest harness. Postgres/MySQL preflight и regression
expectations сохраняются; PHP84 — существующая Bash function без `$`, с полноценной командой.
CompileContext сохраняет P06 stages/unsafePipelineReplacements до добавления новых connection inputs.
DefinitionsCache сохраняет codec-encoded context, refusal unsafe optimize и переходит FORMAT 2 → 3.
Previous-format 2 отказывает до decode; старые format-1 captures остаются историческими.

Current proof `artifacts/P07-design/facts/p06-schema-integration-proof.php/.out` — 18 PASS,
сохраняет все 20 реальных compiled operation graphs и сравнивает их с delivered P06 compiler.
Это in-memory projection compilation/cache, а не product operation execution или полный будущий
DefinitionsLoader/registry/boot suite. Historical p05 proof/output остаются без изменений.
Digest-bound current evidence:

- `p06-schema-integration-proof.php`: SHA-256 `a8a6c489e3a67b0f026987d8768f5f4602b9ce26b6a6ac4a9e5ce2dfc1449b79`.
- `p06-schema-integration-proof.out`: SHA-256 `609e4710d108bb60507f365268b2e52b061d50e311d0bb2adb4e51164289494d`.

Focused validation: `artifacts/post-p06-design-repair-2026-09-30/focused-validation.json`.
Independent current-fingerprint audit GREEN здесь не заявляется; owning repair recheck не заменяет его.
