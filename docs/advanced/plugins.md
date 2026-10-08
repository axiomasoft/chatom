---
title: Writing a plugin
---

# Writing a plugin

A plugin is the single extension point of chatom. It is a class that declares what it contributes — configuration
sections, schema components, pipeline stages and operations, channel types, spaces, capabilities, drivers, routes,
commands and maintenance hooks — and a service provider that registers the class. Core compiles every registered
plugin into one deterministic plugin graph, which is part of the compiled definitions and of the `chatom:optimize`
cache.

The unpublished [`examples/acme-badge`](https://github.com/axiomasoft/chatom/tree/main/examples/acme-badge)
package is a complete external example. Its Composer name is `acme/chatom-badge`, its namespace is
`Acme\ChatomBadge\`, and its npm name is `@acme/chatom-badge`. It adds an inline badge node, a v1→v2
upgrade, a child award table, validation and projection stages, an in-process event, a protected read
route and a Vue renderer. It depends on core and testkit, and is never included in `chatom-full`.

## Start from the external example

In this checkout, run its PHP contract suites and renderer tests:

```bash
cd examples/acme-badge
COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install
composer test
cd ../..
pnpm install
pnpm --filter @acme/chatom-badge test
CONSUMER_ROW_ID=cell-php84-l13-sqlite-acme-badge bash scripts/test-consumer-install.sh
```

The consumer row creates a disposable Laravel 13 application and installs both core and the example
through Composer path repositories with `options.symlink: false`. Changes in the checkout cannot
silently change the installed copy. It checks discovery and optimize/clear, synchronizes and migrates
the external schema, sends and replays a v1 badge through a frozen v1 release fixture, then restores
the v2 plugin in a new PHP process. It proves lazy read upgrades, eager `chatom:nodes:upgrade`,
the authorized/denied route and preservation of opaque data after disable. SQLite doctor output
retains catalog limitations as `unverified`; structural findings must be zero.

For your own package, replace the example's names and declare `axiomasoft/chatom` in `require`,
`axiomasoft/chatom-testkit` in `require-dev`, your PSR-4 namespace in `autoload` and your provider in
`extra.laravel.providers`. Composer package versions and dependencies are SemVer surfaces. The
example's local path repositories belong to development; root-only repository configuration must
also be present in the consuming application when installing an unpublished plugin. Its private
npm package exposes source files for this workspace; publish compiled JavaScript and declaration
files with explicit exports when turning it into a real distributable package.

Use `#[Api]` types for application contracts and `#[Spi]` types for extension points. Import no
`Chatom\…\Internal\…` classes or unclassified core types. The architecture gate scans the example's
source with PHP name resolution, so aliases and fully qualified references cannot hide a dependency.
The PHP plugin has no dependency on its Vue renderer or a transport.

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
| `stage(StageDefinition $stage)` | a pipeline stage (see [Operation pipelines](/advanced/pipelines)) |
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

### Extend an existing operation

The badge example contributes `badge.reject-empty` to `message.send` in `Phase::Validate`, with
`->after('core.validate-content')`. It sees `MessagePipeData` through `OperationContext::command()`,
rejects whitespace-only titles with `MessageRejectedException('badge_empty')`, and puts a
`ValidatedBadges` fact on the context. Facts are typed and write-once. The definition stores class
names and scalars; the resolved stage may receive dependencies through its constructor.

`badge.record` runs in `Phase::Project` with `Effects::Db`. It reads the public `SentMessage` fact,
resolves the table through `SpaceDefinitions`, and writes only its `badge_awards` table on
`OperationContext::connection()`. Core authorization, transaction, receipts and persistence remain
mandatory. Receipt replay skips the projection and prevents a second award row.

`badge.announce` runs after `core.dispatch-events` in `Phase::AfterCommit`, with `Effects::External`.
It dispatches `BadgeAwarded` to Laravel listeners once per award. Its registered event family is
`acme.badge.awarded`, `EventKind::InProcess`, `EventAudience::Process`, with `webhook: false`.
The declaration sets `owner: 'acme.badge'` and `schema: BadgeAwarded::FAMILY`;
its schema lives at `resources/contracts/events/acme.badge.awarded.json` in the plugin package.
Registering a family describes its contract; it does not enqueue it or send it to clients. This
example has no durable badge event delivery. For durable delivery, implement an explicitly supported
outbox integration. A listener failure after commit cannot roll back the message or award.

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
node whose data lives in a child model instead declares `NodeStorage::ChildState`, a state model,
schema component ID and an `ExtensionHandler`; its restrictions are listed below.

### Routes

`PluginRegistrar::routes()` loads the absolute file path inside the configured chatom API prefix,
base middleware and `chatom.user` middleware. Use controller class names so route caching works.
The example's `GET badges/{id}` uses a message ID, accepts the optional `space` query, authenticates
through `ActorDirectory`, and requires `Authorizer::memberOf()` before returning that message's
awards. Authentication alone does not grant access to channel data. Test an authenticated outsider
as well as the allowed viewer, and resolve every query through the selected space and connection.

### Drivers

```php
$registrar->driver('push', 'acme', AcmePushFactory::class, default: true);
```

A `Chatom\Storage\Contracts\DriverFactory` builds the driver by name. Plugin drivers resolve from the compiled graph; the names of the core built-in drivers (`null`, and `array` for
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

Set `chatom.plugins.disabled` to registered plugin IDs, for example `['acme.badge']`, then rebuild
the definitions cache with `chatom:clear` / `chatom:optimize`. The graph omits their contributions:
nodes, stages, routes and schema components. Remove the frontend factory in the corresponding
application. Existing badge documents remain opaque and show their escaped `fallbackText`;
disabling does not delete messages or award rows. A disabled required dependency refuses graph
compilation instead of leaving a partially installed dependent plugin. Re-enable the same plugin
before running component maintenance. `chatom:schema:uninstall` is a separate destructive operation;
see [Schema](/advanced/schema#removing-a-component).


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

## First-party companions

All eight first-party companions register through `Plugins::add()`: attachments, voice-message, poll, forum, webhooks, broadcasting, presence and search. Drivers use `DriverFactory` class names; each companion declares its routes and commands through the registrar. Tests can add stages with `Chatom\Testkit\PipelineTesting::stage($app, $stage)`.
The test helper is development-only; external packages use the registrar for their declarations.

## Frontend

Install renderer factories in each application. The headless `ChatomPlugin<C>` declaration contains a plugin id,
node slugs/versions and framework components; it has no framework dependency or shared mutable registry.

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

Core supplies only the `chatom.link-card` renderer. Install the attachments factory to render `chatom.image`;
its renderer and CSS now belong to `@axiomasoft/chatom-attachments`. Unknown slugs render `fallbackText` with
`data-node-type="extension"`. A server entry with `status: "unknown"` always takes that fallback, even when a
renderer for its slug is installed. Both walkers escape text, reject unsafe link protocols and stop at depth 64.

## Testing your plugin

Install `axiomasoft/chatom-testkit` as a dev dependency. Its six abstract PHP contract suites extend
`Chatom\Testkit\PackageTestCase` and run directly under PHPUnit or Pest. Supply providers through
`chatomProviders()`; the testkit does not install feature packages for you. Its marked classes are SemVer
surfaces; see the [testkit rules](/reference/semver-policy#testkit).

```php
use Acme\ChatomBadge\BadgePlugin;
use Acme\ChatomBadge\BadgeServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class BadgePluginContractTest extends PluginContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BadgeServiceProvider::class];
    }

    protected function plugin(): string
    {
        return BadgePlugin::class;
    }
}
```

The plugin suite runs the production graph compiler, enforces its namespace rules and core SPI exemptions,
executes `config:cache` plus `chatom:optimize`, and reloads the definitions cache. It also migrates and rolls
back two independent prefixed spaces with bigint and UUIDv7 IDs. Override `schemaSpaceId()` if the plugin
belongs to a space other than `default`; forum uses `forum`. PostgreSQL/MySQL require zero schema doctor
findings. SQLite checks structure and rollback, while full column/index/FK definitions and the distinction
between an integer primary key and an identity need a catalog-backed database run. The suite cleans up its
own temporary cache and schema spaces, including on assertion failure.

`NodeContractTestCase` needs `definition()`, nonempty `validPayloads()` (`[data]`) and
`invalidPayloads()` (`[data, exact rejection reason]`). A version above 1 also needs `upgradeCases()`
(`[$fromVersion, $oldData, $expectedCurrentData]`) covering every past version. It checks lossless codec
round trips with `new` rather than container resolution, validation, upgrades, and preservation of opaque
nodes when the plugin is disabled, including refusal to edit their contents.

| Suite | Consumer hooks | Contract |
| --- | --- | --- |
| `StageContractTestCase` | `stage()`, `context()`, `expectedFact()` | Serializable definition; resolved stage produces the expected context fact |
| `HandlerContractTestCase` | `prepareAction()`, `performAction($key, $authorized)`, `effects()` | Repeated action key returns the same result without more effects; denied action returns 403 without effects |
| `OperationContractTestCase` | `prepareOperation()`, `performUnauthorizedOperation()`, `effects()` | Denied operation returns 403 without effects |
| `ProjectionContractTestCase` | `prepareProjection()`, `viewers()`, `projection($viewer)`, `expectedProjection($viewer)` | Two viewers with different private states see only their own expected state |

Use a real action/operation boundary and include receipts, outbox rows and external spy calls in `effects()`.
For database fixtures, use an isolated test database and `RefreshDatabase`. The first-party contract tests
in `packages/*/tests/Contract` show concrete providers, payloads, poll actions and viewer projections.
`tests/Feature/Testkit/ContractSensitivityTest.php` runs intentionally broken fixtures in separate Pest
processes and checks exit 1 for all ten audit categories; setup errors cannot count as detection.

For JavaScript, install `@axiomasoft/chatom-testkit` and the chosen framework's test peer:
`@vue/test-utils` for Vue or `@testing-library/react` with `@testing-library/dom` for React.
The harness loads only the selected adapter.

```ts
import { nodeFixtures, nodeVersionMatches, renderNode, type NodesManifest } from "@axiomasoft/chatom-testkit";
import { badge } from "@acme/chatom-badge/vue";
import manifest from "../resources/contracts/nodes.json";

const plugin = badge();
expect(nodeVersionMatches(plugin, manifest as NodesManifest)).toEqual([]);
const fixtures = nodeFixtures("acme.badge");
fixtures.current.attrs.version = 2;
fixtures.current.attrs.data = { title: "Gold" };
const view = await renderNode(plugin, fixtures.current, { framework: "vue" });
try {
  expect(view.element.textContent).toContain("Gold");
} finally {
  view.unmount();
}
```

`nodeFixtures(slug)` returns fresh `current` (v1), `future` and `unknown` wire envelopes; set the current
version and payload for your plugin. `renderNode` returns `{ element, unmount }`, uses the normal content
walker and supplies opaque standing for future/missing node definitions. Pass `nodes` for actual
server upgrade/projection fixtures, and `attachments`, message/channel IDs or a fake `chat` for interaction
checks. Its default chat refuses network calls. `unmount()` is idempotent and releases the harness DOM.

`composer generate:node-manifest` boots all first-party providers and regenerates each owner's
`resources/contracts/nodes.json`. `composer check` runs the generator with `--check`; edit PHP definitions
and regenerate instead of changing manifests by hand. `nodeVersionMatches` reports version differences,
missing declarations in either direction, duplicate JS slugs and mismatched plugin IDs.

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
