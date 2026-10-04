# P08 — досье дизайна (Plugin SPI, nodes, companions, frontend, testkit, acme-badge, Agent SPI)

**Автор:** claude-opus-5-5/high, `task:plan-design 2026.09.27-№1-CHATOM-RC1 P08`, 2026-10-01.
**Базис:** HEAD `e4529945` + незакоммиченное P07-ревью (D02). Факты — `artifacts/P08-design/facts/*` (команда в первой строке файла).
**Нормативные сигнатуры и алгоритмы:** `artifacts/P08-design/examples.md` (§Ex-1…§Ex-11). **Ресерч:** `research/P08-design-rag.md` (E1–E16).

## 0 Self-check (тест самодостаточности)

| Item | Класс | Что исполнитель ищет сам | Какие решения остаются | Доказательство готовности |
|:--|:--|:--|:--|:--|
| P08.1 | frontier | — (карта §2, факты §3) | внутреннее устройство компилятора и plugin-операций (варианты §4.1, критерии и acceptance фиксированы) | Validation P08.1 |
| P08.2 | impl/xhigh | — | — (таблица §Ex-7, runbook §4.2) | Validation P08.2 |
| P08.3 | impl/high | — | — (маппинг §Ex-1, образец §Ex-6, runbook §4.3) | Validation P08.3 |
| P08.4 | impl/xhigh | — | — (D04, runbook §4.4; операции forum — таблица §3.6) | Validation P08.4 |
| P08.5 | impl/high | — | — (runbook §4.5) | Validation P08.5 |
| P08.6 | impl/high | — | — (§Ex-8, runbook §4.6) | Validation P08.6 |
| P08.7 | impl/high | — | — (§Ex-9, runbook §4.7) | Validation P08.7 |
| P08.8 | frontier | — | исправления SPI, если пример вскрыл барьер (D-P08-X*) | Validation P08.8 |
| P08.9 | frontier | — | внутренности draft/revise, хранение глубины цепочки (варианты §4.9) | Validation P08.9 |

Факты, которые не могли быть собраны при дизайне: `VERIFY-AT-EXEC` §4.0 (состояние PLAN2.P07), §4.4 V-1 (forum операции — точные
side effects каждого Action на текущем коде, команда дана).

## 1 Окружение исполнения

- PHP 8.4 (`PHP84` в Validation = `php8.4` или контейнер из PLAN2 `artifacts/P01-design/code/scripts/db-test-env.sh`), Composer 2, Node ≥ 22 + pnpm (`pnpm-workspace.yaml`).
- Корень: `composer check` (lint, phpstan, rector, api-reference, schema-migrations, config-schema, pipelines-doc, data-model-doc …), `composer test`, `composer test:packages`
  (`scripts/test-packages.sh`: per-package `composer install && composer test && composer deps`), `composer test:golden`, `composer test:arch`.
- Один пакет: `(cd packages/<p> && COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install -q && composer test && composer deps)`.
- JS: `bash scripts/check-clients.sh` (install --frozen-lockfile, build, typecheck, test); один пакет: `pnpm --filter @axiomasoft/chatom-<p> test`.
- PG/MySQL — только для P08.1 (plugin operation tx) и P08.7 (schema contract): `scripts/db-test-env.sh` + `CHATOM_TEST_DB=pgsql|mysql`.
- Внешние действия (push, publish) запрещены; коммит — после зелёной Validation.

## 2 Карта кода

| Файл / каталог | Сейчас | P08 |
|:--|:--|:--|
| `packages/core/src/Plugins/LegacyRegistration.php` (~290 строк) | 28 статических швов: config/stage/schema/extension/channelType/space/capability/feature/entities/models/tables/drivers/outbox/purge/pruner/doctor/telemetry | P08.1 — делегирует в `LegacyBridge` (внутренний «псевдоплагин» `legacy.<provider>`); P08.5 — удалён |
| `packages/core/src/Plugins/Legacy/*.php` | 5 интерфейсов-швов | P08.1 — переименованы (§Ex-1 таблица) |
| `packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php:66-98,103-130` | `prepare()` берёт schema components, `inputs()` — `providedFeatures`/`stages` из LegacyRegistration | P08.1 — источник: `PluginGraphCompiler` (graph → sections/components/stages/capabilities), fingerprint включает граф |
| `…/Configuration/Internal/Services/{RuntimeDefinitions,DefinitionsCodec,DefinitionsCache}.php` | immutable снимок + кэш `bootstrap/cache/chatom.php` | P08.1 — promoted-поле `plugins: CompiledPluginGraph` |
| `…/Configuration/Internal/Sections/*` (16 core sections) | `NodesSection` (`chatom.nodes`), `ChannelTypesSection`, `SpacesSection` | P08.1 — новый `PluginsSection` (`chatom.plugins.disabled`); P08.2 — `NodesSection` удалён |
| `packages/core/src/Operations/Internal/Pipeline/{OperationDefinition,CoreOperations,PipelineCompiler,OperationRunner}.php` | core-операции, `OPERATION_ID` regex, плагины добавляют только стадии | P08.1 — `OperationDefinition` публичный + plugin operations (§Ex-4) |
| `packages/core/src/Documents/{ExtensionRegistry.php,Data/ExtensionTypeDefinition.php,Internal/ExtensionPresets.php}` | реестр узлов из config + presets (`chatom.link-card`) | P08.2 — `NodeDefinition`/`NodeRegistry`, codec/upgraders, удаление `ExtensionTypeDefinition`/`ExtensionRegistry` |
| `packages/core/src/Documents/Internal/Services/DocumentValidator.php:369-470` | shape + registry, unknown slug → `extension_not_registered` | P08.2 — версии/unknown по §Ex-7 |
| `packages/core/src/Messages/Internal/{Views/MessageViewMapper.php,Persistence/EloquentMessageRepository.php:206,Http/Controllers/MessageController.php:148,Http/Requests/SendMessageRequest.php:40,121,Services/MessageService.php:157}` | читают `LegacyRegistration::messageContributions/eagerLoads/purgeMembers` | P08.1 — читают graph через `PluginContributions` (internal сервис) |
| `packages/core/src/{Outbox/OutboxWriter.php:90,Diagnostics/Internal/Services/DoctorReportBuilder.php:87,Internal/Console/PruneCommand.php:52,108,Telemetry/Internal/Services/LabelGuard.php:58,Capabilities/Internal/Services/CapabilityCompiler.php:77,Spaces/Internal/Console/MakeSpaceCommand.php:122}` | читают LegacyRegistration | P08.1 — то же |
| `packages/core/src/ChatManager.php:35,111` | `extend(type,name,Closure)` | P08.1 — graph drivers first; P08.5 — `extend` удалён |
| `packages/core/src/ChatomServiceProvider.php:187-188,386,419-436` | core/audit schema components через LegacyRegistration; optimizes; теги rebuilders | P08.1 — встроенные компоненты; P08.4/P08.5 — rebuilders из graph |
| `packages/{attachments,voice-message,poll,forum,webhooks,broadcasting,presence,search}/src/*ServiceProvider.php` | регистрации — `facts/provider-registrations.txt` | P08.3–P08.5 — `XPlugin` + `Plugins::add` |
| `packages/forum/src/*/Internal/Actions/*.php` (10 actions, 1171 строк) | `SpaceTransactions::run` + ручная авторизация | P08.4 — операции (§Ex-4) |
| `packages/core/js/vue/content/{registry.ts,nodes.ts,extensionDefaults.ts}` | provide/inject реестры, `DEFAULT_EXTENSIONS` (`chatom.link-card`, `chatom.image`) | P08.6 — `createChatom({plugins})`, `registerNodeRenderer`; `chatom.image` → attachments JS |
| `packages/core/js/react/components/MessageBody.tsx` | рендерит `message.body` + mentions, документ не рендерится | P08.6 — `ChatomContent` для React |
| `packages/{poll,voice-message,forum}/js/vue/index.ts` | экспорт карт для `provideExtensions` | P08.6 — фабрики `poll()`, `voiceMessage()`, `forum()` |
| `packages/testkit/src/*` | `PackageTestCase`, фикстуры, `functions.php` | P08.7 — `Contracts/*ContractTestCase`, `PipelineTesting`, JS testkit |
| `tests/Arch/{LegacyRegistrationTest.php,CoreCompanionResidueTest.php,core-companion-residue.json,OwnershipGateTest.php,ApiManifestTest.php}` | гейты | P08.1/P08.3/P08.5 — обновления (см. items) |
| `tests/Consumer/matrix.json`, `scripts/test-consumer-install.sh`, `.github/workflows/ci.yml:196` | consumer matrix | P08.8 — строка acme-badge |
| `docs/architecture/core-boundary.md` §«Временные швы» | таблица legacy-швов | P08.1 — обновление, P08.5 — секция удалена |

## 3 Предвычисленные факты

### 3.1 Вызовы LegacyRegistration (`facts/legacy-method-counts.txt`, `facts/legacy-call-sites.txt`)

`stage` 28 (из них в тестах core/корня — 24; список в `legacy-call-sites.txt`), `schemaComponent` 8, `configSections` 5, `space` 4, `messageEagerLoads` 4,
`messageContributions` 4, `schemaComponents` 3, `extension` 3, `defaultDriver` 3, `telemetryLabelValues` 2, `spaceModels` 2, `purgeMembers` 2, `purgeMember` 2,
`pruners` 2, `outboxConsumer` 2, `doctorSlice` 2, остальные по 1; `spaceTables` — 0.

### 3.2 Регистрации companions (`facts/provider-registrations.txt`)

| Пакет | Plugin id | Вклады (→ registrar) | Порядок перевода |
|:--|:--|:--|:--|
| attachments | `chatom.attachments` | config(2), schema, capability `attachments` (evaluator), spaceEntity `attachments`/`Attachment`, messageContributor, purgeParticipant, 2 stages (`attachments.validate`, `attachments.persist`), node `chatom.image`, driver storage `flysystem` (default), routes, command `SweepAttachmentsCommand` | P08.3 |
| voice-message | `chatom.voice-message` (requires attachments) | config(2), node `chatom.voice-message` | P08.3 |
| poll | `chatom.poll` | schema, rebuilder `PollTallyRebuilder`, node `chatom.poll` (interactive, child-state) | P08.4 |
| forum | `chatom.forum` (requires attachments, D04) | config(3), schema, 3 stages, channelType `forum_topic`, space `ForumSpaceProvider`, rebuilders(3), routes, command `RerankTopicsCommand`, booted-hook `assertSingleContext`, 10 actions → операции | P08.4 |
| webhooks | `chatom.webhooks` | schema, config(2), spaceEntity defaults (models), outboxConsumer `WebhookFanout`, purgeParticipant `WebhookPurgeGuard`, pruner `WebhookDeliveryPruner`, healthCheck ×2, telemetryLabels `failure_class`, commands `RelayCommand`,`RedriveCommand` | P08.5 |
| broadcasting | `chatom.broadcasting` | stages (realtime after-commit), drivers broadcast `echo`,`redis` | P08.5 |
| presence | `chatom.presence` | drivers presence `cache`,`redis` (default `cache`), routes | P08.5 |
| search | `chatom.search` | driver search `database` (default), routes | P08.5 |

`loadMigrationsFrom(database/migrations)` в core/attachments/poll/webhooks остаётся: это сгенерированные P07 default-space миграции
(`scripts/generate-schema-migrations.php --check` в `composer check`), не вклад плагина.

### 3.3 Residue (`facts/residue-owners.txt`)

`PLAN3.P08.1`: Capability enum `Attachments`, ConfigurationDiagnostics ×4, Space features, ChannelTypeDefinition `attachments` ×4, ChannelTypePresets,
ConfigurationCompiler ×2, CapabilityCompiler ×1 — все про attachments → **переназначаются P08.3** (D-P08-05). `PLAN3.P08.2`: ExtensionTypeDefinition
комментарии ×7 (файл удаляется). `PLAN3.P08.3`: MessageController ×2, SendMessageRequest ×2. `PLAN3.P10.1`: EventFamily/Registry/Envelope — не P08.

### 3.4 Публичные типы (`facts/spi-types.txt`, 262 типа)

В P08 меняются: `Chatom\Plugins\LegacyRegistration` и `Plugins\Legacy\*` (удаляются/переименовываются), `Documents\ExtensionRegistry`,
`Documents\Data\ExtensionTypeDefinition` (удаляются), `Capabilities\Enums\Capability` (`Attachments` удалён), `Agents\Contracts\AgentReply` (сигнатура),
новые — §Ex-1…§Ex-11. `php-api.json` регенерируется `composer generate:api-manifest` в каждом item, менявшем публичный тип; гейт — `composer test:api-manifest`.

### 3.5 JS (`facts/js-registries.txt`)

`@axiomasoft/chatom` exports `.`, `./vue`, `./react`, `./widget`; `poll`/`voice-message` — только `./vue`; forum — `.` и `./vue`; attachments — нет JS-пакета;
React не рендерит документ (только `body` + mentions).

### 3.6 Forum actions → операции (P08.4)

| Action | Операция | Authorize-стадия | Receipts |
|:--|:--|:--|:--|
| `Topics/CreateTopicAction` | `forum.create-topic` | `forum.authorize-create-topic` (`ForumTopicAuthorization`) | да (client key `X-Idempotency-Key`, как send) |
| `Topics/AcceptAnswerAction` | `forum.accept-answer` | `forum.authorize-accept-answer` | нет |
| `Votes/CastVoteAction` | `forum.cast-vote` | `forum.authorize-vote` | нет (идемпотентно по (post, voter)) |
| `Moderation/{Flag,Hide,Restore,ResolveFlag}PostAction` | `forum.flag-post`, `forum.hide-post`, `forum.restore-post`, `forum.resolve-flag` | `forum.authorize-moderation` | нет |
| `Subscriptions/{Set,Delete}SubscriptionAction` | `forum.set-subscription`, `forum.delete-subscription` | `forum.authorize-subscription` | нет |
| `ReadState/MarkTopicReadAction` | `forum.mark-read` | `forum.authorize-read` | нет |

VERIFY-AT-EXEC V-1: `grep -n "app(\|->authorize\|abort\|throw" packages/forum/src/*/Internal/Actions/*.php` — каждая проверка доступа
в Action переносится в Authorize-стадию; если Action пишет в таблицу core (`messages`/`channels`) не через `Chatom\…\Contracts\*` API — стоп и
эскалация (нарушение «пакет не пишет в чужие таблицы»).

## 4 Runbooks, playbooks, варианты

### 4.0 Preflight (каждый P08 item, шаг 1)

```bash
grep -n "^\*\*Active:\*\*" plans/ACTIVE.md                       # ожидание: 2026.09.27-№1-CHATOM-RC1
test ! -d "plans/2026.09.26-№1-CHATOM-STABLE-API" && ls plans/archive | grep STABLE-API   # ожидание: PLAN2 в архиве
git diff --stat e4529945 -- packages/core/src/Schema/Contracts packages/core/src/Schema/Data packages/core/src/Configuration/Contracts \
  packages/core/src/Operations/Pipeline packages/core/resources/contracts/php-api.json
```

Ожидание: ACTIVE = этот план, PLAN2 архивирован, diff публичных путей пуст или содержит только изменения P07-ревью без смены
сигнатур (`git diff e4529945 -- <путь> | grep '^[-+].*public function'` пусто). Иначе — стоп, Next = `design-item` (D02 п.3).

### 4.1 P08.1 (frontier) — варианты, критерии, acceptance

Варианты сбора деклараций:
- **A (рекомендован):** `Plugins::add` хранит FQCN в контейнере; `DefinitionsLoader::prepare()` создаёт `PluginGraphCompiler`, который инстанцирует плагины
  `new $class()` и собирает `PluginRegistrar`; граф — поле `RuntimeDefinitions`; при попадании в кэш плагины не инстанцируются.
- B: теги контейнера `chatom.plugins` — отклонено: порядок тега = порядок регистрации (E16), теги резолвят через контейнер (I/O в конструкторах).

Варианты plugin operations: (a) общий `OperationRunner` + `OperationDefinition` с обязательным core-конвертом (§Ex-4) — рекомендован;
(b) отдельный `PluginOperationRunner` — отклонить, если дублирует receipts/tx.

Варианты Legacy-моста: (a) `LegacyRegistration` пишет в `LegacyBridge`, который компилятор трактует как плагин `legacy.<sha8(provider class)>`
со всеми проверками графа — рекомендован (companions работают до P08.3–P08.5, проверки дублей уже активны); (b) оставить чтение тегов до P08.5 —
отклонено: два пути чтения у consumers.

Критерии выбора: детерминизм (порядок регистрации не влияет — тест перестановки), config-cache safety (`config:cache && chatom:optimize` + load из кэша без инстанцирования),
нулевой runtime-overhead на горячем пути (consumers читают массивы из graph), один путь чтения у каждого consumer, все проверки §Ex-2 с негативным тестом.

Acceptance: Validation P08.1 (item-контракт).

### 4.2 P08.2 runbook (implementation/xhigh)

1. §4.0. → ok.
2. Создать `Documents/NodeDefinition.php`, `Documents/Contracts/{NodeCodec,NodeUpgrader}.php`, `Documents/Enums/{NodeKind,NodeStorage,ReferencePolicy}.php` по §Ex-7.
   → `composer analyse` 0 ошибок.
3. `PluginRegistrar::node(NodeDefinition)`; компилятор: проверки `NODE_UPGRADE_CHAIN`, `NODE_CHILD_STATE`, `NODE_HANDLER`, дубль slug. → unit-тесты `tests/Unit/Documents/NodeDefinitionGraphTest.php` (по одному it на код).
4. `NodeRegistry` (internal, из graph) заменяет `ExtensionRegistry` во всех потребителях: `grep -rln "ExtensionRegistry" packages tests` → 0 после шага.
   Core preset `chatom.link-card` регистрируется встроенным вкладом core (как schema components), `LinkCardData` получает `LinkCardCodec`.
5. `DocumentValidator`: ветки §Ex-7 (send/edit). Edit получает сохранённый документ (`MessageTransitions` edit-путь уже читает сообщение — передать
   `MessageDocument $stored` в validate как необязательный аргумент). → `tests/Feature/Documents/NodeVersionPolicyTest.php` (строки таблицы §Ex-7 = it()).
6. Read: `MessageViewMapper`/`ResolvedExtension` — lazy upgrade + `status`/`reason`. → тот же тест.
7. `chatom:nodes:upgrade` (`Documents/Internal/Console/UpgradeNodesCommand.php`), регистрация в `ChatomServiceProvider` commands. → `tests/Feature/Documents/UpgradeNodesCommandTest.php` (dry-run, upgrade, conflict через подмену revision, invalid → exit 1).
8. Удалить `ExtensionTypeDefinition`, `ExtensionRegistry`, `ExtensionPresets`, `NodesSection`, ключ `nodes` из `packages/core/config/chatom.php`;
   companions poll/voice/attachments временно регистрируют узлы через `LegacyRegistration::extension()` → мост переводит массив в `NodeDefinition`
   (`NodeDefinition::fromLegacyArray`, internal, удаляется в P08.5). → `composer test:packages` зелёный.
9. `composer generate:api-manifest && php scripts/generate-config-schema.php && composer check`. → зелёный; residue P08.2 записи удалены из json.

Playbook P08.2:
| Симптом | Причина | Реакция |
|:--|:--|:--|
| golden-тесты документа падают на `version` | старые fixtures без `attrs.version` | fixtures уже обязаны иметь version (валидатор P04); если нет — добавить `version:1` в fixture, не ослаблять валидатор |
| edit poll-узла отклоняется `extension_unknown_modified` | клиент меняет attrs interactive-узла | interactive-узлы меняются только через action-операцию; тест клиента исправить |
| `chatom:nodes:upgrade` на MySQL медленно | скан чанками | ожидаемо; `--chunk` ≤ 1000; индекс не добавлять (P11) |
| codec требует контейнер | нарушение G-07 | переписать codec на чистые VO; стоп, если payload требует сервиса → эскалация D-P08-X |

### 4.3 P08.3 runbook (attachments + voice-message)

1. §4.0.
2. `packages/attachments/src/AttachmentsPlugin.php` по §Ex-6: id `chatom.attachments`, package `axiomasoft/chatom-attachments`; registrar — строки §3.2.
   Capability: `CapabilityDefinition('attachments', AttachmentsCapabilityEvaluator::class, defaultEnabled: true, diagnosticCode: 'CAP-ATT-001')`.
3. `AttachmentsServiceProvider::register()` → `mergeConfigFrom` + `Plugins::add($this->app, AttachmentsPlugin::class)`; `boot()` — только `publishes` (routes/commands из graph).
4. `ChatManager::extend('storage','flysystem',…)` → `FlysystemDriverFactory implements DriverFactory`.
5. Core residue: удалить `Capability::Attachments`, attachments-строки ConfigurationDiagnostics/Space/ChannelTypeDefinition/ChannelTypePresets/
   ConfigurationCompiler/CapabilityCompiler/MessageController/SendMessageRequest (residue json → записи удаляются; `CoreCompanionResidueTest` зелёный).
   Обобщения: Space features — открытая карта capability id; ChannelTypeDefinition — `features: array<string,bool>`; `attachments_disabled` reject —
   через `MessageContributor` attachments (ключ `attachments` неизвестен core).
6. Voice-message: `VoiceMessagePlugin` (§Ex-6), `VoiceMessageNode::definition()` — `NodeDefinition::make('chatom.voice-message')->storage(NodeStorage::Attachment)`,
   `FfprobeHealthCheck` (код `voice.ffprobe`).
7. `chatom.image` node → attachments plugin (`ImagePreset` → `ImageNode::definition()`).
8. Тесты: `packages/attachments/tests/Feature/AttachmentsPluginTest.php`, `packages/voice-message/tests/Feature/VoiceMessagePluginTest.php`: plugin compiles,
   отключение `chatom.attachments` → compile error для voice (`PLUGIN_REQUIRES_DISABLED`), отключение voice → attachments работает, документ с voice-узлом читается как unknown.
   Удалить `LegacyAttachmentRegistrationTest.php` (заменён).
9. `composer generate:api-manifest`, `composer check`, `composer test`, `composer test:packages`.

Playbook: `attachments_disabled` перестал отдаваться → contributor не зарегистрирован в space без capability → проверить `CapabilityDefinition.defaultEnabled`;
`Capability::Attachments` нужен в тестах core → тест core про attachments переносится в пакет attachments (core не знает companion — принцип 1).

### 4.4 P08.4 runbook (poll + forum, implementation/xhigh)

1. §4.0; V-1 (§3.6).
2. Poll: `PollPlugin` (schema, rebuilder, node interactive child-state `NodeDefinition::make('chatom.poll')->storage(NodeStorage::ChildState, PollExtension::class, 'poll')->interactive(PollHandler::class)`).
3. Forum: `ForumPlugin` requires `chatom.attachments` (D04); вклады §3.2; `booted`-hook `assertSingleContext` → `HealthCheck` + проверка в `ForumSpaceProvider`
   (компиляционная ошибка вместо booted-assert, код `FORUM_MULTIPLE_CONTEXTS`).
4. 10 Actions → операции по §3.6: каждая Action становится `Stage` (Persist) + Authorize-стадия; контроллеры вызывают `Operations::run()`; поведение
   HTTP (коды, тела) не меняется — существующие Feature-тесты forum зелёные без правки ожиданий.
5. `docs/architecture/core-boundary.md` правило рёбер + `forum → attachments`.
6. Тесты: `packages/forum/tests/Feature/ForumOperationsTest.php` (по одной операции: unauthorized → 0 строк, outbox 0; authorized → ожидаемая запись),
   `packages/poll/tests/Feature/PollPluginTest.php`.
7. `composer check`, `composer test`, `composer test:packages`, `bash scripts/check-clients.sh`.

Playbook: Action делает два независимых коммита → операция одна транзакция; если поведение требует частичного коммита — стоп, эскалация;
`ForumCompanionContext` читает config в runtime → перевести на settings из graph (NoRuntimeConfigTest).

### 4.5 P08.5 runbook (webhooks, broadcasting, presence, search; удаление LegacyRegistration)

1. §4.0.
2. Плагины по §3.2; `WebhookBacklogDoctorSlice`/`WebhookWorkerDoctorSlice` → `HealthCheck`; drivers → `DriverFactory`.
3. Создать `packages/testkit/src/PipelineTesting.php` (§Ex-9) и перевести тесты core/корня с `LegacyRegistration::stage` (24 места) на `PipelineTesting::stage()`.
4. Удалить `LegacyRegistration.php`, `Plugins/Legacy/`, `LegacyBridge`, `NodeDefinition::fromLegacyArray`, `ChatManager::extend`, секцию «Временные швы» в
   `docs/architecture/core-boundary.md`; `tests/Arch/LegacyRegistrationTest.php` → `PluginRegistrationTest.php`: «класса `LegacyRegistration` нет, `chatom.*` пишет только core».
5. `grep -rn "LegacyRegistration\|Plugins\\\\Legacy" packages tests docs scripts` → 0.
6. `composer generate:api-manifest`, `composer check`, `composer test`, `composer test:packages`, `composer test:golden`.

### 4.6 P08.6 runbook (frontend)

1. `packages/core/js/core/plugins.ts` (§Ex-8 типы), `vue/plugins.ts` (`createChatom`, `registerNodeRenderer`, `RendererRegistry`, `ChatomRegistryError`), экспорт из `vue/index.ts`.
2. React: `react/plugins.tsx` (`ChatomProvider`), `react/content/{ChatomContent,nodes}.tsx` — порт Vue `ChatomContent` (paragraph/text/mention/link/emoji/extension/unknown).
3. Новый JS-пакет `packages/attachments/js` → `@axiomasoft/chatom-attachments` (`./vue`, `./react`): `ImageRenderer` переезжает из core; `DEFAULT_EXTENSIONS` core = только `chatom.link-card`.
4. Фабрики `poll()`, `voiceMessage()`, `forum()`, `attachments()` в `./vue` (+ `./react` для attachments/voice/poll; forum — только vue, PLAN2.D30).
5. Тесты Vitest по §Ex-8 в каждом пакете; `bash scripts/check-clients.sh`; `pnpm -r lint:package` (publint/attw).

### 4.7 P08.7 runbook (testkit)

1. `packages/testkit/src/Contracts/{Plugin,Node,Stage,Handler,Operation,Projection}ContractTestCase.php` (§Ex-9); `PipelineTesting` уже доставлен P08.5.
2. Применить к first-party: `packages/<p>/tests/Contract/<P>PluginContractTest.php` для attachments, voice-message, poll, forum, webhooks, broadcasting, presence, search;
   `NodeContractTest` для `chatom.image`, `chatom.voice-message`, `chatom.poll`, `chatom.link-card` (core).
3. JS testkit `packages/testkit/js` (`@axiomasoft/chatom-testkit`): `renderNode`, `nodeFixtures`.
4. Негативный контроль: фикстурный плагин `tests/Fixtures/Plugins/LeakyPlugin` (stage вне namespace) → `test_namespace_boundary` падает (`tests/Feature/Testkit/ContractSensitivityTest.php`).
5. `composer test:packages`, `composer test`, `bash scripts/check-clients.sh`.

### 4.8 P08.8 (frontier) — acceptance

Пример §Ex-10; барьер SPI → правка в core в этом item + `D-P08-X*` + тест на барьер. Docs `docs/advanced/plugins.md` («Writing a plugin»): manifest, registrar (таблица методов),
schema components, stages/operations, nodes (версии, upgraders, unknown), frontend factory, testkit, disable, правило payload-схем (E14).

### 4.9 P08.9 (frontier) — варианты

- Хранение глубины цепочки: (a) поле в `extra_data` сообщения агента `chatom.agent.depth` — рекомендовано (без schema step); (b) колонка — отклонить (новый V-шаг ради одного поля).
- Draft: (a) обычное сообщение, затем revise = edit-операция (revision++) — рекомендовано; (b) отдельный статус `draft` — отклонить в 1.0 (меняет `MessageStatus` wire).
- Регистрация агентов: `PluginRegistrar::agent(AgentDefinition)` (§Ex-11). Acceptance — Validation P08.9.

### 4.10 Общий failure playbook

| Класс | Реакция |
|:--|:--|
| `composer check` падает на api-reference/config-schema/pipelines-doc | перегенерировать соответствующим `scripts/generate-*.php` (без `--check`), закоммитить; если diff неожиданный — объяснить в Completion Notes |
| per-package тест пакета X падает из-за отсутствия другого companion | вклад пакета X ссылается на чужой companion → нарушение принципа 3; перенести тест в корень `tests/Integration` |
| phpstan: `class-string<Plugin>` | использовать `@param class-string<Plugin>` и `is_a(..., true)` guard |
| барьер SPI (нужен internal-импорт) | не добавлять в allowlist; стоп → `D-P08-X*` с вариантом SPI, затем продолжить |
| тест зависит от порядка провайдеров | граф детерминирован; тест исправить, не код |

## 5 Решения дизайна (закрывают развилки)

| # | Решение | Обоснование |
|:--|:--|:--|
| D-P08-01 | Регистрация: `Plugins::add($app, Class::class)` из `register()`; запрет после резолва definitions | паттерн `LegacyRegistration::schemaComponent` (уже доказан); E11 |
| D-P08-02 | Манифест без version/spi (D03) | E1, E2 |
| D-P08-03 | Без spatie/laravel-package-tools; плагин = класс `Plugin` + обычный provider | E6; lifecycle платформы — свой |
| D-P08-04 | Граф — поле `RuntimeDefinitions`, тот же кэш/fingerprint | E3; один снимок |
| D-P08-05 | Attachments-residue владельца P08.1 переназначается P08.3 (в json меняется `owner`) | residue можно убрать, только когда attachments регистрирует capability сам |
| D-P08-06 | Узлы: lazy upgrade на чтении, persist на edit, eager-команда; unknown — opaque, edit только неизменным | E4, E5 |
| D-P08-07 | Граница namespace: class-string вкладов внутри namespace-корня плагина или core-`#[Spi]` | аудит G-07 п.10; `PLUGIN_FOREIGN_NAMESPACE` |
| D-P08-08 | `chatom.nodes` host-config удаляется; приложение объявляет свои узлы своим `Plugin` | один путь регистрации (D16: без BC) |
| D-P08-09 | Policy/ability в registrar не добавляются (0 использований `Gate::define` в companions) | YAGNI; P09.4 решает при необходимости |
| D-P08-10 | Event families регистрируются `eventFamily(EventFamily)` с текущим VO; форма envelope — P10.1 | residue P10.1 |
| D-P08-11 | Forum actions → операции (§3.6) | PLAN2 handoff deferred «forum actions на операциях → P08.4» |
| D-P08-12 | React получает `ChatomContent` (документ + extensions) | без него «renderer в React» недоказуем (фаза-контракт) |
| D-P08-13 | `chatom.image` и `ImageRenderer` переезжают в attachments (PHP и JS) | принцип 1 R2 §1 |
| D-P08-14 | PHP 8.5 синтаксис запрещён | E12 |
| D-P08-15 | Agent: `origin==Agent` не триггерит, `maxDepth=3`, дедуп через receipt send | E7, E8 |

## 6 Для последующих фаз

- P09.1: `EgressPolicy` — новый `config()`-вклад webhooks; HealthCheck webhooks — точка для egress-диагностики.
- P09.4: матрица авторизации — Authorize-стадии всех операций, включая plugin operations forum (`chatom:pipelines`).
- P10.1: `EventFamily` VO из registrar → CloudEvents type; `origin` агента; residue P10.1. P10.4: TS payload-типы узлов из JSON Schema пакетов (E14 ограничения).
- P10.5: клиенты используют `status:'unknown'` из `ResolvedExtension`.
- P11: `chatom:nodes:upgrade` скан чанками — кандидат профилирования; lazy upgrade на горячем чтении — бенчмарк.
- P12: PHPStan max на `Plugins\*`, mutation ≥90% `PluginGraphCompiler` (schema/compiler класс).
- P13: `docs/advanced/plugins.md` — основа plugin author guide; «Building a bot» — из P08.9.
- P14.2: consumer matrix содержит строку acme-badge; комбинации с отключёнными плагинами (`chatom.plugins.disabled`).
- Риск: потеря agent job после commit до dispatch (E8) — без durable inbox в 1.0; документировать в P13, оценка в P14.4.
