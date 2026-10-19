# Chatom 1.0: полный архитектурный план

Chatom следует строить как **маленькое стабильное ядро протоколов и механизмов**, поверх которого устанавливаются независимые feature packages; каждый package при этом может сохранять внутреннюю модульную структуру. Forum должен стать отдельным Composer/npm-пакетом, а взаимодействие между packages должно опираться не на «всё через события», а на явное сочетание операций, портов чтения, contribution registries, capabilities и transactional outbox.

Анализ ниже относится к `main` на коммите [`5cce7d0f8a554c1eec53c544908e5b140eb726a4`](https://github.com/axiomasoft/chatom/commit/5cce7d0f8a554c1eec53c544908e5b140eb726a4).

***

## Идентичность проекта

Фиксирую исправление: целевое имя — **Axioma Soft / `axioma-soft`**, а не `axioma-studio`.

При этом сейчас в репозитории используются три разные формы:

| Область | Сейчас | Целевая политика |
|---|---|---|
| Бренд | Не зафиксирован формально | `Axioma Soft` |
| GitHub organization | `axiomasoft` | Оставить `axiomasoft`, если организация не переименовывается |
| Composer vendor | `axiomasoft` | По вашему решению — `axioma-soft` |
| npm scope | `@axiomasoft` | По вашему решению — `@axioma-soft` |
| PHP namespace | `Chatom\...` | Оставить без изменений |
| Plugin IDs | `chatom.forum` | Оставить без изменений |
| Database prefixes | `chatom_*`, `forum_*` | Не связывать с vendor name |

Текущие `composer.json` действительно используют `axiomasoft/chatom`, а npm-экспорты — `@axiomasoft/chatom`. Старое `axioma-studio` всё ещё осталось в upgrade-документации и в ссылках performance-документации, то есть naming cleanup ещё не завершён. ([core composer.json](https://github.com/axiomasoft/chatom/blob/main/packages/core/composer.json), [root composer.json](https://github.com/axiomasoft/chatom/blob/main/composer.json), [поиск старого vendor](https://github.com/axiomasoft/chatom/search?q=%22axioma-studio%22&type=code))

Это нельзя исправлять попутным search-and-replace. Нужен отдельный ADR:

```text
ADR-NAME-001
Canonical brand: Axioma Soft
Composer vendor: axioma-soft
npm scope: @axioma-soft
PHP root namespace: Chatom
Plugin ID prefix: chatom.
GitHub org: axiomasoft
```

Если Composer vendor меняется с `axiomasoft` на `axioma-soft`, это отдельная миграция install API:

```json
{
  "name": "axioma-soft/chatom",
  "replace": {
    "axiomasoft/chatom": "self.version"
  }
}
```

Но `replace` безопасен только как ограниченная переходная мера. До публичной 1.0 лучше выполнить переименование сразу и больше не поддерживать две канонические координаты.

Во всех целевых примерах ниже используется:

```text
axioma-soft/chatom
axioma-soft/chatom-forum
axioma-soft/chatom-attachments
@axioma-soft/chatom
@axioma-soft/chatom-forum
```

PHP namespaces остаются:

```php
Chatom\
Chatom\Forum\
Chatom\Attachments\
```

***

## Главный вывод

В репозитории уже построена сильная основа:

- immutable plugin graph;
- операции с фиксированными фазами;
- повторная авторизация внутри транзакции;
- idempotency receipts;
- outbox;
- spaces;
- schema components;
- API/SPI-классификация;
- ownership metadata;
- architecture gates;
- versioned event families.

Проблема не в отсутствии архитектуры. Проблема в том, что **логические границы уже существуют, а физические package boundaries им не соответствуют**.

Сейчас `axiomasoft/chatom` содержит не только kernel, но и Attachments, Poll, Voice Message, Webhooks и Forum; все их service providers находятся в Composer auto-discovery, а их namespaces входят в autoload основного пакета. Отключение через `chatom.modules` убирает runtime-регистрацию, но не убирает package source, autoload mappings, release coupling, Composer artifact size и необходимость тестировать всё как одну поставку. ([core composer.json](https://github.com/axiomasoft/chatom/blob/main/packages/core/composer.json), [Plugins.php](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Plugins/Plugins.php))

Целевая архитектура:

```text
Host Laravel application
        │
        ├── axioma-soft/chatom
        ├── axioma-soft/chatom-forum
        ├── axioma-soft/chatom-attachments
        ├── axioma-soft/chatom-poll
        ├── axioma-soft/chatom-voice-message
        ├── axioma-soft/chatom-webhooks
        └── axioma-soft/chatom-testkit [dev]
```

А внутри каждого package:

```text
Package
├── Public API/SPI
├── Internal modules
├── Schema ownership
├── Event schemas
├── HTTP/console adapters
├── Tests
└── Independent artifact
```

Иными словами:

> **Package и module — не конкурирующие понятия. Package отвечает за поставку и версионирование; module отвечает за внутреннюю организацию кода.**

***

# Архитектурная философия

## Принцип ядра

Ядро не должно быть «местом, куда складывают общие классы». Оно должно содержать только механизмы, которые определяют правила существования всей экосистемы.

Ядро владеет:

- протоколом регистрации расширений;
- протоколом выполнения операций;
- транзакционными границами;
- idempotency;
- event envelope;
- outbox;
- spaces;
- schema evolution;
- идентичностью actor/channel/member/message;
- базовыми authorization semantics;
- API/SPI classification;
- diagnostics extensibility;
- repair extensibility;
- driver ports.

Ядро не должно владеть:

- форумными темами;
- рейтингом тем;
- голосованием за ответы;
- тегами и категориями Forum;
- poll options;
- voice probing;
- webhook endpoints;
- attachment upload workflow;
- конкретным search backend;
- конкретной broadcast transport implementation.

Хорошая формулировка границы:

> Core определяет, **как расширение подключается и безопасно выполняется**, но не определяет, **какие необязательные продуктовые функции существуют**.

## Stable Dependencies

Зависимости должны направляться к более стабильным компонентам:

```text
Host application
        ↓
Feature packages
        ↓
Core public API/SPI
        ↓
Leaf contracts and value objects
```

Запрещённые зависимости:

```text
Core → Forum
Core → Attachments
Forum → Attachments internals
Forum → Poll
Poll → Forum
Package A → Package B Eloquent model
Package A → Package B config internals
```

Допустимые зависимости:

```text
Forum → Chatom operation SPI
Forum → Chatom message read port
Forum → Chatom outbox contract
Forum → Chatom schema contract
Forum → Chatom attachment capability contract
```

Текущая документация уже декларирует, что core не импортирует companion namespaces, feature package не импортирует core `Internal`, а package не пишет в чужие таблицы. Эти правила поддерживаются architecture tests, ownership gates и negative fixtures. ([layering rules](https://github.com/axiomasoft/chatom/blob/main/docs/architecture/layering-rules.md), [PackageBoundaryTest](https://github.com/axiomasoft/chatom/blob/main/tests/Arch/PackageBoundaryTest.php), [architecture suite](https://github.com/axiomasoft/chatom/tree/main/tests/Arch))

Нужно распространить эти правила с уровня namespaces на уровень **реальных Composer artifacts**.

## Bounded Context

Forum — не просто набор контроллеров поверх сообщений. Это отдельный bounded context:

- собственная модель topic;
- собственная taxonomy;
- собственное голосование;
- собственная moderation queue;
- собственные subscriptions;
- собственный read state;
- собственный ranking;
- собственная search projection;
- собственные schema steps;
- собственный HTTP API;
- собственная конфигурация;
- собственный operational lifecycle.

Текущий Forum уже физически разделён на `Topics`, `Moderation`, `Votes`, `Subscriptions`, `ReadState`, `Taxonomy`, `Ranking` и `Search`. Он также создаёт отдельный space и отдельные таблицы, а не использует default messenger space. ([Forum source tree](https://github.com/axiomasoft/chatom/tree/main/packages/core/modules/forum/src), [ForumSpaceProvider](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumSpaceProvider.php))

Это практически полное доказательство того, что Forum является самостоятельной единицей поставки.

## Package не обязан быть продуктом

Предыдущий архитектурный аудит использовал критерий:

> Отдельный package должен иметь смысл вне Chatom.

И на этом основании оставил Forum in-package module. ([architecture modularization audit](https://github.com/axiomasoft/chatom/blob/main/audits/2026-10-09-architecture-modularization.md))

Этот критерий слишком жёсткий.

Почти ни один ecosystem adapter не имеет смысла без основного framework:

- Laravel Scout drivers;
- Symfony Messenger transports;
- Flysystem adapters;
- Doctrine extensions;
- PHPUnit plugins;
- PSR implementations.

Но они являются отдельными packages, потому что имеют собственные:

- зависимости;
- security exposure;
- schema;
- release cadence;
- failure modes;
- аудиторию установки;
- эксплуатационные обязанности.

Лучший критерий:

> Можно ли разумно установить и использовать core, никогда не устанавливая эту функцию?

Для Forum ответ — да.

Дополнительные признаки package:

- функция имеет собственные таблицы;
- функция имеет собственные routes;
- функция имеет собственные команды;
- функция имеет собственный frontend;
- функция имеет собственную документацию;
- функция добавляет заметный dependency footprint;
- функция может иметь собственные security advisories;
- функцию могут обновлять независимо;
- большинство core-потребителей могут никогда её не использовать.

Forum удовлетворяет почти всем этим критериям.

***

# Три уровня расширения

## Core module

Это часть ядра, которую невозможно физически убрать без разрушения базовой модели.

Примеры:

```text
Actors
Authorization
Channels
Members
Messages
Operations
Outbox
Events
Plugins
Spaces
Schema
Configuration
Errors
```

Core module:

- поставляется с core;
- не имеет отдельного Composer lifecycle;
- может быть логически изолирован;
- не обязан иметь собственный service provider;
- не может зависеть от feature package;
- должен быть нужен базовому engine.

## Distribution module

Это необязательная функция, которая физически поставляется с package, но включается конфигурацией.

Этот вариант допустим, когда функция:

- очень мала;
- не приносит дополнительных runtime dependencies;
- не имеет собственного release смысла;
- тесно связана с package;
- не создаёт заметного install footprint;
- не требует отдельного security lifecycle.

Пример внутри `chatom-forum`:

```text
Forum/Ranking
Forum/Taxonomy
Forum/Subscriptions
```

Они могут включаться feature flags, но не обязаны становиться отдельными Composer packages.

## Composer package

Это независимая единица установки.

Признаки:

- собственный `composer.json`;
- собственные dependencies;
- собственная schema;
- собственные config roots;
- собственные routes/commands;
- собственный release artifact;
- собственная compatibility matrix;
- может не устанавливаться;
- core полностью работает без неё.

Forum должен относиться сюда.

***

# Целевая классификация

| Область | Цель | Причина |
|---|---|---|
| Actors | Core module | Базовая идентичность |
| Authorization | Core module | Безопасность всех операций |
| Channels | Core module | Основная доменная модель |
| Members | Core module | Основная доменная модель |
| Messages | Core module | Основная доменная модель |
| Operations | Kernel | Единый write protocol |
| Events | Kernel | Wire/event protocol |
| Outbox | Kernel | Durable integration |
| Plugins | Kernel | Extension protocol |
| Capabilities | Kernel | Feature negotiation |
| Spaces | Kernel | Изоляция данных |
| Schema | Kernel | Эволюция хранилища |
| Documents | Core module | Базовый message wire format |
| Mentions | Core или встроенный module | Решить по обязательности |
| Reactions | Core или встроенный module | Решить по обязательности |
| Pins | Встроенный module или package | Не должен раздувать kernel |
| Attachments | Package | Upload/storage/schema/routes |
| Poll | Package | Tables, document node, frontend |
| Voice Message | Package | ffprobe и media-specific logic |
| Webhooks | Package | Egress security и delivery lifecycle |
| Forum | Package | Самостоятельный bounded context |
| Testkit | Dev package | Testbench/Pest dependencies |
| Search implementations | Driver packages | Core хранит только port |
| Broadcasting implementations | Driver packages | Core хранит только port |
| Push implementations | Driver packages | Core хранит только port |
| Presence backends | Driver packages | Core хранит только port |

***

# Текущая архитектура

## Что уже правильно

`PluginRegistrar` принимает class strings, scalars и readonly value objects, чтобы compiled graph можно было сериализовать и восстанавливать из cache. Он поддерживает config sections, schema components, stages, operations, channel types, capabilities, drivers, routes, commands, rebuilders, health checks, pruners, purge members, outbox consumers, message contributors, file providers, media probes, models, agents, document nodes, event families и telemetry labels. ([PluginRegistrar](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Plugins/PluginRegistrar.php))

Это хорошая модель по трём причинам:

1. Plugin registration декларативен.
2. Ошибки можно собирать на compile step.
3. Registration graph может быть cache-safe.

`Plugins::add()` сохраняет только class names и запрещает позднюю регистрацию после разрешения runtime definitions. `Plugins::module()` дополнительно использует `chatom.modules` как allow-list для встроенных distribution modules. ([Plugins.php](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Plugins/Plugins.php))

`PluginManifest` правильно не хранит package version: версия остаётся ответственностью Composer. Он также прямо декларирует, что plugin не должен называть sibling plugin и должен запрашивать необходимые функции через capabilities. ([PluginManifest](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Plugins/PluginManifest.php))

## Где находится перегрузка

`PluginRegistrar` уже содержит более двадцати типов contributions. Его размер — почти 10 KB, а `PluginGraphCompiler` — около 36 KB. ([Plugins tree](https://github.com/axiomasoft/chatom/tree/main/packages/core/src/Plugins))

Это не означает, что public facade нужно немедленно ломать. Но внутренне он должен быть разделён:

```text
PluginCompiler
├── ManifestValidator
├── ConfigContributionCompiler
├── SchemaContributionCompiler
├── OperationContributionCompiler
├── CapabilityContributionCompiler
├── DriverContributionCompiler
├── PresentationContributionCompiler
├── DiagnosticsContributionCompiler
├── EventContributionCompiler
└── OwnershipValidator
```

`PluginRegistrar` можно оставить удобным facade:

```php
$registrar
    ->schema(...)
    ->operation(...)
    ->stage(...)
    ->eventFamily(...);
```

Но за ним должны находиться отдельные typed catalogs.

***

# Критически важное уточнение

## Capabilities сейчас не DI-порты

Предыдущую рекомендацию «Forum получает `MessageFileSource` через capability resolver» нельзя переносить буквально на текущий код.

Сейчас `CapabilityDefinition` описывает:

- feature key;
- compile-time evaluator;
- default enabled state;
- diagnostic code;
- remediation.

Runtime-интерфейс `Capabilities` умеет только проверить, включена ли capability для space. Он **не возвращает implementation сервиса**. ([CapabilityDefinition](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Capabilities/Data/CapabilityDefinition.php), [Capabilities](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Capabilities/Contracts/Capabilities.php))

То есть сейчас:

```php
$capabilities->enabled($space, 'attachments');
```

возможно, а это:

```php
$capabilities->get(MessageFileSource::class);
```

не существует.

Следовательно, нужно разделить два понятия.

### Feature capability

Отвечает:

> Разрешена ли эта функция в данном space?

```php
interface Capabilities
{
    public function enabled(
        SpaceId $space,
        Capability|string $capability,
    ): bool;
}
```

### Service contribution

Отвечает:

> Какой provider реализует этот extension point?

```php
interface ContributionResolver
{
    public function optional(string $slot): ?object;

    public function require(string $slot): object;

    /** @return list<object> */
    public function all(string $slot): array;
}
```

Например:

```text
Slot: chatom.message-files
Contract: MessageFileSource
Cardinality: zero-or-one

Slot: chatom.media-probes
Contract: MediaProbe
Cardinality: zero-or-many, indexed by MediaKind

Slot: chatom.message-contributors
Contract: MessageContributor
Cardinality: zero-or-many
```

На compile step должны проверяться:

- тип implementation;
- cardinality;
- duplicate providers;
- package ownership;
- required slot availability;
- deterministic order.

Не следует превращать capability system в service locator. Лучше оставить две системы:

```text
Capabilities       → feature state
Contribution slots → implementation binding
```

***

# Взаимодействие packages

## Не всё через события

События подходят только для сообщения о факте, который уже произошёл.

Плохой вариант:

```text
Forum emits RequestMessageValidation
Some unknown listener validates
Forum waits for inferred result
```

Здесь event фактически используется как RPC.

Хороший вариант:

```php
$result = $messagePolicy->validate($command);
```

События подходят для:

```text
TopicCreated
AnswerAccepted
PostHidden
VoteCast
SubscriptionChanged
```

События не подходят для:

```text
CanActorCreateTopic?
LoadMessageById
ValidatePostContent
GetAttachment
CalculateCurrentPermissions
```

## Матрица механизмов

| Задача | Механизм |
|---|---|
| Выполнить изменение состояния | Operation pipeline |
| Получить немедленный ответ | Contract/port |
| Прочитать состояние | Query port/read model |
| Добавить шаг в существующую команду | Pipeline stage |
| Объявить необязательную функцию | Feature capability |
| Предоставить реализацию extension point | Contribution slot |
| Реагировать после commit | Integration event + outbox |
| Заменить инфраструктуру | Driver |
| Добавить сериализованный content type | Document node |
| Связать два optional package | Port или bridge package |
| Расширить HTTP API | Package-owned routes |
| Восстановить projection | Rebuilder |

***

# Командная модель

## Operation pipeline

Текущий `OperationDefinition` задаёт ID операции, command class и receipt policy. Core оборачивает plugin stages обязательным envelope: транзакцией space, receipts, outbox recording и event dispatch, которые plugin не может удалить или переставить. ([OperationDefinition](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Operations/Pipeline/OperationDefinition.php))

Фиксированный порядок фаз:

```text
Prepare
Authorize
Validate
Lock
Reauthorize
Persist
Project
Record
AfterCommit
```

`Lock`–`Record` выполняются в транзакции, а ошибка `AfterCommit` не отменяет уже сохранённую операцию. ([Phase](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Operations/Pipeline/Phase.php))

Это один из самых сильных элементов архитектуры, и его нужно сделать центральной философией 1.0:

> Любое изменение бизнес-состояния проходит через одну операцию и одну транзакционную модель.

## Зоны ответственности фаз

| Фаза | Можно | Нельзя |
|---|---|---|
| Prepare | Нормализация command | DB writes |
| Authorize | Предварительное решение доступа | Полагаться на незаблокированное mutable state |
| Validate | Проверка shape и правил | Внешний I/O |
| Lock | Получение блокировок | Бизнес-запись |
| Reauthorize | Повторная проверка на locked state | Внешний I/O |
| Persist | Главная запись операции | Plugin fanout без контроля |
| Project | Синхронные обязательные projections | Внешние системы |
| Record | Audit/outbox/receipts | Network calls |
| AfterCommit | Best-effort notifications | Обязательная для восстановления работа |

## Неясность Persist

`Phase::contributable()` возвращает `false` для `Persist` и объясняет, что там должна находиться ровно одна core write. Но `ForumPlugin` регистрирует многочисленные Forum handlers именно в `Phase::Persist`. ([Phase](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Operations/Pipeline/Phase.php), [ForumPlugin](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumPlugin.php))

Это необходимо отдельно проверить в compiler:

- разрешается ли Persist stage владельцу операции;
- запрещается ли Persist stage стороннему plugin;
- как compiler определяет владельца операции;
- может ли другой package подменить persist handler;
- проверяется ли «ровно один Persist»;
- что происходит при двух Persist declarations.

Целевое правило:

```text
Operation owner:
    exactly one Persist handler

Other packages:
    cannot contribute Persist
    may contribute Validate/Authorize/Project/Record/AfterCommit
```

Это должно быть не комментарием, а compile-time invariant.

***

# Query-модель

## Не возвращать ORM через границу

Feature package не должен получать Eloquent-модель другого package.

Плохо:

```php
use Chatom\Messages\Internal\Models\Message;

$message = Message::query()->findOrFail($id);
```

Хорошо:

```php
interface MessageReader
{
    public function find(MessageId $id): ?MessageView;
}
```

```php
final readonly class MessageView
{
    public function __construct(
        public MessageId $id,
        public ChannelId $channelId,
        public ActorRef $author,
        public DocumentView $document,
        public MessageState $state,
        public int $revision,
        public DateTimeImmutable $createdAt,
    ) {}
}
```

Причины:

- ORM-модель раскрывает таблицу и persistence lifecycle;
- package может случайно вызвать `save()`;
- lazy loading создаёт скрытые запросы;
- внутренние casts становятся частью API;
- модель сложно сделать backward-compatible;
- тесты package требуют реальную schema другого package.

## Query ports Forum

Forum должен публично предоставлять только те запросы, которые нужны host-приложению или другим integration packages:

```php
interface ForumTopicReader
{
    public function bySlug(
        ForumSpaceId $space,
        TopicSlug $slug,
        ForumViewer $viewer,
    ): ?ForumTopicView;
}
```

```php
interface ForumFeedReader
{
    public function paginate(
        ForumFeedQuery $query,
        ForumViewer $viewer,
    ): CursorPage;
}
```

```php
interface ForumSearch
{
    public function search(
        ForumSearchQuery $query,
        ForumViewer $viewer,
    ): ForumSearchResultPage;
}
```

Не нужно публиковать repository contracts, если их никто не должен заменять.

***

# Event architecture

## Три уровня событий

Нужно различать:

### Domain event

Живёт внутри package:

```text
TopicWasCreated
VoteWasChanged
FlagWasResolved
```

Может содержать domain value objects. Не является публичным wire-контрактом.

### Integration event

Пересекает package boundary:

```text
chatom.forum.topic.created.v1
chatom.forum.answer.accepted.v1
chatom.forum.post.hidden.v1
```

Содержит только сериализуемые стабильные данные.

### Delivery event

Адаптация integration event для транспорта:

```text
CloudEvent
Webhook payload
Broadcast payload
Queue message
```

Нельзя использовать один PHP-класс одновременно как domain event, integration schema и WebSocket payload.

## Event envelope

Текущий `EventEnvelope` формирует CloudEvents 1.0 envelope и проверяет утечку viewer-specific fields в shared payload. Это хорошая защита wire boundary. ([EventEnvelope](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Events/EventEnvelope.php))

Но в нём есть архитектурный дефект:

```php
resolve(EventFamilyRegistry::class)
resolve(WireSettings::class)
resolve(ActorDirectory::class)
```

Публичный SPI-класс:

- импортирует `Configuration\Internal\Settings\WireSettings`;
- напрямую обращается к глобальному container;
- сам ищет event family;
- сам вычисляет actor origin;
- сам читает app ID;
- сам сериализует envelope.

Это затрудняет:

- unit testing;
- использование вне Laravel container;
- анализ зависимостей;
- чистое кеширование;
- повторное использование wire DTO.

Целевая конструкция:

```php
final readonly class EventEnvelope
{
    public function __construct(
        public string $specVersion,
        public string $id,
        public string $source,
        public string $type,
        public DateTimeImmutable $time,
        public string $dataContentType,
        public string $dataSchema,
        public ?string $subject,
        public SpaceId $space,
        public ?ActorRef $actor,
        public string $origin,
        public ?int $revision,
        public ?int $position,
        public array $data,
    ) {}
}
```

```php
interface EventEnvelopeFactory
{
    public function create(
        EventFamily $family,
        EventContext $context,
        array $payload,
    ): EventEnvelope;
}
```

Container resolution остаётся в adapter/factory, а не в value object.

## Event versioning

Рекомендуемый wire key:

```text
chatom.forum.topic.created.v1
```

Альтернатива:

```text
type: chatom.forum.topic.created
dataschema: .../forum/topic-created/1.json
```

Следует выбрать одну политику до 1.0.

Правила:

- существующее поле нельзя менять типом;
- обязательное поле нельзя удалить;
- новое обязательное поле означает новую schema version;
- enum нельзя сужать;
- viewer-specific fields не попадают в shared event;
- internal class names никогда не сериализуются;
- Eloquent-модели никогда не сериализуются;
- timestamps всегда имеют явный timezone;
- identifiers имеют документированный тип;
- producer и schema version тестируются contract fixtures.

***

# Outbox

## Что есть сейчас

`OutboxConsumer` описан как contract для фиксации durable work внутри space transaction с выполнением side effects после commit. ([OutboxConsumer](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Outbox/Contracts/OutboxConsumer.php))

`OutboxWriter`:

1. создаёт `event_id`;
2. вставляет запись через `insertOrIgnore`;
3. блокирует существующую запись при replay;
4. проходит по зарегистрированным outbox consumers;
5. переводит запись в `settled` или `fanned`. ([OutboxWriter](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Outbox/OutboxWriter.php))

Но здесь нужна очень строгая семантическая ревизия.

`consume()` вызывается внутри `expand()`, а `expand()` может выполняться внутри уже открытой domain transaction. Следовательно, contract должен ясно определить:

- `consume()` только создаёт durable fanout rows;
- или `consume()` может выполнять side effect;
- разрешён ли network I/O;
- разрешён ли queue dispatch;
- что означает `true`;
- что означает `fanned`;
- где хранится per-consumer delivery state;
- что происходит, если третий consumer падает после двух успешных.

Целевое разделение:

```text
Domain transaction
    ├── domain writes
    ├── event intent
    └── consumer delivery intents
COMMIT

Outbox relay
    ├── claim delivery
    ├── call transport
    ├── record attempt
    └── settle or retry
```

Лучше разделить interfaces:

```php
interface OutboxFanoutContributor
{
    public function key(): string;

    public function supports(IntegrationEvent $event): bool;

    public function stage(
        Space $space,
        OutboxRecord $event,
        FanoutWriter $writer,
    ): void;
}
```

```php
interface DeliveryHandler
{
    public function deliver(DeliveryRecord $delivery): DeliveryResult;
}
```

## Delivery ledger

Минимальные таблицы:

```text
outbox_events
outbox_deliveries
```

`outbox_events`:

```text
id
event_id UNIQUE
space
type
subject
payload
occurred_at
created_at
```

`outbox_deliveries`:

```text
id
event_id
consumer
status
attempts
available_at
claimed_at
settled_at
last_error_code
last_error_at

UNIQUE(event_id, consumer)
```

Это обеспечивает:

```text
at-least-once delivery
+ idempotent consumer
+ observable retries
```

Не нужно обещать exactly-once.

## Forum side effects

Сейчас Forum выполняет:

- rerank marking;
- search projection;
- audit recording;

через pipeline stages, причём часть из них расположена в `AfterCommit`. ([ForumPlugin](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumPlugin.php))

Проблема:

```text
DB COMMIT
process crashes
AfterCommit stage not completed
```

Если durable intent не был записан до commit, работа может потеряться.

Целевой flow:

```text
Persist message
    → update synchronous topic facts
    → set topic.needs_rerank = true
    → record forum.topic.changed
    → record message.changed
COMMIT
    → search projector consumes
    → rank projector consumes
    → broadcaster consumes
    → webhook dispatcher consumes
```

Разделение:

| Работа | Где |
|---|---|
| Инвариант topic/message | Persist/Project |
| `needs_rerank = true` | В транзакции |
| Audit, обязательный для compliance | Record в транзакции |
| Search indexing | Outbox |
| Полный rerank | Outbox/job |
| WebSocket broadcast | Outbox |
| Webhook | Outbox |
| Email/push | Outbox |

***

# Forum как package

## Почему выносить

Forum сейчас включает:

- отдельный space;
- таблицы Forum;
- десять write operations;
- routes;
- config sections;
- schema component;
- health check;
- rebuilders;
- console command;
- ranking;
- search;
- moderation;
- subscriptions;
- read state;
- taxonomy;
- frontend code.

`ForumPlugin` регистрирует channel type, grantable actions, space, schema, routes, commands, rebuilders, health checks, message stages и десять Forum operations. ([ForumPlugin](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumPlugin.php))

HTTP surface включает categories, tags, topics, search, answer acceptance, voting, moderation, read state и subscriptions. ([Forum routes](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/routes/api.php))

Это слишком большой bounded context для скрытого подкаталога внутри core artifact.

## Текущий blast radius

Поиск показывает 48 ссылок на `Chatom\Forum\...` за пределами Forum directory. Они присутствуют в:

- root TestCase;
- architecture tests;
- schema tests;
- performance query plans;
- security fixtures;
- golden fixtures;
- repair tests;
- docs generators;
- pipeline snapshots;
- route contract tests;
- data model generator. ([GitHub search](https://github.com/axiomasoft/chatom/search?q=%22Chatom%5C%5CForum%5C%5C%22&type=code))

Это означает, что extraction нельзя считать простым переносом каталога. Нужно перераспределить ownership тестов и tooling.

***

# Структура monorepo

```text
chatom/
├── composer.json
├── package.json
├── pnpm-workspace.yaml
├── README.md
├── LICENSE
│
├── packages/
│   ├── core/
│   ├── forum/
│   ├── attachments/
│   ├── poll/
│   ├── voice-message/
│   ├── webhooks/
│   ├── testkit/
│   ├── driver-database-search/
│   ├── driver-redis-presence/
│   └── driver-laravel-broadcast/
│
├── examples/
│   ├── comments/
│   ├── forum/
│   ├── support-chat/
│   └── acme-badge/
│
├── apps/
│   └── playground/
│
├── contracts/
│   ├── asyncapi/
│   ├── openapi/
│   ├── schemas/
│   └── fixtures/
│
├── docs/
│   ├── architecture/
│   ├── packages/
│   ├── reference/
│   └── upgrade/
│
├── scripts/
│   ├── release/
│   ├── contracts/
│   ├── architecture/
│   └── distribution/
│
└── tests/
    ├── Architecture/
    ├── Composition/
    ├── Distribution/
    ├── Release/
    └── Upgrade/
```

Root project:

- не публикуется как runtime package;
- координирует path repositories;
- запускает integration matrix;
- агрегирует contracts;
- собирает documentation;
- управляет release workflow.

***

# Структура core

```text
packages/core/
├── composer.json
├── README.md
├── LICENSE
├── phpunit.xml
├── phpstan.neon
├── rector.php
│
├── src/
│   ├── ChatomServiceProvider.php
│   ├── Chatom.php
│   ├── ChatManager.php
│   │
│   ├── Attributes/
│   │   ├── Api.php
│   │   ├── Spi.php
│   │   └── SpiKind.php
│   │
│   ├── Actors/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   └── Internal/
│   │
│   ├── Authorization/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   └── Internal/
│   │
│   ├── Channels/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   ├── Events/
│   │   └── Internal/
│   │
│   ├── Members/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   ├── Events/
│   │   └── Internal/
│   │
│   ├── Messages/
│   │   ├── Contracts/
│   │   │   ├── MessageReader.php
│   │   │   ├── MessageWriter.php
│   │   │   ├── MessageContributor.php
│   │   │   └── MessagePurgeMember.php
│   │   ├── Data/
│   │   ├── Enums/
│   │   ├── Events/
│   │   └── Internal/
│   │
│   ├── Documents/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── NodeDefinition.php
│   │   └── Internal/
│   │
│   ├── Operations/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Pipeline/
│   │   └── Internal/
│   │       ├── Compilation/
│   │       ├── Execution/
│   │       ├── Idempotency/
│   │       └── Transactions/
│   │
│   ├── Events/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── EventFamily.php
│   │   ├── EventFamilyRegistry.php
│   │   └── Internal/
│   │       ├── Compilation/
│   │       ├── Envelope/
│   │       └── Serialization/
│   │
│   ├── Outbox/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   └── Internal/
│   │       ├── Fanout/
│   │       ├── Persistence/
│   │       ├── Relay/
│   │       ├── Retry/
│   │       └── Settlement/
│   │
│   ├── Plugins/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   ├── PluginManifest.php
│   │   ├── PluginRegistrar.php
│   │   ├── Plugins.php
│   │   └── Internal/
│   │       ├── Collection/
│   │       ├── Compilation/
│   │       ├── Validation/
│   │       ├── Cache/
│   │       └── Diagnostics/
│   │
│   ├── Capabilities/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   └── Internal/
│   │
│   ├── Contributions/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   └── Internal/
│   │
│   ├── Spaces/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── ChatSpaceProvider.php
│   │   ├── Space.php
│   │   └── Internal/
│   │
│   ├── Schema/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   ├── Enums/
│   │   └── Internal/
│   │
│   ├── Configuration/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   └── Internal/
│   │
│   ├── Drivers/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   └── Internal/
│   │
│   ├── Diagnostics/
│   ├── Repair/
│   ├── Retention/
│   ├── Telemetry/
│   ├── Errors/
│   └── Support/
│
├── config/
│   └── chatom.php
├── database/
├── resources/
│   └── contracts/
├── routes/
│   └── api.php
└── tests/
    ├── Unit/
    ├── Feature/
    ├── Architecture/
    ├── Contracts/
    └── Distribution/
```

***

# Структура Forum

```text
packages/forum/
├── composer.json
├── package.json
├── README.md
├── LICENSE
├── phpunit.xml
├── phpstan.neon
├── rector.php
│
├── src/
│   ├── ForumServiceProvider.php
│   ├── ForumPlugin.php
│   ├── ForumSpaceProvider.php
│   │
│   ├── Contracts/
│   │   ├── ForumFeedReader.php
│   │   ├── ForumTopicReader.php
│   │   ├── ForumSearch.php
│   │   └── ForumRanker.php
│   │
│   ├── Data/
│   │   ├── ForumFeedQuery.php
│   │   ├── ForumTopicView.php
│   │   ├── ForumSearchQuery.php
│   │   └── ForumSearchResult.php
│   │
│   ├── Enums/
│   │   ├── ForumAction.php
│   │   ├── ForumErrorCode.php
│   │   ├── ForumOperation.php
│   │   └── ForumProjection.php
│   │
│   ├── Events/
│   │   ├── TopicCreated.php
│   │   ├── AnswerAccepted.php
│   │   ├── VoteCast.php
│   │   ├── PostFlagged.php
│   │   ├── PostHidden.php
│   │   └── SubscriptionChanged.php
│   │
│   ├── Topics/
│   │   ├── Contracts/
│   │   ├── Data/
│   │   └── Internal/
│   │       ├── Application/
│   │       │   ├── CreateTopic/
│   │       │   └── AcceptAnswer/
│   │       ├── Domain/
│   │       ├── Persistence/
│   │       └── Presentation/
│   │
│   ├── Moderation/
│   │   └── Internal/
│   │       ├── Application/
│   │       ├── Domain/
│   │       ├── Persistence/
│   │       └── Presentation/
│   │
│   ├── Votes/
│   │   └── Internal/
│   │       ├── Application/
│   │       ├── Domain/
│   │       └── Persistence/
│   │
│   ├── Subscriptions/
│   │   └── Internal/
│   │       ├── Application/
│   │       ├── Domain/
│   │       └── Persistence/
│   │
│   ├── ReadState/
│   │   └── Internal/
│   │       ├── Application/
│   │       └── Persistence/
│   │
│   ├── Taxonomy/
│   │   └── Internal/
│   │       ├── Application/
│   │       ├── Domain/
│   │       ├── Persistence/
│   │       └── Presentation/
│   │
│   ├── Ranking/
│   │   └── Internal/
│   │       ├── Domain/
│   │       ├── Projection/
│   │       └── Repair/
│   │
│   ├── Search/
│   │   └── Internal/
│   │       ├── Query/
│   │       ├── Projection/
│   │       └── Repair/
│   │
│   └── Internal/
│       ├── Contributions/
│       ├── Configuration/
│       ├── Diagnostics/
│       ├── Outbox/
│       ├── Schema/
│       └── Space/
│
├── config/
│   └── chatom-forum.php
├── routes/
│   └── api.php
├── database/
│   └── schema/
├── resources/
│   ├── contracts/
│   │   ├── events/
│   │   └── schemas/
│   └── lang/
├── js/
│   ├── core/
│   ├── vue/
│   ├── react/
│   └── style/
└── tests/
    ├── Unit/
    ├── Feature/
    ├── Architecture/
    ├── Contracts/
    ├── Distribution/
    ├── Upgrade/
    └── Fixtures/
```

***

# ForumPlugin после разделения

Сейчас `ForumPlugin` размером около 15 KB знает обо всех slices Forum. ([ForumPlugin](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumPlugin.php))

Публичная точка входа может остаться одна, но registrations нужно разделить:

```php
final class ForumPlugin implements Plugin
{
    public const string ID = 'chatom.forum';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: self::ID,
            resourceRoot: dirname(__DIR__).'/resources',
        );
    }

    public function register(PluginRegistrar $registrar): void
    {
        foreach (ForumContributions::all() as $contribution) {
            $contribution->register($registrar);
        }
    }
}
```

```php
final class ForumContributions
{
    public static function all(): array
    {
        return [
            new ForumFoundationContribution(),
            new ForumTopicContribution(),
            new ForumModerationContribution(),
            new ForumVoteContribution(),
            new ForumSubscriptionContribution(),
            new ForumReadStateContribution(),
            new ForumSearchContribution(),
            new ForumRankingContribution(),
        ];
    }
}
```

Contribution classes остаются `Internal`. Они не являются отдельными plugins и не получают отдельные IDs.

***

# Composer package Forum

Целевой manifest:

```json
{
  "name": "axioma-soft/chatom-forum",
  "description": "Forum bounded context for Chatom",
  "type": "library",
  "license": "MIT",
  "require": {
    "php": "^8.4",
    "axioma-soft/chatom": "^1.0",
    "illuminate/contracts": "^13.0",
    "illuminate/database": "^13.0",
    "illuminate/routing": "^13.0",
    "illuminate/support": "^13.0"
  },
  "suggest": {
    "axioma-soft/chatom-attachments": "Adds file attachments to forum posts"
  },
  "autoload": {
    "psr-4": {
      "Chatom\\Forum\\": "src/"
    }
  },
  "autoload-dev": {
    "psr-4": {
      "Chatom\\Forum\\Tests\\": "tests/"
    }
  },
  "extra": {
    "laravel": {
      "providers": [
        "Chatom\\Forum\\ForumServiceProvider"
      ]
    },
    "chatom": {
      "owns": {
        "namespaces": ["Chatom\\Forum\\"],
        "config": ["chatom-forum"],
        "plugin-ids": ["chatom.forum"],
        "schema-components": ["forum"],
        "routes": ["chatom.forum.*"],
        "commands": ["chatom:forum:*"],
        "tables": ["forum_*", "chatom_forum_*"],
        "event-types": ["chatom.forum.*"]
      }
    }
  }
}
```

Следует требовать только реально используемые Illuminate components. Текущий core package одновременно требует и множество отдельных `illuminate/*`, и полный `laravel/framework`; dependency analyser должен установить, что действительно необходимо runtime artifact. ([core composer.json](https://github.com/axiomasoft/chatom/blob/main/packages/core/composer.json))

***

# Forum и Attachments

## Текущее противоречие

Комментарий `ForumPlugin` говорит, что Forum требует attachments plugin. Но `ForumSpaceProvider` говорит, что Forum не владеет файлами, attachment feature выключена по умолчанию, а host должен отдельно добавить model binding и включить функцию. ([ForumPlugin](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumPlugin.php), [ForumSpaceProvider](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumSpaceProvider.php))

Это необходимо решить до extraction.

## Рекомендуемое решение

Forum не должен иметь hard dependency на Attachments.

```json
{
  "suggest": {
    "axioma-soft/chatom-attachments": "Enables files in forum posts"
  }
}
```

Forum должен объявлять:

```text
Feature capability:
    attachments enabled for forum space

Required service slot:
    message-files provider exists
```

Compile-time validation:

```text
If forum.attachments = false:
    no provider required

If forum.attachments = true:
    exactly one MessageFileSource required
    forum attachment model mapping required
```

Ошибка должна быть fail-fast:

```text
FORUM_ATTACHMENT_PROVIDER_MISSING
Forum space enables attachments, but no message-files provider is installed.
Install axioma-soft/chatom-attachments or register a compatible provider.
```

Forum не должен:

- импортировать Attachments Eloquent model;
- проверять `class_exists(AttachmentsPlugin::class)`;
- читать `chatom-attachments.*`;
- знать plugin ID `chatom.attachments`;
- писать в attachments table.

***

# Bridges

## Когда bridge не нужен

Если Forum требуется только интерфейс:

```php
MessageFileSource
```

интерфейс должен находиться в core, а Attachments реализует его.

```text
Forum → core contract ← Attachments
```

Bridge package не нужен.

## Когда bridge оправдан

Bridge нужен, если интеграция содержит самостоятельную двустороннюю логику:

```text
Forum attachment moderation
Forum-specific attachment quotas
Forum file indexing
Forum attachment audit projection
```

Тогда:

```text
axioma-soft/chatom-forum-attachments
├── requires chatom-forum
└── requires chatom-attachments
```

Правила bridge:

- владеет только интеграционной логикой;
- не владеет Forum или Attachments core tables;
- не использует internals;
- имеет самостоятельные tests;
- может быть удалён без поломки обоих packages;
- не используется для сокрытия неправильной зависимости.

***

# Spaces

Forum уже использует отдельный space и запрещает использовать `default`. Он определяет отдельные models и tables для channel, member, message, reaction и mention. ([ForumSpaceProvider](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumSpaceProvider.php))

Это правильная изоляция, но необходимо зафиксировать семантику:

> Space — это deployment/data boundary, а не package identity.

То есть:

```text
Package: chatom-forum
Default space ID: forum
Host override: community
Physical tables: chatom_community_*
```

Нельзя связывать:

```text
Composer package name
Plugin ID
Space ID
Database prefix
Route prefix
```

Это независимые identifiers.

## Space-инварианты

- Один space использует одно database connection context.
- Все транзакционные записи операции проходят через это connection.
- Cross-space transaction не поддерживается.
- Cross-space foreign keys запрещены.
- Package schema применима только к явно выбранным spaces.
- Space model map полностью материализуется на compile step.
- Неизвестный model key вызывает compile error.
- Включённая feature без model provider вызывает compile error.
- Runtime не должен угадывать default table другого space.

***

# Ownership данных

| Данные | Владелец |
|---|---|
| channels | Core |
| members | Core |
| messages | Core |
| reactions | Core или Reactions module |
| outbox events | Core |
| operation receipts | Core |
| forum topics | Forum |
| forum votes | Forum |
| forum flags | Forum |
| forum subscriptions | Forum |
| forum taxonomy | Forum |
| poll definitions | Poll |
| poll votes | Poll |
| attachment metadata | Attachments |
| webhook endpoints | Webhooks |
| webhook deliveries | Webhooks |

Правила:

1. Только владелец изменяет таблицу.
2. Другой package использует operation/port.
3. Raw DB write в чужую таблицу запрещён.
4. Package не расширяет чужую таблицу собственными columns.
5. Cross-package projection имеет собственного владельца.
6. Denormalized field имеет одного writer.
7. Projection имеет rebuilder.
8. Удаление package не уничтожает данные автоматически.
9. Uninstall всегда требует explicit destructive flag.
10. Schema component ID не меняется при физическом переносе package.

Текущий ownership gate уже отслеживает namespaces, paths, tables, config keys, commands, routes, event types, npm names, plugin IDs и schema components. После extraction эти declarations должны переехать из единого core manifest в manifests соответствующих packages. ([core ownership metadata](https://github.com/axiomasoft/chatom/blob/main/packages/core/composer.json), [OwnershipGateTest](https://github.com/axiomasoft/chatom/blob/main/tests/Arch/OwnershipGateTest.php))

***

# Schema evolution

## Перед 1.0

Необходимо заморозить:

- schema component IDs;
- schema step IDs;
- logical table names;
- primary key strategies;
- foreign key semantics;
- JSON column meanings;
- index names, если они используются tooling;
- model-map keys;
- uninstall behavior.

Physical extraction Forum не должна создавать новую migration. Код переезжает, но component IDs и step IDs остаются прежними.

## После 1.0

Допустимо в minor release:

- новая таблица;
- nullable column;
- новый индекс;
- новый append-only schema step;
- новый optional package feature.

Требует major или deprecation cycle:

- rename table;
- rename column;
- изменение column type;
- удаление table/column;
- изменение identifier format;
- изменение step ID;
- изменение семантики существующего JSON field.

## Удаление package

Нужны три отдельных операции:

```text
Disable
Uninstall code
Drop data
```

Они не должны быть одним действием.

```bash
composer remove axioma-soft/chatom-forum
```

не должно незаметно удалять Forum tables.

***

# Service providers

## Core provider

Core provider должен:

### register()

- merge core config;
- bind kernel contracts;
- register compiler;
- register definitions cache;
- зарегистрировать core plugin contributions;
- не загружать routes;
- не выполнять DB queries;
- не компилировать graph преждевременно.

### boot()

- загрузить core routes;
- загрузить core migrations/schema integration;
- зарегистрировать commands;
- выполнить минимальную post-registration wiring.

## Forum provider

```php
final class ForumServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/chatom-forum.php',
            'chatom-forum',
        );

        Plugins::add(
            $this->app,
            ForumPlugin::class,
        );
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/chatom-forum.php'
                => config_path('chatom-forum.php'),
        ], 'chatom-forum-config');
    }
}
```

Forum package не должен использовать `Plugins::module()`: этот метод предназначен для feature, физически включённой в distribution и активируемой через `chatom.modules`. Внешний package уже явно установлен через Composer, поэтому регистрируется через `Plugins::add()`. ([Plugins.php](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Plugins/Plugins.php))

Вопрос о дополнительном `enabled` flag остаётся продуктовым:

- `composer require` означает installed;
- config flag может означать enabled;
- space capability может означать enabled for particular space.

Эти состояния нельзя смешивать.

```text
Installed  → package exists
Registered → plugin joined graph
Enabled    → package feature available globally
Active     → capability enabled in this space
```

***

# Public API

## Категории контрактов

Каждый публичный symbol должен принадлежать одной категории.

| Категория | Значение |
|---|---|
| API | Host вызывает |
| SPI Call | Package вызывает core |
| SPI Implement | Package реализует |
| Wire | Сериализованный контракт |
| Testing | Поддерживаемая test utility |
| Internal | Compatibility promise отсутствует |

Текущий проект уже использует `#[Api]` и `#[Spi]`, API manifests, classification tests и BC checks. Это нужно сохранить и расширить на package-specific manifests. ([architecture tests](https://github.com/axiomasoft/chatom/tree/main/tests/Arch), [public API documentation](https://github.com/axiomasoft/chatom/blob/main/docs/reference/public-api.md))

## SPI Implement особенно опасен

Для интерфейса, который реализуют сторонние packages, добавление метода после 1.0 является breaking change.

Поэтому:

```php
interface Plugin
{
    public function manifest(): PluginManifest;
    public function register(PluginRegistrar $registrar): void;
}
```

нельзя расширять новым обязательным методом в minor release.

Лучше добавлять optional capability interfaces:

```php
interface ValidatesPluginConfiguration
{
    public function validate(...): void;
}
```

Compiler проверяет `instanceof`, не ломая существующие plugins.

## Public budget

Каждый PR, добавляющий public symbol, обязан объяснить:

- кто вызывает;
- почему нельзя оставить `Internal`;
- как тестируется совместимость;
- можно ли расширить без добавления symbol;
- является ли тип API или SPI;
- кто владеет его evolution.

***

# Архитектурные запреты

Добавить автоматические правила:

```text
A1  Core imports no feature package namespace.
A2  Feature package imports no core Internal namespace.
A3  Feature package imports no sibling Internal namespace.
A4  Feature package writes no foreign-owned table.
A5  Public type has API/SPI/Wire/Testing classification.
A6  SPI implementation interface changes block BC gate.
A7  Every plugin contribution has one owner.
A8  Every operation has exactly one owner and Persist handler.
A9  External package cannot contribute Persist to foreign operation.
A10 All external effects happen outside domain transaction.
A11 Durable required work has an outbox intent before commit.
A12 Every projection has a rebuilder.
A13 Every event family has a schema.
A14 Every schema component has stable step IDs.
A15 Disabled package contributes no routes, commands or tables.
A16 Core-only installation boots without optional packages.
A17 Packed package tests do not use monorepo source paths.
A18 Package docs do not import sibling internals.
A19 Ownership declarations have no overlaps.
A20 Registration order does not change compiled graph.
A21 Compiled graph is config-cache serializable.
A22 No container resolve() in value objects.
A23 No ORM model crosses package boundary.
A24 No package name is encoded in data rows unless it is protocol identity.
A25 Ratchets may only shrink.
```

Текущая architecture suite уже содержит API, package boundary, ownership, lifecycle, provider, module activation, release workflow, config, error-code и quality gates, поэтому расширение этой системы логично продолжает существующую практику. ([tests/Arch](https://github.com/axiomasoft/chatom/tree/main/tests/Arch))

***

# HTTP и transport boundary

Forum routes сейчас загружаются внутри общего Chatom API group, наследуют prefix, middleware, actor resolution и route name prefix. ([Forum routes](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/routes/api.php))

Это полезный extension point, но его нужно формализовать:

```php
final readonly class RouteContribution
{
    public function __construct(
        public string $file,
        public RouteScope $scope,
        public string $namePrefix,
        public ?string $pathPrefix = null,
    ) {}
}
```

Простой абсолютный путь в `PluginRegistrar::routes()` недостаточно выражает:

- использует ли package core auth;
- какой middleware stack нужен;
- кто владеет route names;
- можно ли отключить HTTP surface;
- является ли это API, webhook callback или admin route;
- допустимо ли подключение к другому domain.

Нужны scopes:

```text
chatom.api
chatom.webhook
chatom.admin
package.standalone
```

Контроллеры остаются `Internal`, а HTTP contract фиксируется через:

- OpenAPI;
- route snapshots;
- request/response fixtures;
- error code registry;
- authorization matrix.

***

# Frontend packages

Если Forum действительно отдельный Composer package, его JavaScript также должен стать отдельным npm package:

```text
@axioma-soft/chatom
@axioma-soft/chatom-forum
@axioma-soft/chatom-attachments
@axioma-soft/chatom-poll
@axioma-soft/chatom-voice-message
```

`@axioma-soft/chatom-forum`:

```json
{
  "name": "@axioma-soft/chatom-forum",
  "version": "1.0.0",
  "type": "module",
  "peerDependencies": {
    "@axioma-soft/chatom": "^1.0.0"
  },
  "exports": {
    ".": "./dist/index.js",
    "./vue": "./dist/vue/index.js",
    "./react": "./dist/react/index.js",
    "./style.css": "./dist/style.css"
  }
}
```

Одни subpath exports внутри `@axiomasoft/chatom` обеспечивают tree-shaking, но не уменьшают install artifact и сохраняют lockstep release coupling. Текущая структура действительно публикует Forum как subpath основного npm package. ([package structure](https://github.com/axiomasoft/chatom/blob/main/docs/architecture/structure.md))

***

# Testing strategy

## Core tests

Core test suite не должна знать Forum internals.

Core проверяет:

- plugin compiler;
- operation protocol;
- event protocol;
- outbox;
- capabilities;
- schema infrastructure;
- spaces;
- drivers;
- extension fixtures;
- core-only boot;
- independent example plugin.

## Forum tests

В Forum package переезжают:

- Forum operations;
- Forum routes;
- Forum authorization;
- Forum concurrency;
- Forum schema;
- Forum search;
- Forum ranking;
- Forum moderation;
- Forum subscriptions;
- Forum read state;
- Forum query plans;
- Forum security matrix;
- Forum rebuilders;
- Forum uninstall;
- Forum upgrade tests.

## Root integration tests

Root сохраняет:

- `core + forum`;
- `core + forum + attachments`;
- `core + all packages`;
- random registration order;
- packed artifacts;
- minimum dependency versions;
- package removal;
- cross-package capability validation;
- schema compatibility;
- complete reference application.

## Artifact tests

Обязательные сценарии:

```bash
composer create-project laravel/laravel consumer
composer require axioma-soft/chatom
php artisan chatom:install
php artisan test
```

Проверить:

```php
class_exists(\Chatom\Forum\ForumPlugin::class) === false;
```

Затем:

```bash
composer require axioma-soft/chatom-forum
php artisan chatom:schema:sync
php artisan route:list
```

Проверить:

- Forum routes существуют;
- Forum schema существует;
- core API не изменился;
- config cache работает;
- route cache работает;
- package auto-discovery работает;
- Forum uninstall не ломает core.

## Database matrix

Минимум:

```text
SQLite
PostgreSQL
MySQL
```

На каждой СУБД:

- fresh install;
- upgrade;
- uninstall dry run;
- concurrent vote;
- accept answer race;
- moderation race;
- deadlock retry;
- outbox replay;
- projection rebuild;
- named connection;
- separate Forum connection.

***

# Security model

## Повторная авторизация

Текущий pipeline поддерживает отдельные `Authorize` и `Reauthorize` stages; Forum повторно проверяет доступ внутри транзакции после lock. ([ForumPlugin](https://github.com/axiomasoft/chatom/blob/main/packages/core/modules/forum/src/ForumPlugin.php), [Phase](https://github.com/axiomasoft/chatom/blob/main/packages/core/src/Operations/Pipeline/Phase.php))

Это нужно сделать обязательным для операций, где authorization зависит от mutable state:

```text
Accept answer
Hide post
Restore post
Resolve flag
Change role
Remove member
Edit/delete message
```

Compiler может требовать:

```text
If operation declares lock-sensitive authorization:
    Authorize required
    Reauthorize required
```

## Package security boundaries

Перед 1.0 проверить:

- IDOR по topic slug и message ID;
- space scoping каждого query;
- hidden post visibility;
- moderator-only fields;
- actor type confusion;
- mass assignment;
- route middleware inheritance;
- upload MIME validation;
- file model mapping;
- search leakage скрытых сообщений;
- event payload privacy;
- webhook SSRF;
- command injection в ffprobe;
- rate limits;
- pagination cursor tampering;
- stale revision updates;
- replay idempotency;
- authorization после row locking.

***

# Производительность

Нужно ввести два набора budgets.

## Core-only budget

```text
Composer runtime dependencies
Package archive size
Autoloaded classes during boot
Service providers
Routes
Commands
Config sections
Schema components
Tables
Compiled plugin graph size
Cold boot time
Memory after boot
Queries for send message
```

## Forum budget

```text
Additional boot time
Additional routes
Additional graph compile time
Topic feed query count
Topic show query count
Search latency
Vote transaction queries
Moderation queue queries
Projection lag
Rerank throughput
Outbox backlog
```

Budget должен фиксировать регрессию, а не абсолютную «идеальную» цифру.

Пример policy:

```text
Core-only package may not gain:
    new required dependency,
    new table,
    new service provider,
    new public SPI,
without an ADR and budget update.
```

Старые performance docs содержат ссылки на `axioma-studio`, которые должны быть исправлены в рамках naming cleanup. ([performance docs](https://github.com/axiomasoft/chatom/blob/main/docs/reference/performance.md))

***

# Observability

Каждая operation должна иметь:

```text
operation_id
correlation_id
actor
space
command type
idempotency key hash
started_at
committed_at
outbox event IDs
result code
failure class
```

Outbox:

```text
event_id
consumer
attempt
available_at
claimed_at
settled_at
failure_code
next_retry_at
```

Telemetry labels должны быть низкокардинальными. Нельзя использовать:

```text
message_id
actor_id
topic_slug
exception_message
```

как metric labels.

Нужны команды:

```bash
chatom:plugins
chatom:plugin chatom.forum
chatom:capabilities --space=forum
chatom:pipelines forum.create-topic
chatom:outbox:status
chatom:outbox:redrive
chatom:forum:doctor
chatom:forum:rebuild
```

***

# Release model

## Версионирование

Core и packages могут стартовать синхронно:

```text
chatom 1.0.0
chatom-forum 1.0.0
chatom-attachments 1.0.0
```

Но дальше версии не обязаны совпадать.

```json
{
  "require": {
    "axioma-soft/chatom": "^1.0"
  }
}
```

Forum `1.3.0` может работать с core `1.1–1.x`, если public SPI совместим.

Не использовать `self.version` между независимо выпускаемыми packages, если lockstep release не является сознательной политикой.

## Compatibility dimensions

1. PHP API.
2. SPI call.
3. SPI implement.
4. HTTP API.
5. Event wire format.
6. Config keys.
7. CLI commands.
8. Error codes.
9. Schema.
10. Plugin IDs.
11. Operation IDs.
12. npm exports.
13. TypeScript API.
14. CSS classes, если обещаны.
15. Route names.
16. Ownership identifiers.

***

# План extraction Forum

## Фаза ноль

- Зафиксировать анализируемый commit.
- Принять naming ADR.
- Принять package/module ADR.
- Принять events ADR.
- Принять outbox ADR.
- Зафиксировать Forum public surface.
- Зафиксировать schema snapshot.
- Зафиксировать route snapshot.
- Зафиксировать operation IDs.
- Зафиксировать plugin ID.
- Зафиксировать event schemas.
- Получить полный список внешних Forum imports.

## Фаза один

Создать package skeleton:

```text
packages/forum/
├── composer.json
├── src/
├── config/
├── routes/
├── resources/
├── js/
└── tests/
```

Пока не менять namespace.

## Фаза два

Перенести source:

```text
packages/core/modules/forum/src
→ packages/forum/src
```

Сохранить:

```text
Chatom\Forum\
chatom.forum
forum.create-topic
forum.accept-answer
forum.cast-vote
...
```

## Фаза три

Перенести package-owned artifacts:

```text
config
routes
resources
docs
js
tests
```

## Фаза четыре

Изменить provider:

```text
Plugins::module()
→ Plugins::add()
```

Удалить Forum provider из core Composer auto-discovery.

## Фаза пять

Перераспределить root tests:

- Forum-specific tests → Forum package;
- cross-package tests → root composition;
- core extension tests → independent fixture plugin.

## Фаза шесть

Удалить root tooling imports Forum internals.

Генераторы должны читать compiled graph, а не hardcode:

```php
new ForumSchemaComponent()
```

Целевой flow:

```text
Installed packages
→ compiled plugin graph
→ schema contribution catalog
→ docs generator
```

## Фаза семь

Вынести frontend:

```text
@axioma-soft/chatom/forum
→ @axioma-soft/chatom-forum
```

На переходный период можно оставить deprecated re-export, только если уже есть пользователи RC.

## Фаза восемь

Добавить packed consumers:

```text
core-only
forum-only-composition
forum+attachments
all-packages
```

## Фаза девять

Удалить остатки:

```text
packages/core/modules/forum
Chatom\Forum\ in core artifact
Forum provider in core composer.json
Forum ownership in core manifest
Forum test autoload in root/core
Forum npm exports in core package
```

***

# Последовательность PR

## PR 1 — решения

- Naming ADR.
- Package boundary ADR.
- Capability vs contribution ADR.
- Event taxonomy ADR.
- Outbox semantics ADR.
- Package versioning ADR.

## PR 2 — инварианты

- Новые architecture gates.
- Exactly-one-operation-owner.
- Exactly-one-Persist.
- No ORM across packages.
- No global resolve in value objects.
- Packed core-only test.

## PR 3 — plugin compiler

- Разделить compiler на subcompilers.
- Ввести contribution slots.
- Оставить совместимый `PluginRegistrar`.
- Добавить graph diagnostics.
- Добавить deterministic graph snapshot.

## PR 4 — events/outbox

- Вынести envelope factory.
- Разделить event intent, fanout и delivery.
- Добавить per-consumer ledger.
- Добавить replay/retry tests.
- Убрать обязательную работу из non-durable AfterCommit.

## PR 5 — Forum skeleton

- Новый Composer package.
- Новый npm package.
- Auto-discovery.
- Package-local ownership.
- Package-local API manifest.

## PR 6 — Forum source

- Перенос без namespace changes.
- `Plugins::add()`.
- Routes/schema/config в package.
- Core artifact очищен.

## PR 7 — tests/tooling

- Перенос Forum tests.
- Удаление Forum internals из root fixtures.
- Graph-driven docs generators.
- Independent extension fixture.

## PR 8 — Attachments integration

- Optional dependency.
- Capability validation.
- Message file slot.
- Composition tests.
- Удаление sibling model imports.

## PR 9 — frontend

- `@axioma-soft/chatom-forum`.
- Peer dependency.
- CSS contract.
- Packed npm consumer.
- Framework adapters.

## PR 10 — release hardening

- Minimum/maximum dependency matrix.
- Schema upgrade matrix.
- API/SPI BC.
- Security suite.
- Performance budgets.
- RC install simulation.
- Upgrade guide.

***

# Вопросы для следующего агента

Эти вопросы нельзя замолчать. Каждый должен завершиться ADR, тестом или явно принятым исключением.

## Идентичность

1. Composer vendor действительно меняется на `axioma-soft` или только словесный бренд?
2. Меняется ли npm scope на `@axioma-soft`?
3. Остаётся ли GitHub organization `axiomasoft`?
4. Нужен ли transition package с `replace/provide`?

## Core boundary

5. Являются ли Reactions обязательной частью базового Chatom?
6. Являются ли Pins обязательными?
7. Являются ли Mentions обязательными?
8. Должны ли concrete database search и broadcast drivers оставаться в core?
9. Какие возможности обязаны работать в core-only install?

## Forum

10. Attachments optional или required?
11. Forum всегда использует отдельный space?
12. Может ли один host создать несколько Forum contexts?
13. Forum space ID должен быть configurable?
14. Кто владеет attachment model для Forum space?
15. Нужен ли React adapter Forum к 1.0?
16. Является ли search обязательной частью Forum?
17. Ranking синхронный или eventual?
18. Audit Forum transactional или asynchronous?

## Operations

19. Как compiler определяет владельца operation?
20. Почему `Persist` non-contributable, но Forum его регистрирует?
21. Разрешена ли одна operation без `Reauthorize`?
22. Какие phases могут изменять command?
23. Может ли plugin добавлять `Db` stage в чужую operation?
24. Как обнаруживается cycle между stage anchors?

## Events

25. Где версионируется event: type или dataschema?
26. Какие Forum события публичны?
27. Какие события process-only?
28. Кто контролирует privacy shared payload?
29. Как строятся viewer-specific projections?
30. Сколько времени гарантируется backward compatibility events?

## Outbox

31. Что конкретно делает `OutboxConsumer::consume()`?
32. Может ли он выполнять network I/O?
33. Как хранится per-consumer success?
34. Что происходит при частичном fanout failure?
35. Каков retry policy?
36. Где dead-letter state?
37. Как выполняется redrive?
38. Какие side effects сейчас могут теряться после commit?

## Schema

39. Заморожены ли Forum step IDs?
40. Есть ли полный schema snapshot?
41. Что происходит при удалении package?
42. Как package возвращается после удаления code?
43. Допустимы ли foreign keys Forum → core tables?
44. Как мигрируется renamed Forum space?

## Public API

45. Какие Forum symbols действительно нужны host?
46. Какие contracts нужны сторонним packages?
47. Какие enums обещаются навсегда?
48. Являются ли operation IDs public API?
49. Являются ли route names public API?
50. Являются ли error codes frozen?

## Release

51. Lockstep или independent versions?
52. Один monorepo tag или package-specific tags?
53. Split repositories или Packagist из subdirectories?
54. Кто генерирует changelog каждого package?
55. Как тестируется package tarball?
56. Какой минимальный срок поддержки minor release?
57. Какова deprecation policy?

***

# Definition of Done 1.0

## Core

- Устанавливается отдельно.
- Не содержит Forum classes.
- Не содержит optional package providers.
- Не требует optional package dependencies.
- Не регистрирует optional routes.
- Не создаёт optional tables.
- Не знает optional plugin IDs.
- Проходит core-only CI.
- Имеет замороженный API/SPI manifest.
- Имеет замороженную schema.
- Имеет документированный event protocol.
- Имеет проверяемую outbox semantics.

## Forum

- Самостоятельный Composer artifact.
- Самостоятельный npm artifact.
- Зависит только от public core API/SPI.
- Не импортирует `Chatom\*\Internal`.
- Не импортирует sibling internals.
- Имеет собственный ownership manifest.
- Имеет собственную test suite.
- Имеет собственную upgrade suite.
- Имеет собственные event schemas.
- Имеет собственные performance budgets.
- Имеет собственную security matrix.
- Может устанавливаться поверх packed core.
- Может быть удалён без поломки core.
- Не меняет schema IDs при extraction.

## Экосистема

- Каноническое имя `axioma-soft` применено последовательно.
- Старое `axioma-studio` отсутствует в активной документации и ссылках.
- Нет hardcoded package lists в generators.
- Plugin graph детерминирован.
- Registration order не влияет на результат.
- Capabilities и service contributions разделены.
- Все обязательные post-commit реакции durable.
- Все projections восстанавливаемы.
- Все public contracts классифицированы.
- Любое нарушение package boundary блокирует CI.

***

# Итоговое направление

Философия Chatom 1.0 должна строиться на десяти правилах:

1. **Core — это протокол и безопасность, а не каталог функций.**
2. **Package отвечает за поставку; module — за внутреннюю структуру.**
3. **Каждое изменение состояния проходит через operation pipeline.**
4. **Событие сообщает о факте, но не заменяет command или query.**
5. **Обязательная асинхронная работа фиксируется до commit.**
6. **Package владеет своими данными, schema и projections.**
7. **Packages знают только public API/SPI core.**
8. **Capabilities описывают доступность функции, contribution slots — её реализацию.**
9. **Публичность является бюджетом и обещанием совместимости.**
10. **Архитектурное правило без автоматического gate не считается правилом.**

Forum при такой модели становится первым главным доказательством качества extension architecture: если его можно вынести без изменения namespace, operation IDs, schema IDs, wire formats и данных, значит граница core действительно построена правильно. Если для extraction приходится добавлять Forum-specific knowledge обратно в core, значит соответствующий extension point ещё не завершён.