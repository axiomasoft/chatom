---
title: Writing a plugin
description: What a chatom plugin can contribute, a step-by-step walkthrough that builds the acme-badge example, and the reference for every registrar contribution, error code and compatibility rule.
---

# Writing a plugin

<!-- source: examples/acme-badge/, packages/core/src/Plugins/, packages/core/src/Plugins/PluginRegistrar.php -->

A plugin is the single extension point of chatom. It is a class that declares what it contributes, plus a service provider that registers the class. Core compiles every registered plugin into one deterministic plugin graph, which is part of the compiled definitions and of the `chatom:optimize` cache. Feature packages such as polls or forums are plugins like any other, and so is your own code.

This page has three parts:

1. [What a plugin can contribute](#what-a-plugin-can-contribute) — the concepts.
2. [Walkthrough: the acme-badge plugin](#walkthrough-the-acme-badge-plugin) — build one step by step from a real example.
3. [Reference](#reference) — every registrar method, the version policy, error codes and compatibility rules.

For a bot, read [Building a bot](/advanced/agents) after this page. For tests, read [Testing plugins](/advanced/testing-plugins). To choose between a plugin, a space, a driver and plain configuration, read [Extending chatom](/advanced/extending).

## What a plugin can contribute

| You want to | Contribute | Registrar method |
| --- | --- | --- |
| Add a new kind of content to a message | A document node with a codec and upgraders | `node()` |
| Store your own data per space | A typed schema definition | `schema()` |
| Change what happens when a message is sent, edited or reacted to | A pipeline stage | `stage()` |
| Add a write that chatom does not have | An operation, with its own stages | `operation()` |
| Announce something to listeners | An event family | `eventFamily()` |
| Add an HTTP endpoint | A typed protected route group | `routeGroup()` |
| Add settings | Typed config definitions | `config()` |
| Plug in a storage, push, search, presence or broadcast backend | A driver factory | `driver()` |
| Add a bot | An agent definition | `agent()` |
| Add operator tooling | Commands, a health check, a pruner, a rebuilder | `commands()`, `healthCheck()`, `pruner()`, `rebuilder()` |

Five rules hold for every plugin:

- **Declarations only.** `manifest()` and `register()` are pure: no I/O, no container lookups, no closures. Every argument is a class name, a scalar or a readonly value object, so the graph survives the cache round trip.
- **One direction.** A plugin depends on core. Core never depends on a plugin. A plugin does not write to a table another package owns.
- **Public surface only.** Import `#[Api]` and `#[Spi]` types, never `Chatom\…\Internal\…`. The architecture gate scans the example's source with PHP name resolution, so aliases and fully qualified names cannot hide a dependency.
- **Reserved ids.** Ids starting with `chatom.` or `core` belong to classes in the `Chatom\` namespace.
- **Disabling is safe.** A disabled plugin contributes nothing, and the data it wrote stays. See [Disabling plugins](#disabling-plugins).

## Walkthrough: the acme-badge plugin

The unpublished [external package](https://github.com/axiomasoft/chatom/blob/main/examples/acme-badge/README.md) depends only on core and the public testkit. Its manifest ID remains `acme.badge`. The inline node and original process family keep their IDs; the new operation/family/route are additive.

### Run the isolated contracts

```sh
cd examples/acme-badge
COMPOSER_ROOT_VERSION=1.0.0 composer install
/usr/bin/php8.4 vendor/bin/pest tests/BadgeDurableOperationTest.php
/usr/bin/php8.4 vendor/bin/pest tests/BadgeRepairContractTest.php
```

### Follow the implementation

| Step | File under `examples/acme-badge/` | Contract |
| --- | --- | --- |
| Installation | `composer.json`, `src/BadgeServiceProvider.php` | Composer dependencies; provider declares the plugin without runtime I/O |
| Compilation | `src/BadgePlugin.php` | Typed schema, operation, stages, event family, delivery, rebuilder, driver and protected route group |
| Transport | `routes/api.php`, `src/Http/BadgeController.php` | POST `badges/{id}` validates title/instance and a nonempty `Idempotency-Key`, resolves actor/space via server contracts, calls `Operations::run` |
| Input | `src/Operations/AwardBadgeCommand.php` | Readonly scalar IDs/title/key; no Request, model, container or lazy collection |
| Safety/write | `src/Operations/AwardBadgeStages.php` | Authorize → Lock → Reauthorize → single Persist; bounded public owner ports; writes only badge tables |
| Fact | `src/Operations/BadgeAwardedFact.php` | Write-once final readonly award/message/instance/title/space/time/revision; explicit shared allowlist |
| Replay | `src/Operations/BadgeReceiptPolicy.php` | Canonical delimiter-safe JSON target; normalized intent; core adds space/actor/operation framing; same key replays, changed intent conflicts |
| Event and intent | `src/Operations/RecordBadgeAward.php` | `IntegrationEvents::record` then `DeliveryWriter::stage` inside Record/space transaction |
| Delivery | `src/Delivery/BadgeNotificationHandler.php` | Common relay; version 1; stable receiver key; HTTP outside transaction |
| Schema | `src/Schema/BadgeSchemaComponent.php`, `src/Schema/Steps/` | Original awards step retained; append-only projection step; dependency on core |
| Read/repair | `src/Messages/BadgeContributor.php`, `src/Repair/BadgeAwardsRebuilder.php` | Snapshot page hydration; inspect is read-only; apply reconstructs only owned projection |
| Node/client | `src/Nodes/`, `js/` | Inline v2 payload, v1 label→title upgrader, Vue renderer |
| Content stages | `src/Stages/RejectEmptyBadge.php`, `RecordBadges.php`, `AnnounceBadges.php` | Validated node awards consume immutable `PersistedMessage`; process announcement is best effort |

The operation ID is `acme.badge.award`. The compiler accepts a full owner prefix alongside the existing short prefix (`badge.*`); neither spelling authorizes another owner. A matching repeat cannot create a second award/event/delivery. Every failure before commit rolls back all local rows. A receipt replay returns its outcome; it does not manufacture a new execution fact.

The original `acme.badge.awarded` family is process-only. The new explicit wire type `acme.badge.awarded.integration`, schema version 1, is registered separately with a closed JSON schema and channel recipient policy. Shared payloads omit viewer state; actor metadata is server-derived. Events report facts and do not replace authorization or query ports.

Configure the trusted host-owned notification service before awarding:

```php
// config/services.php
'acme_badge' => [
    'url' => 'https://badges.example.test/notifications',
    'revision' => 'badge-notifications-v1',
],
```

The service must deduplicate `Idempotency-Key`. This sample destination receives the immutable award allowlist; it is not a per-viewer push subscription. Changing destination semantics requires a new revision; a mismatched pending destination fails explicitly, never silently retargets. Credentials belong in host transport configuration, never in persisted payloads. Use an audited same-ID redrive after restoring a compatible destination.

Schedule the existing `chatom:relay --central` command (or initialize each tenant and use `--expect-tenant`). No badge worker/lease scanner or second delivery ledger exists. A lost wake is recovered by polling; a lost acknowledgement can repeat transport with the same key. The sample test receiver proves deduplication, not exactly-once transport.

The rebuilder copies authoritative `badge_awards` to `badge_award_projection`. It never deletes authoritative awards or repeats external delivery. Plugin disable/removal retains physical data and pending work; use component lifecycle commands for deliberate uninstall. The SQL constraints and schema helpers follow the selected space ID strategy.

`tests/BadgeDurableOperationTest.php` proves commit/replay/conflict, rollback after Persist/Record, no queue/network inside the producer transaction, recovery without wakeup, repeated-key transport after receiver acceptance, immutable payload and shared-schema privacy rejection. `tests/BadgeRepairContractTest.php` proves read-only inspect, deleted/stale repair, repeated apply, unchanged delivery rows and declared classified core imports in an independently installed package.

## Reference

### Plugin and manifest

```php
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final readonly class AcmeBadgePlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(
            id: 'acme.badge',
            resourceRoot: dirname(__DIR__).'/resources',   // absolute; contracts live in <resourceRoot>/contracts; null = none
            databases: [],           // 'pgsql', 'mysql', 'sqlite'; empty = all
        );
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(new ConfigSectionDefinition('chatom-badge', BadgeSection::class))
            ->schema(new SchemaDefinition('acme_badge', BadgeSchemaComponent::class));
    }
}
```

`ChatomExtension` and `ExtensionPlugin` are `#[Spi(kind: IMPLEMENT)]`; `PackmanPluginManifest`, `PluginRegistrar` and `Plugins` are `#[Spi(kind: CALL)]`.
The manifest carries no version: Composer is the version authority.

- `id` — dot-separated lowercase kebab-case segments (`PluginManifest::ID_PATTERN`). Ids starting with `chatom.`
  or `core` are reserved for classes in the `Chatom\` namespace.
- `resourceRoot` — the absolute `resources` directory of the plugin (`contracts/` inside it holds the OpenAPI document, JSON schemas and event schemas). A relative path or one with a `..` segment fails with `PLUGIN_INVALID_RESOURCE_ROOT`.

A plugin never names another plugin: what it needs from a sibling it asks as a capability.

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
| `config(ConfigSectionDefinition ...$sections)` | `ConfigSection` definitions; their settings are bound to the compiled definitions |
| `schema(SchemaDefinition $component)` | a `SchemaComponent` definition, built with the compiled sections |
| `stage(StageDefinition $stage)` | a pipeline stage (see [Operation pipelines](/advanced/pipelines)) |
| `operation(OperationDefinition $operation)` | a plugin operation (below) |
| `channelType(string $key, ChannelTypeDefinition $type)` | a channel type; `chatom.channel_types.<key>` and core presets win |
| `space(SpaceDefinition $provider)` | a `ChatSpaceProvider` definition |
| `capability(CapabilityDefinition $capability)` | a capability id, its evaluator and its default for spaces that do not set the feature |
| `driver(DriverKind $kind, string $name, string $factory, bool $default = false)` | a `DriverFactory` for a `DriverKind`: `Storage`, `Push`, `Search`, `Presence` or `Broadcast` |
| `agent(AgentDefinition $agent)` | a bot: an actor type, its handler and its trigger policy (see [Building a bot](/advanced/agents)) |
| `routeGroup(RouteContribution $routes)` | a typed route group loaded inside the chatom API route group |
| `commands(CommandDefinition ...$commands)` | console command definitions |
| `rebuilder(RebuilderDefinition $rebuilder)` | a `ProjectionRebuilder` definition for `chatom:repair` |
| `healthCheck(HealthCheckDefinition $check)` | a `HealthCheck` slice of `chatom:doctor` |
| `pruner(PrunerDefinition $pruner)` | a `RetentionPruner` definition for `chatom:prune` |
| `purgeMember(PurgeMemberDefinition $member)` | a `MessagePurgeMember` taking part in message purge |
| `outboxConsumer(OutboxConsumerDefinition $consumer)` | an `OutboxConsumer` definition |
| `messageContributor(MessageContributorDefinition $contributor)` | a `MessageViewContributor` (send rules, payloads, `hydrate()` of snapshot page views) |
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
    ->stage(StageDefinition::make('badge.reauthorize')->for('badge.award')->in(Phase::Reauthorize)->handledBy(AuthorizeAward::class))
    ->stage(StageDefinition::make('badge.persist')->for('badge.award')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistAward::class));
```

The operation id starts with the last segment or the full plugin ID (`acme.badge` → `badge.` or `acme.badge.`). Core wraps the operation in
the same envelope as `message.send`: Prepare → Authorize → Validate, then Lock … Record in the space transaction with
the idempotency receipt, `core.record-outbox`, and `core.dispatch-events` after commit. A plugin operation needs an
unconditional Authorize stage of its own plugin (`PIPELINE_UNAUTHORIZED_OPERATION`), an unconditional Reauthorize stage of
its own plugin that repeats the decision on the rows it locks inside the transaction (`PLUGIN_OPERATION_UNLOCKED`), and
exactly one Persist stage of its own plugin.

Run it with `Chatom\Operations\Contracts\Operations::run($operation, $space, $actor, $command)`, which returns an
`OperationResult` (`created`, `unchanged` or `replayed`, plus the facts the stages put on the context). An optional
`Chatom\Operations\Contracts\ReceiptPolicy` names the receipt key (`ReceiptRequest`), the produced resource
(`ReceiptResource`) and restores the facts of an earlier run on replay (`ReceiptReplay`).

### Extend an existing operation

The badge example contributes `badge.reject-empty` to `message.send` in `Phase::Validate`, with
`->after('core.validate-content')`. It sees `MessagePipeData` through `OperationContext::command()`,
rejects whitespace-only titles with `MessageRejectedException(BadgeRejection::Empty)` (`acme.badge.empty`), and puts a
`ValidatedBadges` fact on the context. Facts are typed and write-once. The definition stores class
names and scalars; the resolved stage may receive dependencies through its constructor.

`badge.record` runs in `Phase::Project` with `Effects::Db`. It reads the immutable `PersistedMessage` fact,
resolves tables through `SpaceDefinitions`, and writes only its `badge_awards` and `badge_award_projection` tables on
`OperationContext::connection()`. Core authorization, transaction, receipts and persistence remain
mandatory. Receipt replay skips the projection and prevents a second award row.

`badge.announce` runs after `core.dispatch-events` in `Phase::AfterCommit`, with `Effects::Dispatch`.
It dispatches `BadgeAwarded` to Laravel listeners once per award. Its registered event family is
`acme.badge.awarded`, `EventKind::InProcess`, `EventAudience::Process`.
The declaration sets `owner: 'acme.badge'` and `schema: BadgeAwarded::FAMILY`;
its schema lives at `resources/contracts/events/acme.badge.awarded.json` in the plugin package.
Registering a family describes its contract; it does not enqueue it or send it to clients. This
process observation is best effort. The separate `acme.badge.award` operation above records
`acme.badge.awarded.integration` and `acme.badge.notify` before commit using the public recording/delivery SPI.
A listener failure after commit cannot roll back the message or award.

Inspect the actual compiled order with `php artisan chatom:pipelines message.send`. Custom Validate
stages can reject before database writes; contributed database effects belong in Project or Record,
while a plugin's own operation owns its one Persist stage. Avoid network calls inside transactions.

### Schema components and child state

`BadgeSchemaComponent` implements `SchemaComponent`: id `acme_badge`, owned logical table
`badge_awards`, dependency `core`, and an ordered map of immutable step IDs to `SchemaStep` classes.
`V1_CreateBadgeAwards` creates a compound primary key `(message_id, instance_id)`, a title and
award time, and a cascading foreign key to the space's messages. The foreign key reads a dependency's
identity; the plugin never writes a core table. Every space gets its own award table.

Steps receive `SpaceSchema` and use `reference()`, `time()`, `index()`, `unique()` and `foreign()`
for consistent ID shapes and names. A primary key uses Blueprint's `primary()`; indexes and foreign
keys use the space helpers. A foreign key needs an index with its columns first. Do not use global
DB calls, configuration or changing shared helpers inside a released step. Append a new step for a
schema change instead of editing a released step.

```bash
php artisan chatom:schema:sync
php artisan migrate
php artisan chatom:schema:sync --check
php artisan chatom:schema:doctor
```

Sync recognizes migration files supplied by installed packages and generates missing steps, including
an external component in the default space. A changed existing file is a conflict and is never
overwritten. PostgreSQL/MySQL doctor checks full catalog definitions. SQLite cannot prove every
column, index or foreign-key definition and reports `unverified`; it is not proof of zero catalog
findings. See [Schema](/advanced/schema) for repair, uninstall and forward fixes.

The badge node uses `NodeStorage::Inline`: its versioned payload stays in the message document.
The child table records awards at send time and does not replace that payload or become its mutable
node state. Editing a badge later does not change the award recorded at send time. An interactive
node whose data lives in a child store instead declares `NodeStorage::ChildState`, a `NodeStateStore`,
schema component ID and an `ExtensionHandler`; its restrictions are listed below.

### Routes

`PluginRegistrar::routeGroup()` loads the `RouteContribution` file inside the configured chatom API prefix,
base middleware and `chatom.user` middleware. Use controller class names so route caching works.
The example's `GET badges/{id}` uses a message ID, accepts the optional `space` query, authenticates
through `ActorDirectory`, and requires `Authorizer::memberOf()` before returning that message's
awards. Authentication alone does not grant access to channel data. Test an authenticated outsider
as well as the allowed viewer, and resolve every query through the selected space and connection.

### Drivers

```php
$registrar->driver(DriverKind::Push, 'acme', AcmePushFactory::class, default: true);
```

A `Chatom\Plugins\Contracts\DriverFactory` builds the driver of a `DriverKind` by name; a second driver with the same kind and name is a compile error, and a factory that returns the port of another kind fails resolution with `StorageDriverUnavailableException`. Plugin drivers resolve from the compiled graph; the names of the core built-in drivers (`null`, and `array` for
presence) are reserved. `default: true` selects the driver only while the host
keeps the core fallback of `chatom.drivers.<type>`.

The result must implement the selected driver contract: `Realtime\Contracts\BroadcastDriver`,
`Storage\Contracts\StorageDriver`, `Notifications\Contracts\PushDriver`,
`Messages\Contracts\SearchDriver` or `Realtime\Contracts\PresenceStore`. Select a registered driver
through `chatom.drivers.<type>`; an unknown name fails explicitly rather than silently changing the
backend. The factory can obtain its dependencies from the supplied Laravel container. Keep network
and backend-specific logic in the driver, with the transport-agnostic core depending on its contract.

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

`chatom:nodes:upgrade` makes the stored data current eagerly — see [Commands](/operations/schema#chatom-nodes-upgrade).

### Payload JSON schemas

Ship a schema for the node's current `data`, separate from its envelope and event schemas. The
example's `resources/contracts/payload.schema.json` describes v2 `{ "title": "Gold" }`, requires a
nonblank string of at most 80 characters and rejects extra properties. Its codec rejects malformed
shape, while the Validate stage enforces the nonblank title before projection. A v1→v2 upgrader maps
`label` to `title` deterministically. Supply every historical version in the node contract suite.

Keep payload schemas compatible with the package's Opis validation subset: use `properties`,
`required`, `items`, bounds and `additionalProperties`; avoid `prefixItems` and `$dynamicRef`.
Laravel payload rules and the codec are the runtime write boundary, so a shipped JSON schema alone
does not enforce an invariant. Keep the schema and executable validation in agreement.

## First-party example

`axiomasoft/chatom-attachments` is a plugin like any other. Its provider calls `Plugins::add()`, merges its config, loads its migrations and
publishes the config; every other contribution is declared by the plugin:

```php
final class AttachmentsPlugin implements ChatomExtension, ExtensionPlugin, WithCapabilities, WithConfiguration, WithDiagnostics, WithSchema
{
    public const string ID = 'chatom.attachments';

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: self::ID, version: '1.0.0', requires: ['chatom.core'], resourceRoot: dirname(__FILE__, 2).'/resources');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(new ConfigSectionDefinition('chatom-attachments', AttachmentsSection::class))
            ->schema(new SchemaDefinition('attachments', AttachmentsSchemaComponent::class))
            ->capability(new CapabilityDefinition('attachments', AttachmentsCapabilityEvaluator::class, defaultEnabled: true, diagnosticCode: 'CAP-ATT-001'))
            ->spaceEntity('attachment', 'Attachment', Attachment::class, defaultModel: DefaultAttachment::class)
            ->messageContributor(new MessageContributorDefinition('attachments', AttachmentMessageContribution::class, fields: []))
            ->stage(StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)->handledBy(ValidateAttachments::class))
            ->node(ImageNode::definition())
            ->driver(DriverKind::Storage, 'flysystem', FlysystemDriverFactory::class, default: true)
            ->routeGroup(new RouteContribution('chatom.attachments.api', dirname(__FILE__, 2).'/routes/api.php'))
            ->commands(new CommandDefinition('chatom:attachments:sweep', SweepAttachmentsCommand::class));
    }
}
```

`chatom.voice-message` does not name the attachments plugin: it registers `FfprobeMediaProbe` for `MediaKind::Voice` with
`PluginRegistrar::mediaProbe()`, and the file provider calls that probe for voice-message uploads. Disabling attachments leaves no
provider of message files, so a message with `attachments` fails with `CapabilityAbsentException` and stored voice-message
nodes render without a file; disabling voice-message alone leaves attachments working, uploads of other kinds unchanged,
and shows stored voice-message nodes as `unknown`.

## Disabling plugins

```php
// config/chatom.php
'plugins' => [
    'disabled' => ['acme.badge'],
],
```

A disabled plugin contributes nothing. A
change is part of the graph key, so cached definitions are recompiled, not served stale.

Set `chatom.plugins.disabled` to registered plugin IDs, for example `['acme.badge']`, then rebuild
the definitions cache with `chatom:clear` / `chatom:optimize`. The graph omits their contributions:
nodes, stages, routes and schema components. Remove the frontend factory in the corresponding
application. Existing badge documents remain opaque and show their escaped `fallbackText`;
disabling does not delete messages or award rows. Re-enable the same plugin
before running component maintenance. `chatom:schema:uninstall` is a separate destructive operation;
see [Schema](/advanced/schema#removing-a-component).


## Installing and removing packages

Installing a feature package is enough: `composer require axiomasoft/chatom-forum` makes Laravel auto-discovery call the
package provider, which registers its plugin with `Plugins::add()`. Whether a feature works in a space is decided by
capabilities. To switch an installed package off for the whole application, list it in `extra.laravel.dont-discover` of
the host `composer.json`, or list its plugin id in `chatom.plugins.disabled`. The plugin is then absent from the
compiled graph: no config root, binding, route, command, listener, migration path or publish. Its tables and rows stay, and a package that ships migrations adds none of them to `migrate` while it is disabled: a database migrated with the package disabled has none of its tables, and enabling it later applies its steps then.
Run `config:cache` and `route:cache` again after a change: a cached route file keeps the old set until it is rebuilt.
`chatom:schema:status` shows the components of a package that is not registered as `unregistered`; registering it
again finds the tables and repeats no step. A package provider written by a third party registers the same way:

```php
public function register(): void
{
    Plugins::add($this->app, AcmeBadgePlugin::class);
}
```

## The graph and the cache

The compiler orders enabled plugins by id and merges their contributions in that order; plugins never depend on each other. Its key covers the registered classes and a hash of each plugin class file,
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
| `PLUGIN_INVALID_ID`, `PLUGIN_INVALID_RESOURCE_ROOT`, `PLUGIN_INVALID_DATABASE` | malformed manifest field |
| `PLUGIN_DUPLICATE_ID` | two classes declare one id |
| `PLUGIN_RESERVED_ID` | a reserved id outside the `Chatom\` namespace |
| `PLUGIN_UNKNOWN_DISABLED` | `chatom.plugins.disabled` names an unregistered id |
| `PLUGIN_DATABASE` | a space connection driver is outside the plugin's databases |
| `PLUGIN_DUPLICATE_CONTRIBUTION` | one key from two plugins (stage, operation, channel type, capability, driver, default driver, schema component, config section, event family, space entity, command, node) |
| `PLUGIN_FOREIGN_NAMESPACE` | a contributed class outside the plugin namespace root and not core SPI |
| `PLUGIN_FOREIGN_OPERATION` | an operation id outside the plugin's segment |
| `PLUGIN_INVALID_CONTRIBUTION` | a contribution of the wrong type, or a node with a malformed slug, a version below 1 or an unusable codec |
| `NODE_UPGRADE_CHAIN` | a node's upgraders do not cover exactly 1 … version-1, one step each in order, or one is not an instantiable `NodeUpgrader` |
| `NODE_CHILD_STATE` | `ChildState` without a state model or the id of a schema component of the same plugin, `ChildState` above version 1 or with upgraders, or another storage that declares a model or component |
| `NODE_HANDLER` | a node handler that is not an `ExtensionHandler` |

## First-party companions

The five first-party packages (attachments, voice-message, poll, forum and webhooks) and the built-in broadcasting, presence and search register through `Plugins::add()`. Drivers use `DriverFactory` class names; each companion declares its routes and commands through the registrar. Tests can add stages with `Chatom\Testkit\PipelineTesting::stage($app, $stage)`.
The test helper is development-only; external packages use the registrar for their declarations.

## Frontend

Install renderer factories in each application. The headless `ChatomPlugin<C>` declaration contains a plugin id,
node slugs/versions and framework components; it has no framework dependency or shared mutable registry.

Install the first-party server and frontend packages used below:

```sh
composer require axiomasoft/chatom-attachments axiomasoft/chatom-poll axiomasoft/chatom-voice-message axiomasoft/chatom-forum
npm install @axiomasoft/chatom @axiomasoft/chatom-attachments @axiomasoft/chatom-poll @axiomasoft/chatom-voice-message @axiomasoft/chatom-forum
```

Follow the [feature installation steps](/getting-started/installation#add-a-feature) to apply their schemas.

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { badge } from "@acme/chatom-badge/vue";
import { attachments } from "@axiomasoft/chatom-attachments/vue";
import { poll } from "@axiomasoft/chatom-poll/vue";
import { voiceMessage } from "@axiomasoft/chatom-voice-message/vue";
import { forum } from "@axiomasoft/chatom-forum/vue";
import "@axiomasoft/chatom/vue/style.css";
import "@axiomasoft/chatom-attachments/vue/style.css";
import "@axiomasoft/chatom-poll/vue/style.css";
import "@axiomasoft/chatom-voice-message/vue/style.css";

app.use(createChatom({ chat, plugins: [badge(), attachments(), poll(), voiceMessage(), forum()] }));
```

Register a custom renderer inside Vue `setup()` with `registerNodeRenderer("acme.badge", BadgeRenderer)`.
Registration applies to that subtree. A duplicate slug throws `ChatomRegistryError` with
`Renderer already registered for "acme.badge"`; an intentional local override requires `{ replace: true }`.
The existing `provideExtensions` merge remains available for compatibility; new plugins use factories and
`registerNodeRenderer` so collisions are checked.

React uses the existing provider with an additional `plugins` prop:

```tsx
import { ChatomProvider, ChatomContent } from "@axiomasoft/chatom/react";
import { attachments } from "@axiomasoft/chatom-attachments/react";
import { poll } from "@axiomasoft/chatom-poll/react";
import { voiceMessage } from "@axiomasoft/chatom-voice-message/react";
import "@axiomasoft/chatom-attachments/react/style.css";
import "@axiomasoft/chatom-poll/react/style.css";
import "@axiomasoft/chatom-voice-message/react/style.css";

<ChatomProvider chat={chat} plugins={[attachments(), poll(), voiceMessage()]}>
  <ChatomContent document={message.content} nodes={message.nodes}
    attachments={message.attachments} channelId={message.channel_id} messageId={message.id} />
</ChatomProvider>;
```

`chat` is optional for standalone noninteractive documents. Poll renderers require a chat provider and use the
existing channel action API; preview polls without message ids have disabled controls. Forum has a Vue factory
and no React adapter; it currently declares no document nodes.

Core supplies only the `chatom.link-card` renderer. Install the attachments factory to render `chatom.image` and to get the composer file picker and the file list of a
message; without it the composer is text-only and a message shows no file list. Its renderers and CSS belong to
`@axiomasoft/chatom-attachments/vue`; the headless upload client is `createAttachmentsClient` from
`@axiomasoft/chatom-attachments`. The `<chatom-widget>` imports no module: list the factories you want in its
`plugins` option. Unknown slugs render `fallbackText` with
`data-node-type="extension"`. A server entry with `status: "unknown"` always takes that fallback, even when a
renderer for its slug is installed. Both walkers escape text, reject unsafe link protocols and stop at depth 64.

## Testing your plugin

Install `axiomasoft/chatom-testkit` as a dev dependency and extend its contract suites. [Testing plugins](/advanced/testing-plugins) lists the suites, the hooks each one needs, the JavaScript harness and the generated node manifest, with the acme-badge tests as the worked example.

## Host overrides and identity

A host can add `Space::stage(StageDefinition)` declarations, choose drivers, override policies and
set typed settings per embedding. Space contributions extend the fixed core chain and cannot
remove its mandatory authorization or persistence stages. Resolve the compiled space through
`SpaceDefinitions`; use its connection and physical table names instead of constructing them.

Chatom does not own the host's identity tables. Actors implement `Actors\Contracts\Actor` with
`getChatomId()`, `getChatomName()` and `getChatomAvatar()`. An `ActorProvider` declares a stable type
and kind, implements batch `resolveMany()`, recognizes its actors and authenticates requests through
`fromRequest()`. Register provider classes through `chatom.actors.providers`; `ActorDirectory` maps
actors to typed `ActorRef` values. The default user provider uses the configured user model. On a
protected route an unresolved actor returns 401. Actor references have no foreign key to the
host's tables, and their identity type is independent of the space's key strategy.

Choose `Schema\Enums\IdStrategy` (`uuid7`, `ulid`, `bigint`) through `chatom.ids.default` or
`Space::idStrategy()` before migrating a space. A schema step uses `SpaceSchema::key()` and
`reference()` to follow that strategy; a plugin must not assume every message ID is a UUID.

The agent contracts remain a backend-independent extension boundary. Agent adapters live outside
core, register their actors with the host's identity layer and send replies through the normal
message operation. Keep AI backends, hosted billing, tenant control planes and specialized scale
infrastructure in adapters or host applications. See the
[roadmap](https://github.com/axiomasoft/chatom/blob/main/ROADMAP.md) for planned agent integration
and scaling work; those plans are separate from the badge example.

## When the public seam is insufficient

Before shipping, check the external package rather than relying on a monorepo-only binding:

- Install into a clean Laravel application with copied path repositories or packed artifacts.
- Check every core import for `#[Api]` / `#[Spi]` and keep dependency direction toward core.
- Check cache reload, two independent schema spaces, historical node versions, unknown nodes,
  authorized/denied operations and render fallback with the testkit suites.
- If a needed operation requires an internal class or another package's table write, reduce it to a
  reproducible SPI issue: include the use case, failing external example, affected versions and
  expected public contract. Prefer a declared registrar contribution or a narrow public contract.
- Add a core regression test and record the compatibility decision when extending that seam.
  Never bind internal repositories or bypass authorization in a released plugin.

The badge example exposed a missing default-space schema sync and an incomplete testkit migration
path. The fixes keep existing supplied migrations intact and let the same external schema work in
both a clean application and testkit. No extra migration loader belongs in the plugin provider.
