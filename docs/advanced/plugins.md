---
title: Plugins
---

# Plugins

A plugin is the single extension point of chatom. It is a class that declares what it contributes — configuration
sections, schema components, pipeline stages and operations, channel types, spaces, capabilities, drivers, routes,
commands and maintenance hooks — and a service provider that registers the class. Core compiles every registered
plugin into one deterministic plugin graph, which is part of the compiled definitions and of the `chatom:optimize`
cache.

## SPI reference

### Plugin and manifest

```php
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

final class AcmeBadgePlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'acme.badge',
            package: 'acme/chatom-badge',
            requires: [],            // plugin ids that must be registered and enabled
            optional: [],            // plugin ids ordered before this one when present
            databases: [],           // 'pgsql', 'mysql', 'mariadb', 'sqlite'; empty = all
        );
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->config(BadgeSection::class)->schema(BadgeSchemaComponent::class);
    }
}
```

`Plugin` is `#[Spi(kind: IMPLEMENT)]`; `PluginManifest`, `PluginRegistrar` and `Plugins` are `#[Spi(kind: CALL)]`.
The manifest carries no version: Composer is the version authority.

- `id` — dot-separated lowercase kebab-case segments (`PluginManifest::ID_PATTERN`). Ids starting with `chatom.`,
  `core` or `legacy.` are reserved for classes in the `Chatom\` namespace.
- `package` — the Composer package name of the plugin.

A plugin must be instantiable with `new $class()` and its `manifest()` and `register()` must be pure: no I/O, no
container lookups, no closures. Core instantiates plugins only while compiling the graph — never while serving a
request from the definitions cache.

### Registration

Register the class from `ServiceProvider::register()`; registration after the definitions are resolved is refused.

```php
use Chatom\Plugins\Plugins;

public function register(): void
{
    $this->mergeConfigFrom(__DIR__.'/../config/chatom-badge.php', 'chatom-badge');
    Plugins::add($this->app, AcmeBadgePlugin::class);
}
```

`Plugins::add()` is idempotent per class. The registration order is not significant.

### Registrar

Every argument is a class name, a scalar or a readonly value object, so the graph survives the cache round trip.

| Method | Contribution |
| --- | --- |
| `config(string ...$sections)` | `ConfigSection` classes; their settings are bound to the compiled definitions |
| `schema(string $component)` | a `SchemaComponent`, built with the compiled sections |
| `stage(StageDefinition $stage)` | a pipeline stage (see [Operation pipelines](./pipelines)) |
| `operation(OperationDefinition $operation)` | a plugin operation (below) |
| `channelType(string $key, ChannelTypeDefinition $type)` | a channel type; `chatom.channel_types.<key>` and core presets win |
| `space(string $provider)` | a `ChatSpaceProvider` |
| `capability(CapabilityDefinition $capability)` | a capability id, its evaluator and its default for spaces that do not set the feature |
| `driver(string $type, string $name, string $factory, bool $default = false)` | a `DriverFactory` for `storage`, `push`, `search`, `presence` or `broadcast` |
| `routes(string $file)` | an absolute routes file, loaded inside the chatom API route group |
| `commands(string ...$commands)` | console commands |
| `rebuilder(string $rebuilder)` | a `ProjectionRebuilder` for `chatom:repair` |
| `healthCheck(string $check)` | a `HealthCheck` slice of `chatom:doctor` |
| `pruner(string $pruner)` | a `RetentionPruner` for `chatom:prune` |
| `purgeMember(string $member)` | a `MessagePurgeMember` taking part in message purge |
| `outboxConsumer(string $consumer)` | an `OutboxConsumer` |
| `messageContributor(string $contributor)` | a `MessageContributor` (send rules, payloads, eager loads, wire fields) |
| `spaceEntity(string $key, string $tableSuffix, string $model)` | the base model `chatom:make-space` scaffolds for a space entity |
| `model(string $key, string $model)` | the default model of `chatom.models.<key>`; the host's own `chatom.models.<key>` wins |
| `node(NodeDefinition $node)` | a versioned document node (below) |
| `eventFamily(EventFamily $family)` | an event family |
| `telemetryLabels(string $label, string ...$values)` | allowed values of a telemetry label |

Contributed classes live under the plugin's namespace root (the first two segments of the plugin class namespace) or
are `#[Spi]` classes of the core package. A routes file is an absolute path (POSIX or Windows).

### Plugin operations

```php
use Chatom\Operations\Pipeline\OperationDefinition;

$registrar
    ->operation(OperationDefinition::make('badge.award')->receipts(AwardReceipts::class)->command(AwardBadge::class))
    ->stage(StageDefinition::make('badge.authorize')->for('badge.award')->in(Phase::Authorize)->handledBy(AuthorizeAward::class))
    ->stage(StageDefinition::make('badge.persist')->for('badge.award')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistAward::class));
```

The operation id starts with the last segment of the plugin id (`acme.badge` → `badge.`). Core wraps the operation in
the same envelope as `message.send`: Prepare → Authorize → Validate, then Lock … Record in the space transaction with
the idempotency receipt, `core.record-outbox`, and `core.dispatch-events` after commit. A plugin operation needs an
unconditional Authorize stage of its own plugin (`PIPELINE_UNAUTHORIZED_OPERATION`) and exactly one Persist stage of its
own plugin.

Run it with `Chatom\Operations\Contracts\Operations::run($operation, $space, $actor, $command)`, which returns an
`OperationResult` (`created`, `unchanged` or `replayed`, plus the facts the stages put on the context). An optional
`Chatom\Operations\Contracts\ReceiptPolicy` names the receipt key (`ReceiptRequest`), the produced resource
(`ReceiptResource`) and restores the facts of an earlier run on replay (`ReceiptReplay`).

### Drivers

```php
$registrar->driver('push', 'acme', AcmePushFactory::class, default: true);
```

A `Chatom\Storage\Contracts\DriverFactory` builds the driver by name. Plugin drivers resolve from the compiled graph; the names of the core built-in drivers (`null`, and `array` for
presence) are reserved. `default: true` selects the driver only while the host
keeps the core fallback of `chatom.drivers.<type>`.

### Capabilities

`CapabilityDefinition(id, evaluator, defaultEnabled, diagnosticCode, remediation)` adds a capability id. Spaces that do not set the
feature get `defaultEnabled`; a `CapabilityEvaluator` decides the state, otherwise the capability is enabled while
the space feature is on. `Capabilities::enabled()` and stage `requires()` accept core `Capability` cases and plugin ids.
A `diagnosticCode` such as `CAP-ATT-001` is reported by `chatom:doctor` when the capability is incomplete for a space,
its `-010` sibling (`CAP-ATT-010`) when a space disables it; `remediation` is the operator hint of the first. Spaces and
channel types switch a plugin capability through the open `features` map; core has no flag for any plugin.

### Nodes

A document node is a versioned contribution: the `attrs` of an `extension` node in a message document carry the slug
(`ext`), the `version` the data was written at and the `data` itself. The `chatom.nodes` config key no longer exists —
an application declares its own nodes with its own plugin, like any other package.

```php
use Chatom\Documents\NodeDefinition;

$registrar->node(
    NodeDefinition::make('acme.badge')
        ->version(2)
        ->codec(BadgeCodec::class)
        ->upgraders(BadgeV1ToV2::class),
);
```

| `NodeDefinition` | Meaning |
| --- | --- |
| `make(string $slug)` | `vendor.kind`, unique across core and every enabled plugin |
| `version(int $version)` | the current version, at least 1 |
| `codec(string $codec)` | a `NodeCodec`: `decode(array $data): MessageNodePayload` and `encode()`; `decode` throws `NodePayloadException` (reason, path). None: the node carries no typed payload |
| `upgraders(string ...$upgraders)` | one `NodeUpgrader` per past version, in order (v1→v2, v2→v3 …) |
| `kind(NodeKind $kind)` | `Block` (its own line, default) or `Inline` |
| `storage(NodeStorage $storage, ?string $stateModel, ?string $schemaComponent)` | `Inline` (default), `External` (data stored elsewhere, e.g. an attachment) or `ChildState`, which also names the typed child model and the **id** of the plugin's schema component that creates its table |
| `reference(ReferencePolicy $policy)` | `Snapshot` (default), `Reference` or `Both` |
| `interactive(string $handler)` | an `ExtensionHandler` owns the node's actions |

Codecs and upgraders are created with `new`: no container, no constructor arguments, and pure functions of their
input, because the same upgrade chain runs lazily on read, on edit and in `chatom:nodes:upgrade`. A `NodeUpgrader`
upgrades the data of version `from()` to `from() + 1`.

**Versions and unknown nodes.** The policy is deterministic; only the stored data of a node is ever rewritten.

| The stored node is | Send | Edit | Read |
| --- | --- | --- | --- |
| known, current version | accepted after `decode` and the payload rules | the same | as stored (`status: ok`) |
| known, older version | rejected, `extension_version_outdated` (send the current one) | upgraded through the chain, validated at the current version and **persisted upgraded** | upgraded in the view only, the database is not touched (`status: ok`) |
| known, newer version | rejected, `extension_version_unsupported` | rejected, `extension_version_unsupported` | opaque (`status: unknown`, `reason: future_version`) |
| unknown or disabled slug | rejected, `extension_not_registered` | accepted only unchanged: the stored document carried a node with the same `instanceId` and identical attrs (key order aside); otherwise `extension_unknown_modified` | opaque (`status: unknown`, `reason: unregistered`): attrs and `fallbackText` are returned as stored |

An upgrade chain rewrites the node `data` only, never the rows of a `ChildState` node; therefore a `ChildState` node stays at
version 1 without upgraders (`NODE_CHILD_STATE`). An action is routed only to a node shown as `status: ok`: an opaque node
accepts none (`extension_not_interactive`).

A node that cannot be upgraded (an upgrader throws) is shown as `status: unknown`, `reason: upgrade_failed`, and an
edit that carries it is rejected as `extension_payload_invalid`. A node is never dropped or rewritten because its
plugin is disabled or older than the data.

`chatom:nodes:upgrade` makes the stored data current eagerly — see [Commands](../reference/commands#chatom-nodes-upgrade).

## First-party example

`axiomasoft/chatom-attachments` is a plugin like any other. Its provider only merges its config, calls `Plugins::add()` and
publishes the config; every other contribution is declared by the plugin:

```php
final class AttachmentsPlugin implements Plugin
{
    public const string ID = 'chatom.attachments';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, package: 'axiomasoft/chatom-attachments');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(AttachmentsSection::class)
            ->schema(AttachmentsSchemaComponent::class)
            ->capability(new CapabilityDefinition('attachments', AttachmentsCapabilityEvaluator::class, defaultEnabled: true, diagnosticCode: 'CAP-ATT-001'))
            ->model('attachment', DefaultAttachment::class)
            ->messageContributor(AttachmentMessageContribution::class)
            ->stage(StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)->handledBy(ValidateAttachments::class))
            ->node(ImageNode::definition())
            ->driver('storage', 'flysystem', FlysystemDriverFactory::class, default: true)
            ->routes(__DIR__.'/../routes/api.php')
            ->commands(SweepAttachmentsCommand::class);
    }
}
```

`chatom.voice-message` lists `chatom.attachments` in `requires`: disabling attachments while voice-message is enabled fails
with `PLUGIN_REQUIRES_DISABLED chatom.voice-message → chatom.attachments`; disabling voice-message alone leaves
attachments working and shows stored voice-message nodes as `unknown`.

## Disabling plugins

```php
// config/chatom.php
'plugins' => [
    'disabled' => ['acme.badge'],
],
```

A disabled plugin contributes nothing. Disabling a plugin that another enabled plugin requires fails the compile. A
change is part of the graph key, so cached definitions are recompiled, not served stale.

## The graph and the cache

The compiler orders enabled plugins topologically over `requires` and present `optional` edges, ties broken by id, and
merges their contributions in that order. Its key covers the registered classes and a hash of each plugin class file,
the disabled ids and the version of every installed Composer package; `chatom:optimize`
stores the graph with the definitions, and a matching key loads it without instantiating a plugin. A changed key
recompiles the graph. Run `chatom:optimize` after editing other files a plugin's `register()` depends on.

## Error codes

Every problem of every plugin is collected into one `InvalidPluginGraphException` (`invalid_plugin_graph`), sorted;
each line starts with its code and names the plugin ids involved. A malformed class or manifest throws
`InvalidPluginException` (`invalid_plugin`).

| Code | Meaning |
| --- | --- |
| `PLUGIN_NOT_A_PLUGIN` | the class does not implement `Plugin` |
| `PLUGIN_CONSTRUCTOR` | the class needs constructor arguments |
| `PLUGIN_INVALID_ID`, `PLUGIN_INVALID_PACKAGE`, `PLUGIN_INVALID_DATABASE` | malformed manifest field |
| `PLUGIN_SELF_REFERENCE`, `PLUGIN_REQUIRES_OPTIONAL` | a manifest names itself, or one id as required and optional |
| `PLUGIN_DUPLICATE_ID` | two classes declare one id |
| `PLUGIN_RESERVED_ID` | a reserved id outside the `Chatom\` namespace |
| `PLUGIN_UNKNOWN_DISABLED` | `chatom.plugins.disabled` names an unregistered id |
| `PLUGIN_REQUIRES_MISSING` | a required plugin is not registered |
| `PLUGIN_REQUIRES_DISABLED` | a required plugin is disabled |
| `PLUGIN_CYCLE` | a cycle over requires and present optional edges |
| `PLUGIN_DATABASE` | a space connection driver is outside the plugin's databases |
| `PLUGIN_DUPLICATE_CONTRIBUTION` | one key from two plugins (stage, operation, channel type, capability, driver, default driver, schema component, config section, event family, space entity, command, node) |
| `PLUGIN_FOREIGN_NAMESPACE` | a contributed class outside the plugin namespace root and not core SPI |
| `PLUGIN_FOREIGN_OPERATION` | an operation id outside the plugin's segment |
| `PLUGIN_INVALID_CONTRIBUTION` | a contribution of the wrong type, or a node with a malformed slug, a version below 1 or an unusable codec |
| `NODE_UPGRADE_CHAIN` | a node's upgraders do not cover exactly 1 … version-1, one step each in order, or one is not an instantiable `NodeUpgrader` |
| `NODE_CHILD_STATE` | `ChildState` without a state model or the id of a schema component of the same plugin, `ChildState` above version 1 or with upgraders, or another storage that declares a model or component |
| `NODE_HANDLER` | a node handler that is not an `ExtensionHandler` |

## Companions not yet moved to a plugin

All eight first-party companions register through `Plugins::add()`: attachments, voice-message, poll, forum, webhooks, broadcasting, presence and search. Drivers use `DriverFactory` class names; each companion declares its routes and commands through the registrar. Tests can add stages with `Chatom\Testkit\PipelineTesting::stage($app, $stage)`.
Its declarations become pseudo-plugins `legacy.<sha8(class)>` of the same graph, so duplicates between a legacy
companion and a plugin fail the same way. See [Core boundary](../architecture/core-boundary#временные-швы).
