# P08 — примеры, скелеты и worked examples

Нормативно для сигнатур публичных типов (`#[Spi]`/`#[Api]`): исполнитель меняет сигнатуру только через `D-P08-X*`
(D01 п.3). Тела методов — эталон ядра алгоритма; внутренняя декомпозиция `Internal\*` — свободна.
Базис фактов: HEAD `e4529945` + P07-ревью worktree (D02). Ссылки `§Ex-N` используются в item-контрактах.

---

## §Ex-1 Plugin SPI (P08.1)

```php
<?php // packages/core/src/Plugins/Contracts/Plugin.php
declare(strict_types=1);

namespace Chatom\Plugins\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** A chatom plugin: pure declarations, no I/O, no container lookups, no closures. */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface Plugin
{
    public function manifest(): PluginManifest;

    public function register(PluginRegistrar $registrar): void;
}
```

```php
<?php // packages/core/src/Plugins/PluginManifest.php
namespace Chatom\Plugins;

#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class PluginManifest
{
    public const string ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)+$/';

    /**
     * @param  list<string>  $requires  plugin ids that must be registered and enabled
     * @param  list<string>  $optional  plugin ids integrated when present (ordering only)
     * @param  list<'pgsql'|'mysql'|'mariadb'|'sqlite'>  $databases  empty = every supported driver
     */
    public function __construct(
        public string $id,          // 'chatom.voice-message', 'acme.badge'
        public string $package,     // Composer name: 'axiomasoft/chatom-voice-message'
        public array $requires = [],
        public array $optional = [],
        public array $databases = [],
    ) {
        // guard: ID_PATTERN; package matches '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/';
        // requires ∩ optional = ∅; no self-reference; databases ⊆ allowed → InvalidPluginException (codes below)
    }
}
```

```php
<?php // packages/core/src/Plugins/Plugins.php  (registration entry for providers)
namespace Chatom\Plugins;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class Plugins
{
    /** Call from a ServiceProvider::register(). Idempotent per class; refused after definitions resolved. */
    public static function add(Application $app, string ...$plugins): void
    {
        $known = self::registered($app);
        foreach ($plugins as $plugin) {
            if (! is_a($plugin, Plugin::class, true)) {
                throw InvalidPluginException::notAPlugin($plugin);
            }
            if (in_array($plugin, $known, true)) {
                continue;
            }
            if ($app->resolved(RuntimeDefinitions::class)) {
                throw new LogicException('Plugins must register before definitions are resolved.');
            }
            $known[] = $plugin;
        }
        $app->instance(self::KEY, $known);
    }

    /** @return list<class-string<Plugin>> registration order (NOT significant: the compiler sorts) */
    public static function registered(Application $app): array { /* bound(KEY) ? make(KEY) : [] */ }

    private const string KEY = 'chatom.plugins';
}
```

### Registrar (P08.1; `node()` добавляет P08.2, `agent()` — P08.9)

```php
<?php // packages/core/src/Plugins/PluginRegistrar.php
namespace Chatom\Plugins;

/** Collects one plugin's declarations. Every argument is a class-string, scalar or readonly VO (codec round-trip). */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class PluginRegistrar
{
    /** @param class-string<ConfigSection> ...$sections */
    public function config(string ...$sections): self;
    /** @param class-string<SchemaComponent> $component  factory receives `sections` (как DefinitionsLoader::prepare сейчас) */
    public function schema(string $component): self;
    public function stage(StageDefinition $stage): self;
    public function operation(OperationDefinition $operation): self;          // §Ex-4
    public function channelType(ChannelTypeDefinition $type): self;
    /** @param class-string<ChatSpaceProvider> $provider */
    public function space(string $provider): self;
    public function capability(CapabilityDefinition $capability): self;       // §Ex-3
    /** @param class-string<DriverFactory> $factory  type ∈ storage|push|search|presence|broadcast */
    public function driver(string $type, string $name, string $factory, bool $default = false): self;
    /** Absolute path to a routes file; core loads it inside its API route group (RouteSettings). */
    public function routes(string $file): self;
    /** @param class-string<Command> ...$commands */
    public function commands(string ...$commands): self;
    /** @param class-string<ProjectionRebuilder> $rebuilder */
    public function rebuilder(string $rebuilder): self;
    /** @param class-string<HealthCheck> $check */
    public function healthCheck(string $check): self;
    /** @param class-string<RetentionPruner> $pruner */
    public function pruner(string $pruner): self;
    /** @param class-string<MessagePurgeParticipant> $participant */
    public function purgeParticipant(string $participant): self;
    /** @param class-string<OutboxConsumer> $consumer */
    public function outboxConsumer(string $consumer): self;
    /** @param class-string<MessageContributor> $contributor */
    public function messageContributor(string $contributor): self;
    /** @param class-string<Model> $model  default model for a space entity key ('attachment', 'webhook_endpoint', …) */
    public function spaceEntity(string $key, string $tableSuffix, string $model): self;
    public function eventFamily(EventFamily $family): self;
    /** Telemetry label allowlist extension, e.g. ('failure_class', 'endpoint_disabled', …). */
    public function telemetryLabels(string $label, string ...$values): self;
}
```

Маппинг `LegacyRegistration::*` → registrar (полный, по `facts/legacy-method-counts.txt`):

| Legacy | Registrar / замена | Item, где companions переходят |
|:--|:--|:--|
| `configSections` | `config(...)` | P08.3–P08.5 |
| `schemaComponent` | `schema()`; core/audit — встроенные компоненты компилятора (не плагин) | P08.1 (core), P08.3–P08.5 |
| `stage` | `stage()` | P08.3–P08.5; тесты core — `PipelineTesting::stage()` (§Ex-9) |
| `extension` | P08.2 `node(NodeDefinition)` | P08.2 (core presets), P08.3/P08.4 |
| `channelType` | `channelType()` | P08.4 |
| `space` | `space()` | P08.4 |
| `capabilityEvaluator`, `provideFeature` | `capability(CapabilityDefinition)` | P08.3 |
| `messageContribution` | `messageContributor()` | P08.3 |
| `purgeMember` | `purgeParticipant()` | P08.3, P08.5 |
| `pruner` | `pruner()` | P08.5 |
| `outboxConsumer` | `outboxConsumer()` | P08.5 |
| `doctorSlice` | `healthCheck()` | P08.5 |
| `spaceEntity` / `spaceModels` | `spaceEntity()` | P08.3, P08.5 |
| `spaceTables` | — удалить (0 вызовов) | P08.1 |
| `telemetryLabelValues` | `telemetryLabels()` | P08.5 |
| `defaultDriver` | `driver(..., default: true)` (§Ex-5) | P08.3, P08.5 |
| `ChatManager::extend()` в providers | `driver()` | P08.3, P08.5 |
| `$app->tag([...], 'chatom.repair.rebuilders')` | `rebuilder()` | P08.4 |
| `loadRoutesFrom` / `commands([...])` в providers | `routes()` / `commands()` | P08.3–P08.5 |

Переименования legacy-интерфейсов (P08.1, Rector `RenameClassRector`, карта коммитится `artifacts/P08.1-execution/rename-map.php`):

| Было | Стало (`#[Spi(kind: IMPLEMENT)]`) | Изменение сигнатуры |
|:--|:--|:--|
| `Chatom\Plugins\Legacy\CapabilityEvaluator` | `Chatom\Capabilities\Contracts\CapabilityEvaluator` | нет |
| `Chatom\Plugins\Legacy\DoctorSliceContributor` | `Chatom\Diagnostics\Contracts\HealthCheck` | `sliceCode()` → `code(): string`; `slice(Space)` без изменений |
| `Chatom\Plugins\Legacy\MessageContribution` | `Chatom\Messages\Contracts\MessageContributor` | нет (тип `Message` — `#[Spi]` model, D24) |
| `Chatom\Plugins\Legacy\MessagePurgeMember` | `Chatom\Messages\Contracts\MessagePurgeParticipant` | нет |
| `Chatom\Plugins\Legacy\Pruner` | `Chatom\Retention\Contracts\RetentionPruner` | нет; модуль `Retention` добавляется в закрытый список модулей core (`tests/Arch/Support/ArchitectureGateScanner.php::CORE_MODULES`) |

---

## §Ex-2 Компилятор графа (P08.1) — алгоритм и коды ошибок

Вход: `Plugins::registered($app)` + встроенные core-вклады. Выход: `CompiledPluginGraph` — promoted-поле `RuntimeDefinitions`
(round-trip через `DefinitionsCodec`, как `schemaComponents`), участвует в fingerprint `DefinitionsCache`.

```text
1. for class in registered: p = new class (без контейнера; конструктор без аргументов — иначе PLUGIN_CONSTRUCTOR)
   m = p->manifest(); r = new PluginRegistrar(m->id); p->register(r)
2. disabled = PluginsSection.disabled (chatom.plugins.disabled, list<string>)
3. checks (все собираются, ошибка — одна InvalidPluginGraphException со списком problems, сортированным):
   PLUGIN_DUPLICATE_ID        два класса с одним id
   PLUGIN_RESERVED_ID         id начинается с 'chatom.' или 'core', а класс не в namespace Chatom\
   PLUGIN_UNKNOWN_DISABLED    disabled содержит незарегистрированный id
   PLUGIN_REQUIRES_MISSING    requires указывает на незарегистрированный id
   PLUGIN_REQUIRES_DISABLED   requires указывает на отключённый id (оба id в сообщении)
   PLUGIN_CYCLE               цикл по requires ∪ optional(присутствующие)
   PLUGIN_DATABASE            драйвер connection какого-либо space ∉ manifest.databases (если databases не пуст)
   PLUGIN_DUPLICATE_CONTRIBUTION  один ключ у двух плагинов: stage id, operation id, channel type, capability id,
                              driver (type,name), node slug, schema component id, config section class, event family type,
                              spaceEntity key, command class
   PLUGIN_FOREIGN_NAMESPACE   вклад (class-string) вне namespace-корня класса плагина, кроме классов core `Chatom\` из php-api.json
                              со слоем spi (BoundaryContract, D-P08-07)
4. order = topo-sort(enabled, edges requires ∪ present optional), tie-break по id (strcmp) — детерминизм (pplx-11)
5. merge вкладов enabled-плагинов в порядке order → существующие компиляторы:
   sections → SectionCompiler; schema → SchemaComponentInputs; stages+operations → PipelineCompiler; capabilities → CapabilityCompiler;
   остальное — списки FQCN в CompiledPluginGraph (consumers читают graph, не теги)
```

Worked examples (тест `tests/Unit/Plugins/PluginGraphCompilerTest.php`, по одному `it()`):

| Вход | Ожидаемый выход |
|:--|:--|
| A(`acme.a`), B(`acme.b`, requires a) регистрируются в порядке B, A | order `[acme.a, acme.b]` |
| A, B без рёбер, регистрация B, A | order `[acme.a, acme.b]` (tie-break) |
| B requires `acme.a`, A не зарегистрирован | `PLUGIN_REQUIRES_MISSING acme.b → acme.a` |
| disabled `[acme.a]`, B requires a | `PLUGIN_REQUIRES_DISABLED acme.b → acme.a` |
| disabled `[acme.a]`, B optional a | ok; вклады A отсутствуют; B компилируется |
| A optional B, B requires A | `PLUGIN_CYCLE acme.a → acme.b → acme.a` |
| `Acme\X\Plugin` с id `chatom.x` | `PLUGIN_RESERVED_ID` |
| два плагина со stage `acme.validate` | `PLUGIN_DUPLICATE_CONTRIBUTION stage acme.validate (acme.a, acme.b)` |
| disabled `[acme.nope]` | `PLUGIN_UNKNOWN_DISABLED acme.nope` |
| register() добавляет `Closure` | невозможно по типам (registrar принимает string/VO); тест — PHPStan fixture `tests/Arch/fixtures/plugins/ClosureRegistrar.php` даёт ошибку analyse |

Негативный контроль кэша: `chatom:optimize` → изменить `chatom.plugins.disabled` → `load()` не берёт кэш (fingerprint изменился) —
`tests/Feature/Plugins/PluginGraphCacheTest.php`.

---

## §Ex-3 Capability definition (P08.1, используется P08.3)

```php
<?php // packages/core/src/Capabilities/Data/CapabilityDefinition.php
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class CapabilityDefinition
{
    /** @param class-string<CapabilityEvaluator>|null $evaluator */
    public function __construct(
        public string $id,                 // 'attachments' — ключ features space и channel type
        public ?string $evaluator = null,  // null → state = enabled when feature on
        public bool $defaultEnabled = false,
        public ?string $diagnosticCode = null, // 'CAP-ATT-001'
    ) {}
}
```

`Capability` enum остаётся для core-capabilities (`reactions`, `pins`, `extension_child_storage`); API, принимающие capability,
типизируются `Capability|string` → внутренне строка. `case Attachments` удаляется в P08.3 вместе с residue
(`tests/Arch/core-companion-residue.json`: владельцы attachments-записей переназначаются P08.1 → P08.3, см. досье §5 D-P08-05).

---

## §Ex-4 OperationDefinition для плагинов (P08.1 SPI; применяет P08.4)

`Chatom\Operations\Internal\Pipeline\OperationDefinition` → публичный `Chatom\Operations\Pipeline\OperationDefinition`
(`#[Spi(kind: CALL)]`), builder:

```php
OperationDefinition::make('forum.create-topic')     // id: '<plugin-segment>.<verb>' (PipelineCompiler::OPERATION_ID)
    ->receipts(ForumReceiptPolicy::class)            // optional; `Operations\Internal\Pipeline\Contracts\ReceiptPolicy` → `Operations\Contracts\ReceiptPolicy` #[Spi(IMPLEMENT)]
    ->command(CreateTopicCommand::class);            // class-string команды; OperationContext::command() её экземпляр
```

Правила компилятора для плагинной операции (P08.1 frontier выбирает реализацию, acceptance — фиксирован):
1. Core добавляет обязательный конверт: `core.start` (receipt/idempotency, если `receipts`), транзакция `SpaceTransaction`
   вокруг фаз `Lock…Project`, `core.record-outbox`, `core.dispatch-events` (AfterCommit). Плагин не может их удалить/переставить.
2. Фаза `Authorize` плагинной операции обязана содержать ≥1 стадию (иначе `PIPELINE_UNAUTHORIZED_OPERATION`).
3. Id операции начинается с сегмента id плагина после точки (`chatom.forum` → `forum.`; `acme.badge` → `badge.`), иначе
   `PLUGIN_FOREIGN_OPERATION`.
4. Запуск: `Chatom\Operations\Contracts\Operations::run(string $operation, SpaceId $space, ActorRef $actor, object $command): OperationResult`
   (`#[Spi(kind: CALL)]`) — тот же `OperationRunner`, что для `message.send`.

Acceptance P08.1: `tests/Feature/Plugins/PluginOperationTest.php` — фикстурный плагин `test.ops` с операцией `ops.touch`
(Authorize + Persist стадии) → строка записана, outbox-событие одно, receipt `created`; повтор с тем же ключом → `replayed`;
исключение в Persist → rollback, outbox пуст.

---

## §Ex-5 Drivers без closures (P08.1)

```php
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface DriverFactory
{
    /** @return StorageDriver|PushDriver|SearchDriver|PresenceStore|BroadcastDriver */
    public function make(Container $container, string $name): object;
}
```

`ChatManager::extend(string, string, Closure)` удаляется в P08.5; до этого `ChatManager` резолвит сначала graph-драйверы, затем
`extend`. `driver(..., default: true)` = прежний `defaultDriver`: применяется, только если хост оставил core-fallback
(`chatom.drivers.<type>` равен fallback из `DriversSection`); два плагина с `default: true` для одного type →
`PLUGIN_DUPLICATE_CONTRIBUTION driver-default <type>`.

---

## §Ex-6 Перевод companion — образец (voice-message; P08.3)

Before (`packages/voice-message/src/VoiceMessageServiceProvider.php`, сокращено):

```php
public function register(): void
{
    $this->mergeConfigFrom(__DIR__.'/../config/chatom-voice-message.php', 'chatom-voice-message');
    LegacyRegistration::configSections($this->app, ...self::CONFIG_SECTIONS);
    …
    LegacyRegistration::extension($this->app, self::SLUG, self::definition());
}
```

After:

```php
<?php // packages/voice-message/src/VoiceMessagePlugin.php
namespace Chatom\VoiceMessage;

final class VoiceMessagePlugin implements Plugin
{
    public const string ID = 'chatom.voice-message';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: self::ID,
            package: 'axiomasoft/chatom-voice-message',
            requires: ['chatom.attachments'],
        );
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(VoiceProbeSection::class, VoiceWaveformSection::class)
            ->node(VoiceMessageNode::definition())      // §Ex-7
            ->healthCheck(FfprobeHealthCheck::class);   // если probe включён: бинарник найден
    }
}

// VoiceMessageServiceProvider::register()
$this->mergeConfigFrom(__DIR__.'/../config/chatom-voice-message.php', 'chatom-voice-message');
Plugins::add($this->app, VoiceMessagePlugin::class);
```

`mergeConfigFrom`/`publishes` остаются в provider (Laravel-ресурсы собственного ключа пакета; запись в чужой `chatom.*` — нет).
Гейт: `tests/Arch/LegacyRegistrationTest.php` → переименовать в `PluginRegistrationTest.php`: «вне `packages/core` нет
`LegacyRegistration::`» (после P08.5 — «класса нет»).

---

## §Ex-7 NodeDefinition, codec, upgraders, UnknownNode (P08.2)

```php
<?php // packages/core/src/Documents/NodeDefinition.php
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class NodeDefinition
{
    /** @param list<class-string<NodeUpgrader>> $upgraders  ordered: v1→v2, v2→v3 … */
    private function __construct(
        public string $slug,                       // 'vendor.kind' (существующий паттерн ExtensionTypeDefinition)
        public int $version = 1,
        public ?string $codec = null,              // class-string<NodeCodec>; null = payload-less
        public array $upgraders = [],
        public NodeKind $kind = NodeKind::Block,   // enum Block|Inline (вместо строк NODE_*)
        public NodeStorage $storage = NodeStorage::Inline, // enum Inline|ChildState|Attachment
        public ReferencePolicy $reference = ReferencePolicy::Snapshot,
        public ?string $handler = null,            // class-string<ExtensionHandler>; обязателен при interactive
        public ?string $stateModel = null,         // class-string<Model>; обязателен при ChildState
        public ?string $schemaComponent = null,    // id SchemaComponent плагина; обязателен при ChildState
    ) {}

    public static function make(string $slug): self;
    public function version(int $version): self;
    /** @param class-string<NodeCodec> $codec */
    public function codec(string $codec): self;
    /** @param class-string<NodeUpgrader> ...$upgraders */
    public function upgraders(string ...$upgraders): self;
    public function kind(NodeKind $kind): self;
    public function storage(NodeStorage $storage, ?string $stateModel = null, ?string $schemaComponent = null): self;
    public function reference(ReferencePolicy $policy): self;
    public function interactive(string $handler): self;
}

#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface NodeCodec
{
    /** @param array<string, mixed> $data  data AT the current definition version */
    public function decode(array $data): MessageNodePayload;   // throws NodePayloadException (reason, path)
    /** @return array<string, mixed> */
    public function encode(MessageNodePayload $payload): array;
}

#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface NodeUpgrader
{
    public function from(): int;                               // upgrades data of version from() to from()+1
    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function upgrade(array $data): array;               // pure, deterministic, no container
}
```

Правила (компилятор графа P08.2, коды `NODE_*`):
- upgraders покрывают ровно `1 … version-1` по одному шагу; пропуск/дубль → `NODE_UPGRADE_CHAIN`;
- `storage ChildState` без `stateModel` или `schemaComponent`, либо `schemaComponent` не зарегистрирован тем же плагином → `NODE_CHILD_STATE`;
- interactive без handler → `NODE_HANDLER`; slug в двух плагинах → `PLUGIN_DUPLICATE_CONTRIBUTION node`.

Чтение/запись (`attrs.version` уже обязателен в `DocumentValidator::validateExtensionNode`):

| Ситуация | Send | Edit | Read (`MessageView`) |
|:--|:--|:--|:--|
| known, `attrs.version == def.version` | decode → валидно | то же | как есть |
| known, `attrs.version < def.version` | reject `extension_version_outdated` (клиент шлёт текущую) | upgrade chain → decode → **persist upgraded** | lazy upgrade в view, БД не меняется |
| known, `attrs.version > def.version` | reject `extension_version_unsupported` | reject | `UnknownNode` (reason `future_version`) |
| unknown/disabled slug | reject `extension_not_registered` | разрешено только если узел с тем же `instanceId` уже был в сохранённом документе и его attrs байт-в-байт совпадают; иначе reject `extension_unknown_modified` | `UnknownNode` (reason `unregistered`), attrs сохранены, fallbackText отдаётся |

`UnknownNode` — не класс-обёртка в документе: `ResolvedExtension` получает `status: 'ok'|'unknown'` и `reason`; JSON узла не
изменяется (pplx-04: opaque node, без потерь).

Eager-команда: `chatom:nodes:upgrade {--node=} {--space=*} {--chunk=500} {--dry-run}`:
1. для каждого space и сообщения, содержащего `attrs.ext == node` с `version < def.version` (поиск JSON-путём не переносим — скан чанками по `id`);
2. upgrade → decode (валидация) → `UPDATE messages SET content=? WHERE id=? AND revision=?` (оптимистично; конфликт → пропуск + счётчик `conflicts`);
3. вывод `chatom:nodes:upgrade node=<slug> scanned=N upgraded=N conflicts=N invalid=N` (invalid — decode упал: узел не трогаем, exit 1).

Worked example (`tests/Unit/Documents/NodeUpgradeTest.php`): `acme.badge` v2, upgrader `V1ToV2` переименовывает `label`→`title`:
вход `{"ext":"acme.badge","version":1,"data":{"label":"Gold"}}` → view `{"version":2,"data":{"title":"Gold"}}`, БД без изменений;
edit того же сообщения → в БД `version:2`; `chatom:nodes:upgrade --node=acme.badge --dry-run` на 3 сообщениях v1 → `scanned=3 upgraded=3 conflicts=0 invalid=0`, БД не меняется.

---

## §Ex-8 Frontend registry (P08.6)

```ts
// packages/core/js/core/plugins.ts  (headless, framework-free)
export interface ChatomNodeDefinition { slug: string; version: number; upgrade?: (data: unknown, from: number) => unknown }
export interface ChatomPlugin<C = unknown> { id: string; nodes?: ChatomNodeDefinition[]; renderers?: Record<string, C> }

// packages/core/js/vue/plugins.ts
export function createChatom(options: { plugins?: ChatomPlugin<Component>[] } = {}): Plugin /* vue */ {
  const registry = new RendererRegistry<Component>();   // per-app, не module singleton (pplx-10)
  for (const plugin of options.plugins ?? []) for (const [slug, c] of Object.entries(plugin.renderers ?? {})) registry.register(slug, c);
  return { install(app) { app.provide(extensionsKey, registry.freeze()); } };
}
export function registerNodeRenderer(slug: string, component: Component, opts?: { replace?: boolean }): void; // в setup(), для поддерева
// RendererRegistry.register: дубль без replace → throw new ChatomRegistryError(`Renderer already registered for "${slug}"`)

// packages/core/js/react/plugins.tsx
export function ChatomProvider(props: { plugins?: ChatomPlugin<ComponentType<NodeProps>>[]; children: ReactNode }): JSX.Element;
export function ChatomContent(props: { document: MessageDocument; extensions?: ResolvedExtension[] }): JSX.Element; // новый: React рендерит документ
```

Плагинный пакет (`@axiomasoft/chatom-voice-message/vue`):

```ts
export const VOICE_MESSAGE_SLUG = "chatom.voice-message";
export function voiceMessage(): ChatomPlugin<Component> {
  return { id: "chatom.voice-message", nodes: [{ slug: VOICE_MESSAGE_SLUG, version: 1 }], renderers: { [VOICE_MESSAGE_SLUG]: VoiceMessageRenderer } };
}
// app: createApp(App).use(createChatom({ plugins: [voiceMessage(), poll()] }))
```

Worked examples (Vitest): два плагина с одним slug → throw с текстом `Renderer already registered for "chatom.poll"`;
`replace: true` → второй выигрывает; неизвестный slug → `ExtensionFallbackNode` с `data-node-type` и `fallbackText`;
`status: 'unknown'` из сервера → fallback даже при зарегистрированном renderer (версия из будущего).

---

## §Ex-9 Testkit contracts (P08.7)

PHPUnit-совместимые абстрактные наборы (pplx-09), запускаются и из Pest (`uses()` не требуется — класс-тесты):

```php
<?php // packages/testkit/src/Contracts/PluginContractTestCase.php
namespace Chatom\Testkit\Contracts;

abstract class PluginContractTestCase extends PackageTestCase
{
    /** @return class-string<Plugin> */
    abstract protected function plugin(): string;

    public function test_plugin_graph_compiles(): void;                // assertPluginCompiles
    public function test_config_cache_round_trip(): void;              // config:cache + chatom:optimize + load from cache
    public function test_namespace_boundary(): void;                   // все class-string вкладов внутри namespace плагина
    public function test_schema_two_spaces_up_down_doctor_clean(): void; // 2 spaces (bigint + uuid), migrate, doctor findings=0, rollback
}

abstract class NodeContractTestCase extends PackageTestCase
{
    abstract protected function definition(): NodeDefinition;
    /** @return iterable<string, array{array<string,mixed>}> valid data at current version */
    abstract public static function validPayloads(): iterable;
    /** @return iterable<string, array{array<string,mixed>, string}> data + expected reason */
    abstract public static function invalidPayloads(): iterable;
    /** @return iterable<string, array{int, array<string,mixed>, array<string,mixed>}> from, old data, expected current */
    public static function upgradeCases(): iterable { return []; }

    public function test_round_trip(): void;            // decode(encode(x)) == x, без контейнера (G-07)
    public function test_invalid_rejected(): void;
    public function test_upgrade_chain(): void;
    public function test_unknown_safe(): void;          // отключённый плагин: документ читается, edit с неизменным узлом проходит
}
// StageContractTestCase, HandlerContractTestCase, OperationContractTestCase, ProjectionContractTestCase — тот же стиль
```

Покрытие 10 проверок аудита G-04/G-06/G-07 (`plans/archive/2026.09.26-№1-CHATOM-STABLE-API/findings/00-audit-verification.md` §Contract test kit):

| # | Проверка | Метод testkit |
|:--|:--|:--|
| 1 | compile | `PluginContractTestCase::test_plugin_graph_compiles` |
| 2 | round-trip | `NodeContractTestCase::test_round_trip` |
| 3 | invalid reject | `NodeContractTestCase::test_invalid_rejected` |
| 4 | upgrades | `NodeContractTestCase::test_upgrade_chain` |
| 5 | child table / ID strategy | `PluginContractTestCase::test_schema_two_spaces_up_down_doctor_clean` |
| 6 | idempotent handler | `HandlerContractTestCase::test_same_action_key_replays` |
| 7 | unauthorized без side effects | `HandlerContractTestCase::test_unauthorized_writes_nothing`, `OperationContractTestCase::test_unauthorized_writes_nothing` |
| 8 | projection без утечек | `ProjectionContractTestCase::test_viewer_projection_hides_foreign_state` |
| 9 | `config:cache` | `PluginContractTestCase::test_config_cache_round_trip` |
| 10 | граница namespace | `PluginContractTestCase::test_namespace_boundary` |

JS: `@axiomasoft/chatom-testkit` (`packages/testkit/js`) — `renderNode(plugin, node, { framework: 'vue'|'react' })` +
`nodeFixtures(slug)`; Vitest + `@vue/test-utils` / `@testing-library/react` как peer.

`PipelineTesting::stage(Application, StageDefinition)` (`Chatom\Testkit\PipelineTesting`, доставляет P08.5) заменяет `LegacyRegistration::stage()` в тестах
(28 вызовов — `facts/legacy-call-sites.txt`): регистрирует тестовый плагин `test.pipeline-<n>` с этой стадией до резолва definitions.

---

## §Ex-10 acme-badge (P08.8)

```text
examples/acme-badge/
├── composer.json        # acme/chatom-badge, PSR-4 Acme\ChatomBadge\ → src/, require axiomasoft/chatom ^1.0@rc,
│                        #   require-dev axiomasoft/chatom-testkit; extra.laravel.providers
├── package.json         # @acme/chatom-badge, exports "." "./vue", peer @axiomasoft/chatom ^1.0.0-rc.1, vue
├── src/BadgePlugin.php  # id acme.badge, package acme/chatom-badge
├── src/BadgeServiceProvider.php
├── src/Nodes/{BadgeCodec,BadgePayload,V1ToV2}.php     # v2: label→title
├── src/Schema/{BadgeSchemaComponent,Steps/V1_CreateBadgeAwards}.php  # child-state таблица badge_awards
├── src/Stages/RejectEmptyBadge.php      # Phase::Validate ->after('core.validate-content')
├── src/Events/BadgeAwarded.php          # eventFamily acme.badge.awarded
├── routes/api.php                        # GET badges/{id}
├── js/{index.ts, vue/index.ts, vue/BadgeRenderer.vue}
└── tests/{Pest.php, BadgePluginTest.php, BadgeNodeTest.php, …}  # только testkit-наборы
```

CI: строка `cell-php84-l13-sqlite-acme-badge` в `tests/Consumer/matrix.json` (`profile: "acme-badge"`) — существующий
`scripts/test-consumer-install.sh` создаёт чистое Laravel-приложение, path-repo `symlink:false` (pplx-15) на `packages/core` и
`examples/acme-badge`, `chatom:schema:sync` → `migrate` → smoke `tests/Consumer/acme-badge-smoke.php`: send с узлом v1 → read v2
(lazy) → `chatom:nodes:upgrade --node=acme.badge` → `upgraded=1`. Барьер = `git diff --exit-code -- packages/core` после
изменений примера в том же item должен показывать только изменения SPI, оформленные D-P08-X*.

---

## §Ex-11 Agent SPI (P08.9) — целевые сигнатуры (frontier уточняет внутренности)

```php
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class AgentDefinition
{
    /** @param class-string<AgentHandler> $handler  @param class-string<TriggerPolicy> $trigger */
    public function __construct(public string $actorType, public string $handler, public string $trigger, public int $maxDepth = 3) {}
}
// PluginRegistrar::agent(AgentDefinition)

interface AgentHandler { public function key(): string; public function handle(AgentTrigger $trigger, AgentReply $reply): void; } // существует
interface AgentReply  // существует; добавить поэтапный ответ:
{
    public function send(string $body): MessageId;                 // было void
    public function draft(string $body): MessageId;                // черновик (обычное сообщение с флагом в extra? — решает P08.9)
    public function revise(MessageId $message, string $body): void; // revision = edit операция
}
```

Анти-цикл (pplx-07, pplx-08): стадия `agents.trigger` (`AfterCommit`, `->for('message.send')->after('core.dispatch-events')`, D-P06 §6):
`origin == Agent` → не триггерит (кроме allowlist в `AgentDefinition`, по умолчанию пусто); глубина цепочки (`trigger_depth` в
OperationContext факте) > `maxDepth` → стоп + метрика; job `RunAgentHandler` `ShouldBeUnique`, `uniqueId = "<agent>:<trigger message id>"`,
`afterCommit()`; дедупликация обработки — receipt операции send с idempotency key `agent:<agent>:<trigger message id>` (повтор job → `replayed`).

echo-bot: `examples/echo-bot` (Composer path, без npm): таблица `bots` (компонент примера), `ActorProvider` типа `bot` (`ActorKind::Agent`),
`EchoHandler` отвечает `echo: <text>` на mention; testkit-сценарий `AgentScenario`: `users.id=1` и `bots.id=1` в одном канале; два бота
с mention друг друга → ровно 1 ответ каждого (глубина/origin), повтор job → 0 новых сообщений.

---

## §Ex-12 Node manifest для сверки PHP↔JS (P08.7)

`scripts/generate-node-manifest.php [--check]` — по образцу `scripts/generate-config-schema.php`: поднимает testbench со всеми first-party
плагинами, читает `CompiledPluginGraph`, пишет в каждый пакет-владелец `resources/contracts/nodes.json`:

```json
{ "schema": "chatom-nodes/v1", "plugin": "chatom.poll", "nodes": [ { "slug": "chatom.poll", "version": 1, "kind": "block", "storage": "child_state", "interactive": true } ] }
```

`--check`: сравнивает с файлом, stale → `node-manifest: stale packages/poll/resources/contracts/nodes.json`, exit 1.
JS: `nodeVersionMatches(plugin: ChatomPlugin, manifest: NodesManifest): string[]` — список расхождений (пусто = ок); worked example:
фабрика `poll()` с `version: 2` при манифесте `1` → `["chatom.poll: js 2 ≠ php 1"]`.
