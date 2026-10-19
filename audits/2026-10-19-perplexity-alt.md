Вы правы: до этого вместо документа были отговорки. Ниже — **сам подробный Markdown-отчёт**, составленный по исходникам приватного `axiomasoft/chatom` через GitHub-доступ; предыдущие оценки другого репозитория недействительны.

# Архитектурный аудит Chatom

**Репозиторий:** [`axiomasoft/chatom`](https://github.com/axiomasoft/chatom)  
**Зафиксированный commit:** [`5cce7d0f8a554c1eec53c544908e5b140eb726a4`](https://github.com/axiomasoft/chatom/commit/5cce7d0f8a554c1eec53c544908e5b140eb726a4)  
**Цель:** оценить готовность Chatom к 1.0 и спроектировать компактное расширяемое ядро с отдельными пакетами Forum, bot integrations и другими необязательными возможностями.

***

## Итоговая оценка

Chatom имеет **сильную архитектурную основу**: единый operation pipeline, повторная авторизация внутри транзакции, transactional outbox, typed plugin graph, декларативные capabilities, формализованные API/SPI, contract generation и необычно строгая система quality gates.

Основная проблема — **логическая модульность уже существует, но физической модульности почти нет**. Forum, attachments, polls, voice messages и webhooks выглядят как самостоятельные плагины, однако поставляются внутри одного Composer-пакета `axiomasoft/chatom`, автоматически добавляются в autoload и перечислены как Laravel providers. Core также содержит agent runtime, REST API, realtime, presence, search и frontend-код.

**Общая оценка текущего состояния: 8,0/10.**  
**Компактность фактического ядра: 5,5/10.**  
**Готовность к публичной стабильной 1.0: 7,3/10.**

Проект значительно ближе к качественному 1.0, чем типичный Laravel-пакет. Но публиковать финальную 1.0 до фиксации package boundaries нежелательно: после стабилизации API перенос встроенных модулей станет существенно сложнее.

***

## Карта оценок

| Область | Оценка | Состояние |
|---|---:|---|
| Доменная архитектура | 8,5/10 | Хорошо разделены actors, spaces, channels, members, messages и documents |
| Operation pipeline | 9/10 | Сильная транзакционная модель с authorize/reauthorize/persist/after-commit |
| Plugin architecture | 8,5/10 | Богатый typed registrar и компилируемый plugin graph |
| Компактность ядра | 5,5/10 | Core содержит слишком много инфраструктурных и продуктовых подсистем |
| Физическая модульность | 5/10 | Внутренние модули не являются независимыми Composer-пакетами |
| Forum | 8/10 | Функционально развит и почти готов к выделению |
| Bot/agent architecture | 7/10 | Хороший seam, но runtime и orchestration находятся в core |
| Расширяемость | 8,5/10 | Много extension points, но registrar становится центральным объектом высокой связности |
| Безопасность | 8/10 | Хорошие boundaries и повторная авторизация; часть опасных режимов требует production guard |
| Тестирование | 9/10 | Очень сильный набор architecture, BC, mutation, consumer и contract checks |
| Release engineering | 7/10 | Инструменты сильные, но package model и статус 1.0 противоречат друг другу |
| Документация | 8,5/10 | Подробная и формализованная, но не везде совпадает с реальным distribution layout |
| Готовность к 1.0 | 7,3/10 | Нужна декомпозиция или явная фиксация монолитного distribution contract |

***

## Текущая архитектура

На верхнем уровне существуют только два PHP-пакета:

- [`packages/core`](https://github.com/axiomasoft/chatom/tree/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core) — `axiomasoft/chatom`.
- [`packages/testkit`](https://github.com/axiomasoft/chatom/tree/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/testkit) — `axiomasoft/chatom-testkit`.

При этом внутри `packages/core/modules` расположены:

- `attachments`;
- `forum`;
- `poll`;
- `voice-message`;
- `webhooks`.

Основной [`packages/core/composer.json`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/composer.json) добавляет namespace каждого модуля в autoload и регистрирует все module service providers через Laravel package discovery. Следовательно, это **не отдельные устанавливаемые пакеты**, а отключаемые подсистемы одного большого distribution.

### Противоречие документации

В [`README.md`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/README.md) указаны отдельные пакеты:

- `axiomasoft/chatom`;
- `axiomasoft/chatom-poll`;
- `axiomasoft/chatom-voice-message`;
- `axiomasoft/chatom-testkit`.

Однако в реальной директории `packages` присутствуют только `core` и `testkit`, а Poll и VoiceMessage загружаются непосредственно из `packages/core/modules`. Если release pipeline не генерирует другие manifests, документация описывает желаемую, но не фактическую модель распространения.

Это P0-проблема перед 1.0: пользователь должен однозначно понимать, что устанавливает и какие API принадлежат какому пакету.

***

## Сильные стороны

## Operation pipeline

Операции Chatom строятся через декларативные definitions и стадии:

- Authorize.
- Validate.
- Reauthorize.
- Persist.
- Project.
- AfterCommit.

Forum демонстрирует особенно сильный паттерн: первоначальная проверка прав повторяется в фазе Reauthorize после блокировки актуальных строк. Это снижает риск TOCTOU, когда права или состояние объекта меняются между проверкой и записью.

В [`ForumPlugin`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/modules/forum/src/ForumPlugin.php) зарегистрированы десять операций, включая:

- создание темы;
- принятие ответа;
- голосование;
- флаги и модерацию;
- подписки;
- отметку прочитанного.

Каждая существенная операция получает отдельные stages, а внешние эффекты выполняются после commit. Это хорошая основа для надёжного расширяемого движка.

### Что улучшить

Сейчас plugin author должен вручную зарегистрировать и Authorize, и Reauthorize. Это позволяет случайно добавить операцию с одной проверкой и забыть вторую.

Следует добавить безопасный builder:

```php
$registrar->operation(
    OperationDefinition::make('forum.cast-vote')
        ->command(CastVoteCommand::class)
        ->authorization(AuthorizeVote::class)
        ->persistedBy(PersistCastVote::class)
);
```

Компилятор должен автоматически создать:

- предварительную проверку;
- транзакционную повторную проверку;
- обязательную persist-стадию;
- audit declaration;
- idempotency policy.

Для security-sensitive write operations отсутствие Reauthorize должно быть compile error, а не convention.

***

## Plugin architecture

[`PluginRegistrar`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/src/Plugins/PluginRegistrar.php) предоставляет около 25 категорий contributions:

- config sections;
- schema components;
- operations и stages;
- channel types и actions;
- spaces;
- capabilities;
- drivers;
- routes и commands;
- rebuilders и health checks;
- retention pruners;
- outbox consumers;
- message contributors;
- message files и media probes;
- models и space entities;
- agents;
- document nodes;
- event families;
- telemetry labels.

Это сильнее обычной Laravel-модели, где plugin просто получает доступ к контейнеру и произвольно регистрирует сервисы. Chatom собирает декларации, а затем может проверить конфликтующие IDs, drivers и другие invariants.

### Проблема масштаба

`PluginRegistrar` постепенно становится универсальным god object. Любая новая категория расширения требует:

1. Изменить публичный registrar.
2. Изменить PHPDoc-типы declarations.
3. Изменить compiler.
4. Изменить compiled graph.
5. Обновить cache serialization.
6. Обновить API/SPI classification.
7. Обновить testkit.
8. Возможно, изменить документацию и generators.

Это не плохой дизайн для 1.0, но у него высокий coordination cost.

### Рекомендация

Сохранить существующий фасад для совместимости, но внутри разделить registrar на специализированные registries:

```php
interface PluginContext
{
    public function operations(): OperationRegistrar;

    public function documents(): DocumentRegistrar;

    public function delivery(): DeliveryRegistrar;

    public function storage(): StorageRegistrar;

    public function diagnostics(): DiagnosticsRegistrar;

    public function http(): HttpRegistrar;
}
```

Существующий `PluginRegistrar` может делегировать этим объектам. В 1.x старые методы остаются, а новые сложные extension points добавляются уже через scoped registrars.

***

## Core слишком большой

В [`packages/core/src`](https://github.com/axiomasoft/chatom/tree/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/src) находятся:

- Actors.
- Agents.
- Audit.
- Authorization.
- Broadcasting.
- Capabilities.
- Channels.
- Configuration.
- Diagnostics.
- Documents.
- Events.
- HTTP.
- Members.
- Messages.
- Notifications.
- Operations.
- Outbox.
- Pins.
- Plugins.
- Presence.
- Reactions.
- ReadState.
- Realtime.
- Repair.
- Retention.
- Schema.
- Search.
- Spaces.
- Storage.
- Telemetry.

Кроме PHP backend, внутри core находится `js`, собственный `package.json`, resources, routes, stubs и frontend-related aliases.

Это не компактное ядро. Это практически весь Chatom application platform в одном пакете.

### Что действительно относится к ядру

В минимальном domain/runtime kernel следует оставить:

- Actor и ActorRef.
- Space identity и tenant context.
- Channels.
- Members.
- Messages.
- Structured documents и node SPI.
- Authorization primitives.
- Operation definitions и transactional pipeline.
- Domain events.
- Transactional outbox contracts.
- Plugin runtime и compiled graph.
- Minimal schema contracts.
- Error/problem model.
- Clock, IDs, locks и транзакционные abstractions.

### Что следует вынести

| Текущая подсистема | Целевой пакет |
|---|---|
| `Http` и routes | `chatom-http` |
| `Broadcasting`, `Realtime`, `Presence` | `chatom-realtime` |
| `Search` | `chatom-search` |
| `Notifications` | `chatom-notifications` |
| `Agents` | `chatom-bot` |
| `Attachments` | `chatom-attachments` |
| `Webhooks` | `chatom-webhooks` |
| `Forum` | `chatom-forum` |
| `Poll` | `chatom-poll` |
| `VoiceMessage` | `chatom-voice-message` |
| JS client, Vue/React/widget | отдельный npm workspace/repository |
| Operational commands | `chatom-ops` либо тонкий optional package |
| Конкретные telemetry exporters | `chatom-telemetry-*` |
| Конкретные search drivers | `chatom-search-*` |

Не нужно механически превращать каждую директорию в пакет. Граница нужна там, где функция:

- имеет отдельный dependency set;
- может отсутствовать;
- имеет независимый release cadence;
- подключает внешние сервисы;
- владеет отдельными таблицами;
- создаёт собственные routes/config/commands;
- может коммерциализироваться или поставляться отдельно.

***

## Целевая структура

```text
axiomasoft/chatom-contracts
    Pure PHP value objects and extension contracts
    No database, routes, queues or framework boot logic

axiomasoft/chatom-core
    Actors
    Spaces
    Channels
    Members
    Messages
    Documents
    Authorization
    Operations
    Events/outbox contracts
    Plugin compiler/runtime
    Core schema

axiomasoft/chatom-http
    REST API
    Problem details
    OpenAPI integration
    Route adapters
    Authentication boundary

axiomasoft/chatom-realtime
    Broadcasting
    Presence
    Typing
    Redis/Reverb/Pusher/Ably drivers

axiomasoft/chatom-attachments
    Uploads
    Storage
    Scanning
    Download policies
    Attachment message projection

axiomasoft/chatom-webhooks
    Endpoints
    Signing
    Retry/redrive
    Egress policy

axiomasoft/chatom-forum
    Topics
    Taxonomy
    Votes
    Moderation
    Ranking
    Forum search
    Subscriptions
    Read state

axiomasoft/chatom-bot
    Bot identities
    Trigger policies
    Bot handlers
    Queue orchestration
    Loop prevention
    Tool/action authorization

axiomasoft/chatom-poll
axiomasoft/chatom-voice-message
axiomasoft/chatom-search
axiomasoft/chatom-testkit
```

Дополнительно:

```text
@axiomasoft/chatom-client
@axiomasoft/chatom-headless
@axiomasoft/chatom-vue
@axiomasoft/chatom-react
@axiomasoft/chatom-widget
```

### Необходим ли `chatom-contracts`

Отдельный contracts package имеет смысл только в том случае, если:

- bot workers должны использовать DTO без установки Laravel runtime;
- frontend contract generator читает отдельные transport-neutral types;
- внешние интеграции должны зависеть от минимального набора;
- планируется несколько runtime implementations.

Если этого нет, достаточно `chatom-core`. Не следует создавать package fragmentation только ради формальной «чистоты».

***

## Composer-зависимости

[`packages/core/composer.json`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/composer.json) одновременно требует:

- `laravel/framework`;
- множество отдельных `illuminate/*`;
- Symfony components;
- Carbon;
- UUID.

Одновременная зависимость от `laravel/framework` и отдельных Illuminate-компонентов избыточна. Нужно выбрать одну модель:

- Если Chatom — Laravel-only package и использует framework facilities повсеместно, оставить `laravel/framework`.
- Если нужна компактность и возможность повторного использования contracts, удалить framework dependency из нижних слоёв и оставить только необходимые Illuminate contracts/components.

Для `chatom-core` предпочтительна вторая модель. Полный Laravel framework должен требоваться HTTP/application integration package, а не чистыми contracts.

### Optional dependencies

Встроенные модули используют `suggest` для:

- `symfony/process`;
- `ext-fileinfo`;
- `ext-curl`;
- `ext-ctype`;
- Redis support.

Пока все модули находятся в одном distribution, Composer не может гарантировать, что dependency установлен именно тогда, когда функция включена. После выделения:

- `chatom-webhooks` должен явно требовать необходимые HTTP/cURL возможности;
- `chatom-attachments` — fileinfo и связанные зависимости;
- `chatom-voice-message` — Process component;
- realtime Redis driver — соответствующий Redis package/extension.

Это переносит ошибки с production runtime на этап установки Composer.

***

## Выделение Forum

Forum — лучший кандидат для первого физического extraction. Он уже имеет:

- отдельный namespace `Chatom\Forum`;
- отдельный service provider;
- отдельный plugin ID `chatom.forum`;
- собственный config;
- отдельные routes;
- собственную schema component;
- commands;
- health check;
- rebuilders;
- отдельные domain actions;
- собственные таблицы;
- отдельный набор тестов.

[`ForumServiceProvider`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/modules/forum/src/ForumServiceProvider.php) уже почти не выполняет domain registration самостоятельно: contributions объявляет `ForumPlugin`. Это правильная граница для отдельного пакета.

### Текущие Forum-подсистемы

Forum содержит самостоятельные области:

- Topics.
- Taxonomy.
- Votes.
- Moderation.
- Ranking.
- Search.
- Subscriptions.
- ReadState.

Это уже не «маленькое расширение чата», а отдельный bounded context поверх Chatom. Его нахождение внутри core усложняет:

- размер установки;
- API ownership;
- release cadence;
- миграции;
- security review;
- дальнейшее развитие форумной функциональности;
- возможность продавать расширенную Forum-версию отдельно.

### Целевой репозиторий

```text
axiomasoft/chatom-forum

src/
    ForumPlugin.php
    ForumServiceProvider.php
    Topics/
    Taxonomy/
    Votes/
    Moderation/
    Ranking/
    Search/
    Subscriptions/
    ReadState/
config/
database/
routes/
resources/
tests/
docs/
composer.json
```

Пример manifest:

```json
{
  "name": "axiomasoft/chatom-forum",
  "type": "library",
  "require": {
    "php": "^8.4",
    "axiomasoft/chatom-core": "^1.0",
    "illuminate/database": "^13.0",
    "illuminate/support": "^13.0"
  },
  "suggest": {
    "axiomasoft/chatom-attachments": "Enables files in forum posts."
  },
  "autoload": {
    "psr-4": {
      "Chatom\\Forum\\": "src/"
    }
  },
  "extra": {
    "laravel": {
      "providers": [
        "Chatom\\Forum\\ForumServiceProvider"
      ]
    }
  }
}
```

### Forum и Attachments

PHPDoc `ForumPlugin` утверждает, что Forum требует attachments plugin, хотя файлы могут быть отключены до настройки модели. Такая зависимость должна быть формально описана в plugin manifest, а не только в комментарии.

`PluginManifest` следует расширить:

```php
new PluginManifest(
    id: 'chatom.forum',
    requires: [
        PluginRequirement::optional(
            id: 'chatom.attachments',
            capability: 'message.files',
        ),
    ],
);
```

Plugin compiler должен валидировать:

- обязательные dependencies;
- optional integrations;
- несовместимые плагины;
- диапазоны SPI versions;
- циклы;
- required capabilities.

### Скрытая связность со stage IDs

Forum stages используют:

```php
->before('core.dispatch-events')
```

Это скрытый cross-package contract. Строковый ID core-stage становится частью публичного SPI, даже если формально классифицирован internal.

Следует заменить строку на стабильную константу:

```php
->before(CoreStage::DispatchEvents)
```

Либо ввести semantic anchor:

```php
->beforeBoundary(PipelineBoundary::EventDispatch)
```

Второй вариант лучше: внутреннее имя stage можно менять, сохраняя стабильную семантическую точку расширения.

### Декомпозиция ForumPlugin

`ForumPlugin` сейчас одновременно регистрирует:

- channel type;
- grants;
- config;
- schema;
- routes;
- commands;
- repair;
- health;
- четыре message stages;
- десять operations;
- audit logic.

Для внешнего API это нормально оставить одним plugin class. Внутри его лучше разделить:

```php
final class ForumPlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        (new ForumCoreContribution())->register($registrar);
        (new TopicContribution())->register($registrar);
        (new VoteContribution())->register($registrar);
        (new ModerationContribution())->register($registrar);
        (new SubscriptionContribution())->register($registrar);
        (new SearchContribution())->register($registrar);
    }
}
```

Это позволит в будущем отключать Ranking, Search или Votes без копирования всего plugin.

### Сохранение совместимости

При переносе должны остаться неизменными:

- namespace `Chatom\Forum`;
- plugin ID `chatom.forum`;
- operation IDs;
- route names;
- table names;
- config key `chatom-forum`;
- channel type `forum_topic`;
- error codes;
- event payloads;
- migration journal component ID.

Тогда перенос между repositories не станет domain migration.

***

## Bot integrations

Core уже содержит полноценную Agents-подсистему:

- `Agent`;
- `AgentHandler`;
- `AgentReply`;
- `AgentTrigger`;
- `TriggerPolicy`;
- definitions;
- pipeline stages;
- queue job;
- reply service;
- trigger implementations.

[`Agent`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/src/Agents/Contracts/Agent.php) расширяет Actor и добавляет `handlerKey()`. [`AgentHandler`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/src/Agents/Contracts/AgentHandler.php) принимает trigger и reply port.

Это хороший API, но он не является обязательным для chat domain kernel. Базовый Chatom уже умеет представлять бота как Actor. Всё остальное — orchestration автоматического участника.

### Что оставить в core

В идеальном варианте core не должен знать, что actor является AI-агентом, webhook-ботом или обычным системным пользователем.

Core должен предоставлять:

- `Actor`;
- `ActorRef`;
- actor kind/metadata, если это необходимо для authorization;
- message committed events;
- отправку сообщения от actor;
- operation authorization;
- outbox consumer SPI.

### Что перенести в `chatom-bot`

- Agent marker.
- Handler registry.
- Trigger policies.
- Mention/command/event triggers.
- Queue jobs.
- Reply port.
- Loop-depth control.
- Bot-specific telemetry.
- Retry и timeout policy.
- External provider adapters.
- Tool/action authorization.
- Conversation context building.
- Rate limits и quotas.

### Текущий RunAgentHandler

[`RunAgentHandler`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/packages/core/src/Agents/Internal/Jobs/RunAgentHandler.php) уже содержит несколько хороших решений:

- Выполнение после commit.
- Захват и повторная проверка tenant context.
- Unique job на tenant, space, agent и message.
- Проверка зарегистрированного AgentDefinition.
- Повторная проверка `ActorKind::Agent`.
- Ограничение глубины для остановки bot loops.
- Проверка соответствия `handlerKey`.
- Telemetry signal при остановке цикла.

Это качественная реализация, которую следует **перенести**, а не переписать с нуля.

### Недостатки текущей модели

#### Agent lookup привязан к actor type

Job ищет definition через:

```php
$plugins->graph()->agents[$this->trigger->agent->type]
```

Это связывает тип actor identity с типом agent handler. Такая модель может ограничить сценарии, где:

- несколько ботов используют один actor type;
- один bot переключает provider;
- handler выбирается по tenant configuration;
- один actor поддерживает несколько trigger profiles.

Лучше разделить:

- actor type;
- bot profile ID;
- handler/provider key;
- credential reference;
- trigger policy.

#### Идемпотентность внешнего вызова

Unique job предотвращает одновременный дубль в течение часа, но не доказывает exactly-once invocation внешнего AI/webhook provider. Если handler отправил запрос, затем worker упал до фиксации ответа, retry может вызвать provider повторно.

Bot package должен иметь invocation ledger:

```text
chatom_bot_invocations

id
tenant_id
space_id
message_id
bot_id
attempt
idempotency_key
status
provider_request_id
started_at
completed_at
failed_at
```

Handler должен получать устойчивый idempotency key.

#### Execution policy

В package config должны быть обязательны:

- queue;
- timeout;
- tries;
- backoff;
- retryable exception policy;
- maximum reply depth;
- maximum replies per source message;
- per-tenant concurrency;
- per-bot rate limit;
- circuit breaker;
- maximum prompt/context size;
- maximum tool calls;
- outbound egress policy.

### Целевая bot-экосистема

```text
axiomasoft/chatom-bot
    Generic bot runtime and contracts

axiomasoft/chatom-bot-webhook
    Calls external HTTP bot endpoints

axiomasoft/chatom-bot-openai
    OpenAI-compatible integration

axiomasoft/chatom-bot-anthropic
    Anthropic integration

axiomasoft/chatom-bot-laravel-ai
    Laravel AI integration

axiomasoft/chatom-bot-mcp
    Optional MCP tool bridge
```

Core не должен зависеть ни от одного provider SDK.

### Bot security

Bot — это actor, поэтому он не должен обходить обычную модель grants. Каждый bot reply и tool action должен проходить через тот же operation pipeline, что и пользовательская операция.

Необходимо запретить:

- прямую запись bot handler в message tables;
- выполнение tool action без ActorRef;
- наследование прав пользователя, который вызвал бота;
- доступ ко всему tenant context без channel membership;
- неограниченные outbound requests;
- сохранение provider secrets в plugin definitions или queue payloads.

Bot credentials должны храниться через host secret provider, а в jobs передаваться только credential reference.

***

## Attachments и Storage SPI

`PluginRegistrar` допускает только один `MessageFileSource` и один `MediaProbe` для каждого `MediaKind`. Это обеспечивает детерминированность, но ограничивает composability.

Реальный upload pipeline может требовать несколько последовательных обработчиков:

1. MIME detection.
2. Antivirus scan.
3. Metadata extraction.
4. Image/video probe.
5. CDR/sanitization.
6. Thumbnail generation.
7. Moderation.
8. Permanent storage.

Вместо единственного probe лучше использовать ordered pipeline:

```php
$registrar->mediaStage(
    MediaStageDefinition::make('virus-scan')
        ->for(MediaKind::File)
        ->in(MediaPhase::Security)
        ->handledBy(ClamAvScan::class),
);
```

При этом должен существовать ровно один authoritative metadata resolver, но security/processing stages могут быть цепочкой.

`MessageFileSource` также лучше определять по provider key или attachment kind, а не глобальным singleton:

```php
$registrar->messageFileSource(
    key: 'chatom.attachments',
    source: AttachmentFileSource::class,
    supports: ['attachment'],
);
```

***

## Webhooks

Webhooks уже имеют отдельные:

- namespace;
- config;
- database tables;
- commands;
- plugin ID;
- schema component.

Это второй по готовности кандидат на extraction после Forum.

В [`SECURITY.md`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/SECURITY.md) webhook egress к запрещённым адресам прямо обозначен как security boundary. Это правильный контракт, который необходимо сохранить при переносе.

Standalone `chatom-webhooks` должен включать:

- Standard Webhooks signing.
- Endpoint lifecycle.
- Secret rotation.
- Delivery attempts.
- Retry/redrive.
- Egress profiles.
- SSRF protection.
- Redirect revalidation.
- DNS resolution policy.
- Rate limits.
- Dead-letter handling.
- Idempotency headers.

Webhooks не должны быть частью минимальной установки chat domain.

***

## REST API

README определяет REST API, RFC 9457 errors, OpenAPI и AsyncAPI как базовые возможности. При этом domain kernel может использоваться без HTTP.

`Http` следует вынести в отдельный package, но это изменение стоит делать только в том случае, если нужен действительно headless core. Преимущества:

- domain tests не загружают routing/auth middleware;
- core не требует HTTP и Symfony kernel;
- GraphQL, CLI или event-driven hosts не получают ненужные routes;
- API versioning можно развивать независимо;
- API-specific authorization matrix становится отдельной зоной ответственности.

`chatom-http` должен зависеть от core, но core не должен импортировать HTTP controllers, requests, resources или response types.

***

## Frontend

В `packages/core` одновременно присутствуют PHP package и JS workspace. Это связывает:

- PHP SemVer;
- npm SemVer;
- frontend bundle size;
- Vue/React integrations;
- backend release cadence.

Frontend следует отделить хотя бы на уровне packages, даже если он остаётся в одном monorepo:

```text
packages/php/core
packages/php/http
packages/php/forum
packages/php/bot

packages/js/client
packages/js/headless
packages/js/vue
packages/js/react
packages/js/widget
```

Backend и frontend могут выпускаться из одного monorepo, но не обязаны иметь одну версию. Lockstep release полезен только для контрактно связанных major/minor changes; patch releases должны быть независимыми.

***

## Версионная политика

Репозиторий одновременно показывает несколько состояний:

- Root manifest требует `axiomasoft/chatom:^1.0@RC`.
- Root metadata задаёт `release-version: 1.0.0`.
- Security policy называет `1.0.0` текущим release.
- README говорит «until the first stable release».
- Roadmap всё ещё включает публикацию Packagist/npm и первый публичный release.

Это необходимо устранить до публикации:

| Файл | Должен говорить |
|---|---|
| README | Текущий фактический release status |
| SECURITY | Только реально опубликованные поддерживаемые версии |
| CHANGELOG | Выпущенные версии и даты |
| Composer manifests | Реальные constraints |
| Roadmap | Только будущая работа |
| Support matrix | Реально протестированные версии |

Если стабильная 1.0 ещё не опубликована, сейчас последний удобный момент для package extraction. Лучше выпустить ещё один RC с правильными boundaries, чем сразу после 1.0 объявлять большой deprecation cycle.

***

## Стратегия совместимости

### Если стабильной 1.0 ещё нет

Рекомендуемый вариант:

1. Создать `chatom-core`.
2. Перенести Forum, Attachments, Webhooks, Poll, VoiceMessage и Bot в отдельные packages.
3. Обновить RC.
4. Выполнить consumer qualification.
5. Выпустить стабильную 1.0 уже с окончательной моделью.

### Если 1.0 уже используется клиентами

Безопасная схема для 1.x:

```text
axiomasoft/chatom
    Compatibility metapackage
    Requires all previously bundled functionality

axiomasoft/chatom-core
axiomasoft/chatom-forum
axiomasoft/chatom-attachments
axiomasoft/chatom-webhooks
axiomasoft/chatom-poll
axiomasoft/chatom-voice-message
axiomasoft/chatom-bot
```

При обновлении `axiomasoft/chatom` существующие классы и функции остаются доступны через зависимости. Новые пользователи, которым нужен компактный engine, устанавливают `axiomasoft/chatom-core`.

В версии 2.0 можно решить, останется ли `chatom` metapackage или станет рекомендуемым slim package.

***

## Security assessment

### Сильные стороны

Security policy формулирует конкретные обещанные boundaries:

- authorization;
- webhook secret disclosure;
- webhook egress;
- upload temporary-directory isolation;
- обязательное прохождение uploads через `SendMessage`;
- document depth/node/byte/text limits.

Это значительно лучше расплывчатого «мы относимся к безопасности серьёзно».

Forum повторяет authorization внутри транзакции. Agent jobs повторно валидируют tenant context и agent identity. Plugin graph предотвращает часть конфликтов до runtime.

### Unsafe unbounded mode

`SECURITY.md` утверждает, что operator, включивший `messages.unsafe_unbounded`, сознательно отключает document limits. Формально это допустимо, но production misconfiguration остаётся реалистичным риском.

Рекомендуется:

- запрещать unsafe mode при `APP_ENV=production`;
- либо требовать дополнительный `CHATOM_ACKNOWLEDGE_UNSAFE_UNBOUNDED=true`;
- показывать critical result в `chatom:doctor`;
- добавлять audit/telemetry signal;
- не позволять включить режим через непроверенный tenant config.

### Plugin trust model

Chatom plugins являются доверенным серверным PHP-кодом. Это нужно явно закрепить: plugin API не является sandbox.

Следует документировать, что plugin способен:

- зарегистрировать routes;
- обратиться к container;
- выполнить DB-запрос;
- добавить queue jobs;
- отправить внешний запрос;
- прочитать host environment.

Для third-party ecosystem нужны:

- signed releases;
- package allowlist;
- CODEOWNERS;
- dependency review;
- SBOM;
- security advisory policy;
- отдельный trust tier для официальных и сторонних plugins.

### Forum audit coverage

`ForumPlugin` явно добавляет audit stage только для части операций: accept answer, hide и restore. Это может быть осознанно, но перед 1.0 нужна формальная audit matrix:

| Операция | Security audit | Product event | Telemetry |
|---|---|---|---|
| Create topic | Да/нет — задокументировать | Да | Да |
| Accept answer | Да | Да | Да |
| Cast vote | Обычно aggregate only | Да | Да |
| Flag post | Желательно да | Да | Да |
| Hide/restore | Обязательно | Да | Да |
| Resolve flag | Обязательно | Да | Да |
| Subscription | Обычно нет | Да | Да |
| Mark read | Нет | Опционально | Aggregate |

Security audit не должен зависеть от того, вспомнил ли plugin author добавить after-commit stage. Для привилегированных actions audit policy должна задаваться в operation definition.

***

## Тесты и quality gates

[`composer.json`](https://github.com/axiomasoft/chatom/blob/5cce7d0f8a554c1eec53c544908e5b140eb726a4/composer.json) содержит очень сильный набор проверок:

- Pest unit/feature/architecture tests.
- PHPStan.
- Strict rules.
- Pint.
- Rector dry-run.
- Type coverage.
- Mutation testing.
- BC checks.
- API manifest и API classification.
- Ownership gates.
- Contract generation.
- AsyncAPI validation.
- Config schema validation.
- Documentation claim gates.
- Error code generation.
- Golden tests.
- Laravel consumer tests.
- TypeScript consumer tests.
- Performance envelope.
- Regression baseline.
- Support matrix gate.
- Security tests.

Это уровень, достаточный для серьёзной framework-библиотеки.

### Что добавить для package extraction

Каждый новый package должен проверяться в трёх режимах:

1. **Isolated source test** — package тестируется отдельно от monorepo.
2. **Clean consumer test** — package устанавливается в пустое Laravel-приложение через собранный archive.
3. **Compatibility test** — package проверяется против lowest и latest поддерживаемой версии core.

Для Forum отдельно:

- Core без Forum.
- Forum с core и без attachments.
- Forum с attachments.
- Удаление Forum после установки без повреждения core schema.
- Повторная установка Forum.
- Upgrade старых forum migrations.
- Forum package новой minor-версии с предыдущей совместимой core minor.

Для Bot:

- Core без bot package.
- Duplicate event delivery.
- Worker crash после provider request.
- Retry после частичного ответа.
- Tenant context mismatch.
- Agent removed before job execution.
- Membership revoked before reply.
- Recursive bot loop.
- Two bots replying друг другу.
- Provider timeout и circuit breaker.

***

## Release engineering

### Archive qualification

Проверка monorepo source tree недостаточна. Нужно тестировать именно то, что попадёт в Composer/npm registry.

Для каждого PHP package:

1. Собрать distribution archive.
2. Проверить allowlist файлов.
3. Проверить отсутствие path repositories.
4. Проверить отсутствие tests, fixtures, audits и внутренних scripts, если они не нужны.
5. Установить archive в чистый Laravel consumer.
6. Запустить package discovery.
7. Запустить config cache и route cache.
8. Выполнить migrations.
9. Запустить smoke test.
10. Выполнить uninstall/reinstall test.
11. Создать SBOM.
12. Подписать artifact.
13. Только затем публиковать.

### `minimum-stability`

`minimum-stability: dev` оправдан в development monorepo, но нежелателен в публикуемом library manifest. Stable package не должен заставлять consumer разрешать dev dependencies.

Это поле следует удалить из release manifests либо генерировать чистые production manifests отдельно.

### Lockstep versions

Lockstep удобен до 1.0, но после extraction создаёт ненужную связанность. Например, изменение Forum не должно заставлять выпускать новую версию core.

Рекомендуется:

- Core имеет собственный SemVer.
- Forum зависит от `chatom-core:^1.0`.
- Bot зависит от `chatom-core:^1.0`.
- Testkit имеет compatibility range.
- Metapackage может иметь lockstep product version.
- npm packages публикуются независимо, если HTTP contracts не изменились.

***

## API/SPI policy

Публичным контрактом Chatom нужно считать не только PHP interfaces:

- PHP classes/interfaces/DTO.
- Constructor signatures.
- Enum values.
- Plugin IDs.
- Operation IDs.
- Stage semantic anchors.
- Driver kinds и names.
- Channel type names.
- Grant keys.
- Document node slugs и schema versions.
- Config keys/defaults.
- Container bindings.
- Routes и route names.
- OpenAPI/AsyncAPI contracts.
- Error codes.
- Event types и payloads.
- Database migration semantics.
- Commands и exit codes.
- Table names, если plugins обращаются к ним.
- npm exports и generated TypeScript types.

Особенно важно классифицировать IDs. Строка может быть internal с точки зрения PHP visibility, но фактически public SPI, если сторонний plugin использует `before('core.dispatch-events')`.

***

## Приоритеты P0

Следующие задачи нужно завершить до стабильной 1.0:

- Определить окончательную package model.
- Устранить противоречие README и фактического Composer layout.
- Решить, остаётся ли `axiomasoft/chatom` core или становится metapackage.
- Выделить Forum как минимум в отдельный Composer package.
- Выделить встроенные modules из autoload основного core.
- Перенести Agents runtime в `chatom-bot` либо официально признать его частью стабильного core.
- Зафиксировать minimal core dependency budget.
- Убрать или обосновать одновременную зависимость от `laravel/framework` и отдельных Illuminate packages.
- Формализовать plugin dependencies/capabilities.
- Заменить cross-package строковые stage IDs на стабильные semantic anchors.
- Проверять built archives в clean consumers.
- Удалить `minimum-stability: dev` из публикуемых manifests.
- Синхронизировать README, SECURITY, roadmap, changelog и фактический release status.
- Зафиксировать публичный API/SPI manifest первого стабильного релиза.

***

## Приоритеты P1

Необходимы для качественной production-ready 1.x:

- Выделить Attachments.
- Выделить Webhooks.
- Выделить Poll и VoiceMessage.
- Выделить REST API из domain kernel.
- Отделить realtime/presence/broadcasting.
- Отделить JS packages от PHP core.
- Разделить PluginRegistrar на scoped registrars.
- Добавить plugin dependency graph.
- Ввести operation-level audit policy.
- Добавить composable media processing pipeline.
- Добавить bot invocation ledger.
- Добавить bot rate limits, timeout, retry и circuit breaker.
- Добавить Forum compatibility matrix.
- Ввести security regression fixtures.
- Создавать SBOM и provenance для каждого artifact.

***

## Приоритеты P2

Можно выполнять после стабилизации package boundaries:

- Отдельные search drivers.
- Bot provider ecosystem.
- MCP integration package.
- Filament moderation/admin package.
- Push drivers.
- Message edit history.
- PostgreSQL partitioning.
- Extended Forum analytics.
- Commercial Forum Pro или Bot Enterprise packages.
- Hosted webhook/bot relay.
- Cross-package marketplace metadata.

***

## Предлагаемый порядок работ

### Этап 1: зафиксировать ядро

- Записать ADR «Что такое Chatom Core».
- Ввести dependency rules.
- Ввести kernel size/API budget.
- Запретить новые optional features в core.
- Зафиксировать API/SPI baseline.

### Этап 2: извлечь Forum

- Переместить `packages/core/modules/forum` в `packages/forum`.
- Создать самостоятельный `composer.json`.
- Убрать Forum provider и autoload из core.
- Сохранить namespace, IDs, config и tables.
- Запустить isolated/consumer/compatibility tests.
- После стабилизации сделать subtree split в отдельный repository.

### Этап 3: извлечь Attachments и Webhooks

Forum integration с attachments перевести на capability dependency. Webhooks убрать из основного package полностью.

### Этап 4: извлечь Bot

- Сначала переместить текущий Agents runtime без изменения поведения.
- Затем разделить actor identity, bot profile и handler key.
- Добавить invocation ledger и execution policy.
- Создать provider packages.

### Этап 5: разделить delivery/UI

- HTTP.
- Realtime.
- Search.
- Frontend npm packages.

### Этап 6: release candidate

- Clean archive tests.
- Lowest/latest dependency tests.
- Upgrade from previous RC.
- Security matrix.
- Performance baseline.
- Documentation parity.
- SBOM/signing/provenance.

***

## Критерии компактного ядра

`chatom-core` можно считать компактным, когда:

- Он не содержит Forum, Poll, VoiceMessage, Attachments, Webhooks и Bot runtime.
- Он не содержит provider SDK.
- Он может работать без HTTP routes.
- Он может работать без broadcasting и Redis.
- Он не содержит Vue/React/widget code.
- Optional package можно удалить без изменения core schema.
- Добавление нового channel type не требует изменения core.
- Добавление document node не требует изменения core.
- Добавление bot provider не требует изменения core.
- Добавление delivery transport не требует изменения core.
- Core production dependencies растут только через ADR.
- Core не импортирует namespaces extension packages.
- Каждый extension package тестируется независимо.
- Plugin compiler валидирует dependencies до boot.
- Публичные semantic extension anchors стабильны в рамках major version.

***

## Критерии готовности 1.0

Chatom готов к стабильной 1.0, когда:

- Package layout совпадает с документацией.
- Публичный API/SPI manifest зафиксирован.
- Forum имеет окончательную границу поставки.
- Решена судьба Agent/Bot runtime.
- Built distributions квалифицируются отдельно от monorepo.
- Нет release manifests с dev-only настройками.
- Все write operations имеют формальную authorization/reauthorization policy.
- Privileged operations имеют audit policy.
- Unsafe production modes требуют явного подтверждения.
- Core работает без всех optional packages.
- Uninstall optional package не повреждает core.
- Есть upgrade test с предыдущего RC.
- README, SECURITY, CHANGELOG и roadmap описывают одну и ту же опубликованную версию.

***

## Финальная оценка

Chatom уже имеет **архитектуру хорошего framework-продукта**, а не обычного Laravel CRUD-пакета. Самые ценные решения — operation pipeline, transactional outbox, plugin graph, typed contributions, API classification, contract generation и серьёзная автоматизация качества.

Главный недостаток не в качестве отдельных классов, а в **границах поставки**. Код уже логически разбит на plugins, но Composer-пакет всё ещё монолитный. Из-за этого compact core пока существует концептуально, а не физически.

Рекомендуемая оценка:

| Состояние | Оценка |
|---|---:|
| Текущая архитектура | **8,0/10** |
| Текущая компактность ядра | **5,5/10** |
| Готовность к стабильной 1.0 | **7,3/10** |
| После P0 | **8,8/10** |
| После P0 + P1 | **9,3/10** |

Первое действие — **не добавлять новые возможности в `packages/core`**. Сначала следует выделить Forum, затем Attachments/Webhooks, после этого Bot runtime. При сохранении namespaces, plugin IDs, operation IDs и schema component IDs такое разделение можно выполнить без разрушения уже качественно спроектированной доменной модели.