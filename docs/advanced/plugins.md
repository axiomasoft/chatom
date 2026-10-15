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
| Store your own data per space | A schema component | `schema()` |
| Change what happens when a message is sent, edited or reacted to | A pipeline stage | `stage()` |
| Add a write that chatom does not have | An operation, with its own stages | `operation()` |
| Announce something to listeners | An event family | `eventFamily()` |
| Add an HTTP endpoint | A routes file | `routes()` |
| Add settings | A config section | `config()` |
| Plug in a storage, push, search, presence or broadcast backend | A driver factory | `driver()` |
| Add a bot | An agent definition | `agent()` |
| Add operator tooling | Commands, a health check, a pruner, a rebuilder | `commands()`, `healthCheck()`, `pruner()`, `rebuilder()` |

Five rules hold for every plugin:

- **Declarations only.** `manifest()` and `register()` are pure: no I/O, no container lookups, no closures. Every argument is a class name, a scalar or a readonly value object, so the graph survives the cache round trip.
- **One direction.** A plugin depends on core. Core never depends on a plugin. A plugin does not write to a table another package owns.
- **Public surface only.** Import `#[Api]` and `#[Spi]` types, never `Chatom\…\Internal\…`. The architecture gate scans the example's source with PHP name resolution, so aliases and fully qualified names cannot hide a dependency.
- **Reserved ids.** Ids starting with `chatom.`, `core` or `legacy.` belong to classes in the `Chatom\` namespace.
- **Disabling is safe.** A disabled plugin contributes nothing, and the data it wrote stays. See [Disabling plugins](#disabling-plugins).

## Walkthrough: the acme-badge plugin

[`examples/acme-badge`](https://github.com/axiomasoft/chatom/tree/main/examples/acme-badge) is an unpublished package outside the first-party set. Its Composer name is `acme/chatom-badge`, its namespace `Acme\ChatomBadge\` and its npm name `@acme/chatom-badge`. It adds an inline badge node, a v1→v2 upgrade, a table of awards, validation and projection stages, an in-process event, a protected read route and a Vue renderer. It depends on core and testkit, and is never part of `chatom-full`.

Every step below names the real file and quotes the part that matters. Read the files in the checkout beside this page.

### Step 0 — Run it first

```bash
cd examples/acme-badge
COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install
composer test
cd ../..
pnpm install
pnpm --filter @acme/chatom-badge test
```

The PHP suites pass and the renderer tests pass before you change anything. The consumer row `CONSUMER_ROW_ID=cell-php84-l13-sqlite-acme-badge bash scripts/test-consumer-install.sh` goes further: it creates a disposable Laravel 13 application, installs core and the example through Composer path repositories with `options.symlink: false`, checks discovery and optimize/clear, synchronizes and migrates the external schema, sends and replays a v1 badge through a frozen v1 fixture, then restores the v2 plugin in a new PHP process. It proves lazy read upgrades, eager `chatom:nodes:upgrade`, the authorized and denied route, and that opaque data survives a disable.

### Step 1 — The package: `composer.json`

```json
{
    "name": "acme/chatom-badge",
    "require": { "php": "^8.4", "axiomasoft/chatom": "^1.0@RC" },
    "require-dev": { "axiomasoft/chatom-testkit": "1.0.0-rc.1" },
    "autoload": { "psr-4": { "Acme\\ChatomBadge\\": "src/" } },
    "extra": { "laravel": { "providers": ["Acme\\ChatomBadge\\BadgeServiceProvider"] } }
}
```

Declare `axiomasoft/chatom` in `require`, `axiomasoft/chatom-testkit` in `require-dev`, your PSR-4 namespace in `autoload` and your provider in `extra.laravel.providers`. Composer package versions and dependencies are SemVer surfaces. The example's local path repositories belong to development; an application that installs an unpublished plugin needs the same repository configuration in its own `composer.json`.

### Step 2 — The provider: `src/BadgeServiceProvider.php`

```php
final class BadgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, BadgePlugin::class);
    }
}
```

The provider does one thing: it hands the plugin class to `Chatom\Plugins\Plugins`. Registration must happen in `register()`, before the definitions are resolved, and `Plugins::add()` is idempotent per class.

### Step 3 — The plugin and its manifest: `src/BadgePlugin.php`

```php
final class BadgePlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.badge', resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->node(self::node())
            ->schema(BadgeSchemaComponent::class)
            ->stage(self::validationStage())
            ->stage(StageDefinition::make('badge.record')->for('message.send')->in(Phase::Project)
                ->effects(Effects::Db)->handledBy(RecordBadges::class))
            ->stage(StageDefinition::make('badge.announce')->for('message.send')->in(Phase::AfterCommit)
                ->after('core.dispatch-events')->effects(Effects::External)->handledBy(AnnounceBadges::class))
            ->eventFamily(/* … */)
            ->routes(__DIR__.'/../routes/api.php');
    }
}
```

The manifest carries the plugin id and the directory of the plugin's resources, and no version: Composer is the version authority. Resources are found through `resourceRoot`, never through the Composer package name, so a package can move without breaking its contracts. The id is dot-separated lowercase kebab-case. `register()` lists every contribution; the rest of the steps explain them in the order they appear.

### Step 4 — The node and its codec: `src/BadgePlugin.php`, `src/Nodes/`

```php
public static function node(): NodeDefinition
{
    return NodeDefinition::make('acme.badge')->kind(NodeKind::Inline)
        ->version(2)->codec(BadgeCodec::class)->upgraders(V1ToV2::class);
}
```

The node is inline (`NodeKind::Inline`) and its payload stays in the message document (`NodeStorage::Inline`, the default). `src/Nodes/BadgePayload.php` is the typed payload; `src/Nodes/BadgeCodec.php` decodes and encodes it and throws `NodePayloadException` for anything it does not accept:

```php
public function decode(array $data): BadgePayload
{
    if (array_keys($data) !== ['title'] || ! is_string($data['title']) || mb_strlen($data['title']) > 80) {
        throw new NodePayloadException(reason: 'badge_payload_invalid', path: 'title');
    }

    return BadgePayload::fromArray($data);
}
```

`BadgePayload::rules()` returns the Laravel validation rules of the node's `data` (`['title' => ['present', 'string', 'max:80']]`). A codec is created with `new`, so it takes no constructor arguments and has no container.

### Step 5 — Version the node: `src/Nodes/V1ToV2.php`

Version 1 of the node stored `label`; version 2 stores `title`. The upgrader maps one to the other:

```php
final class V1ToV2 implements NodeUpgrader
{
    public function from(): int
    {
        return 1;
    }

    public function upgrade(array $data): array
    {
        if (array_keys($data) !== ['label'] || ! is_string($data['label'])) {
            throw new NodePayloadException(reason: 'badge_payload_invalid', path: 'label');
        }

        return ['title' => $data['label']];
    }
}
```

Old data is upgraded lazily when it is read or edited, and eagerly by `chatom:nodes:upgrade`, so an upgrader must be pure and deterministic. The upgrade chain must cover every past version exactly once (`NODE_UPGRADE_CHAIN`). The whole version policy is in [Nodes](#nodes).

### Step 6 — The schema: `src/Schema/`

The plugin stores one row per award. `src/Schema/BadgeSchemaComponent.php` names the component, its logical table and its dependency on core; `src/Schema/Steps/V1_CreateBadgeAwards.php` creates the table:

```php
public function steps(): array
{
    return ['2026_10_02_000001_create_badge_awards' => V1_CreateBadgeAwards::class];
}

public function dependsOn(): array
{
    return ['core'];
}
```

```php
$schema->create('badge_awards', static function (Blueprint $table) use ($schema): void {
    $schema->reference($table, 'message_id');
    $table->string('instance_id', 64);
    $table->string('title', 80);
    $schema->time($table, 'awarded_at', nullable: false);
    $table->primary(['message_id', 'instance_id']);
    $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
});
```

`SpaceSchema` helpers follow the space's id strategy, so the plugin never assumes that a message id is a UUID. The foreign key reads core's `messages` table; the plugin never writes a core table. Released steps are immutable: to change the schema, append a new step. Every space gets its own award table.

```bash
php artisan chatom:schema:sync
php artisan migrate
php artisan chatom:schema:doctor
```

### Step 7 — Stages on `message.send`

A stage is a small class run by the operation pipeline. The example adds three, in three phases. Inspect the result with `php artisan chatom:pipelines message.send`.

`badge.reject-empty` (`src/Stages/RejectEmptyBadge.php`) runs in `Phase::Validate`, after `core.validate-content`. It reads the document, upgrades a v1 node on the fly, rejects a blank title and puts a typed fact on the context. The reason is the plugin's own string-backed enum implementing `RejectionReason`; its code starts with the plugin id (`acme.badge.empty`), and a code without the prefix of an enabled plugin, or one equal to a core `RejectionCode`, is a pipeline violation instead of a rejection:

```php
if (trim($title) === '') {
    throw new MessageRejectedException(reason: BadgeRejection::Empty); // 'acme.badge.empty'
}
$titles[$attrs['instanceId']] = $title;
// …
$context->put(new ValidatedBadges($titles));
```

`badge.record` (`src/Stages/RecordBadges.php`) runs in `Phase::Project` with `Effects::Db`, inside the transaction. It resolves the table through `SpaceDefinitions` and writes on the operation's connection:

```php
$space = $this->spaces->get($context->space());
$message = $context->get(SentMessage::class)->message;
foreach ($context->get(ValidatedBadges::class)->titles as $instance => $title) {
    $this->database->connection($context->connection())->table($space->table('badge_awards'))->insert([
        'message_id' => $message->getKey(), 'instance_id' => $instance,
        'title' => $title, 'awarded_at' => $message->getAttribute('created_at'),
    ]);
}
```

`badge.announce` (`src/Stages/AnnounceBadges.php`) runs in `Phase::AfterCommit` with `Effects::External`, after `core.dispatch-events`. It dispatches a Laravel event once per award. A failure here cannot roll back the message or the award, which are already committed.

Facts on the context are typed and write-once. A stage definition stores class names and scalars; the resolved stage may receive dependencies through its constructor. Authorization, the transaction, receipts and persistence stay in core and cannot be removed. A receipt replay skips the projection, so a retried send never writes a second award.

### Step 8 — The event family: `src/BadgePlugin.php`, `src/Events/BadgeAwarded.php`

```php
->eventFamily(new EventFamily(
    family: BadgeAwarded::FAMILY, wireKey: BadgeAwarded::FAMILY,
    kind: EventKind::InProcess, audience: EventAudience::Process,
    schema: BadgeAwarded::FAMILY,
    revisionScope: 'message', recovery: 'none', owner: 'acme.badge',
))
```

The family is `acme.badge.awarded`, an in-process event: its audience is `Process`, so it is neither sent to clients nor offered to webhook endpoints (only a `Shared` family is). Its schema is `resources/contracts/events/acme.badge.awarded.json`. Registering a family describes its contract; it does not enqueue the event or send it to clients. The example has no durable delivery for badge events. If you need it, implement an explicitly supported outbox integration.

### Step 9 — The route: `routes/api.php`, `src/Http/BadgeController.php`

```php
Route::get('badges/{id}', BadgeController::class)->name('badges.show');
```

`PluginRegistrar::routes()` loads the file inside the configured chatom API prefix with the base middleware and `chatom.user`. The controller authenticates through `ActorDirectory` and then checks membership of the message's channel before it returns the awards:

```php
$actor = $this->actors->authenticate($request);
abort_if($actor === null, 401);
// …
abort_if($this->authorizer->memberOf($message->channel, $actor, $definition->spaceId()) === null, 403);
```

Authentication alone does not grant access to channel data, so the example tests an authenticated outsider as well as the allowed viewer. Every query goes through the selected space and its connection.

### Step 10 — The client: `js/`

The JavaScript side is a factory that declares the node, and a renderer:

```ts
export function badge(): ChatomPlugin<Component> {
  return { ...declaration(), renderers: { "acme.badge": BadgeRenderer } };
}
```

`js/index.ts` holds the headless declaration (`id`, node slugs and versions, no framework). `js/vue/index.ts` adds the Vue component `js/vue/BadgeRenderer.vue`. An application installs it with `createChatom({ chat, plugins: [badge()] })`; see [Frontend](#frontend). `resources/contracts/nodes.json` records the node version that the PHP definition and the JavaScript declaration must agree on, and a test compares the two.

### Step 11 — Test it

The tests extend the public contract suites of the testkit: `BadgePluginTest`, `BadgeNodeTest`, `BadgeStageTest` and `BadgeOperationTest` in `examples/acme-badge/tests/`, and `js/badge.test.ts` for the renderer. [Testing plugins](/advanced/testing-plugins) explains each suite and what it proves.

### Step 12 — Check the installed result

```bash
php artisan chatom:pipelines message.send   # the three badge stages are listed
php artisan chatom:schema:status            # the acme_badge component is applied
php artisan chatom:doctor                   # no structural findings
```

To switch the plugin off, add `acme.badge` to `chatom.plugins.disabled` ([Disabling plugins](#disabling-plugins)).

### Make it your own

Replace the names, keep the structure: a Composer package, a provider that calls `Plugins::add()`, a plugin class, and one directory per kind of contribution. Publish compiled JavaScript and declaration files with explicit exports when you turn the private workspace package into a distributable one; its exports here point at source.

## Reference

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
            resourceRoot: dirname(__DIR__).'/resources',   // absolute; contracts live in <resourceRoot>/contracts; null = none
            databases: [],           // 'pgsql', 'mysql', 'sqlite'; empty = all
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
| `config(string ...$sections)` | `ConfigSection` classes; their settings are bound to the compiled definitions |
| `schema(string $component)` | a `SchemaComponent`, built with the compiled sections |
| `stage(StageDefinition $stage)` | a pipeline stage (see [Operation pipelines](/advanced/pipelines)) |
| `operation(OperationDefinition $operation)` | a plugin operation (below) |
| `channelType(string $key, ChannelTypeDefinition $type)` | a channel type; `chatom.channel_types.<key>` and core presets win |
| `space(string $provider)` | a `ChatSpaceProvider` |
| `capability(CapabilityDefinition $capability)` | a capability id, its evaluator and its default for spaces that do not set the feature |
| `driver(DriverKind $kind, string $name, string $factory, bool $default = false)` | a `DriverFactory` for a `DriverKind`: `Storage`, `Push`, `Search`, `Presence` or `Broadcast` |
| `agent(AgentDefinition $agent)` | a bot: an actor type, its handler and its trigger policy (see [Building a bot](/advanced/agents)) |
| `routes(string $file)` | an absolute routes file, loaded inside the chatom API route group |
| `commands(string ...$commands)` | console commands |
| `rebuilder(string $rebuilder)` | a `ProjectionRebuilder` for `chatom:repair` |
| `healthCheck(string $check)` | a `HealthCheck` slice of `chatom:doctor` |
| `pruner(string $pruner)` | a `RetentionPruner` for `chatom:prune` |
| `purgeMember(string $member)` | a `MessagePurgeMember` taking part in message purge |
| `outboxConsumer(string $consumer)` | an `OutboxConsumer` |
| `messageContributor(string $contributor)` | a `MessageContributor` (send rules, payloads, `hydrate()` of the view fields of a page) |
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

The operation id starts with the last segment of the plugin id (`acme.badge` → `badge.`). Core wraps the operation in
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

`badge.record` runs in `Phase::Project` with `Effects::Db`. It reads the public `SentMessage` fact,
resolves the table through `SpaceDefinitions`, and writes only its `badge_awards` table on
`OperationContext::connection()`. Core authorization, transaction, receipts and persistence remain
mandatory. Receipt replay skips the projection and prevents a second award row.

`badge.announce` runs after `core.dispatch-events` in `Phase::AfterCommit`, with `Effects::External`.
It dispatches `BadgeAwarded` to Laravel listeners once per award. Its registered event family is
`acme.badge.awarded`, `EventKind::InProcess`, `EventAudience::Process`.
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

`axiomasoft/chatom-attachments` is a plugin like any other. Its provider asks `Plugins::module()` whether `chatom.modules` lists it, merges its config, loads its migrations and
publishes the config only then; every other contribution is declared by the plugin:

```php
final class AttachmentsPlugin implements Plugin
{
    public const string ID = 'chatom.attachments';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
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
            ->driver(DriverKind::Storage, 'flysystem', FlysystemDriverFactory::class, default: true)
            ->routes(__DIR__.'/../routes/api.php')
            ->commands(SweepAttachmentsCommand::class);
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


## Enabling modules

The first-party feature packages attachments, voice-message, poll, forum and webhooks are *modules*: installing the
package does not run it. A module runs only when its plugin id is listed in `chatom.modules` (default `[]`):

```php
// config/chatom.php
'modules' => ['chatom.attachments', 'chatom.poll'],
```

The provider of an unlisted module registers and boots nothing: no config root, binding, route, command, listener,
migration path or publish. Its tables and rows stay. Run `config:cache` and `route:cache` again after a change: a cached
route file keeps the old set until it is rebuilt. An id that no installed module offers fails the compile with
`MODULE_UNKNOWN`; an id that is also in `chatom.plugins.disabled` fails with `MODULE_DISABLED_CONFLICT`.
`chatom:schema:status` shows the steps of an installed module that is not enabled as `installed-inactive`; enabling it
again finds the tables and repeats no step. A module provider written by a third party follows the same rules:

```php
public function register(): void
{
    $this->active = Plugins::module($this->app, AcmeBadgePlugin::class);

    if (! $this->active) {
        return;
    }
    // everything else the provider registers
}

public function boot(): void
{
    if (! $this->active) {
        return;
    }
}
```

Declare no `$bindings` or `$singletons` property on such a provider: Laravel reads them even when `register()` returns early.
A plugin registered with `Plugins::add()` needs none of this and is switched off with `chatom.plugins.disabled`.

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
| `MODULE_UNKNOWN` | `chatom.modules` names an id no installed module offers |
| `MODULE_DISABLED_CONFLICT` | an id is in both `chatom.modules` and `chatom.plugins.disabled` |
| `PLUGIN_DATABASE` | a space connection driver is outside the plugin's databases |
| `PLUGIN_DUPLICATE_CONTRIBUTION` | one key from two plugins (stage, operation, channel type, capability, driver, default driver, schema component, config section, event family, space entity, command, node) |
| `PLUGIN_FOREIGN_NAMESPACE` | a contributed class outside the plugin namespace root and not core SPI |
| `PLUGIN_FOREIGN_OPERATION` | an operation id outside the plugin's segment |
| `PLUGIN_INVALID_CONTRIBUTION` | a contribution of the wrong type, or a node with a malformed slug, a version below 1 or an unusable codec |
| `NODE_UPGRADE_CHAIN` | a node's upgraders do not cover exactly 1 … version-1, one step each in order, or one is not an instantiable `NodeUpgrader` |
| `NODE_CHILD_STATE` | `ChildState` without a state model or the id of a schema component of the same plugin, `ChildState` above version 1 or with upgraders, or another storage that declares a model or component |
| `NODE_HANDLER` | a node handler that is not an `ExtensionHandler` |

## First-party companions

Five first-party modules register through `Plugins::module()` and run only when `chatom.modules` lists them: attachments, voice-message, poll, forum and webhooks. Broadcasting, presence and search register through `Plugins::add()`. Drivers use `DriverFactory` class names; each companion declares its routes and commands through the registrar. Tests can add stages with `Chatom\Testkit\PipelineTesting::stage($app, $stage)`.
The test helper is development-only; external packages use the registrar for their declarations.

## Frontend

Install renderer factories in each application. The headless `ChatomPlugin<C>` declaration contains a plugin id,
node slugs/versions and framework components; it has no framework dependency or shared mutable registry.

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { badge } from "@acme/chatom-badge/vue";
import { attachments } from "@axiomasoft/chatom/attachments/vue";
import { poll } from "@axiomasoft/chatom/poll/vue";
import { voiceMessage } from "@axiomasoft/chatom/voice-message/vue";
import { forum } from "@axiomasoft/chatom/forum/vue";
import "@axiomasoft/chatom/vue/style.css";
import "@axiomasoft/chatom/attachments/vue/style.css";
import "@axiomasoft/chatom/poll/vue/style.css";
import "@axiomasoft/chatom/voice-message/vue/style.css";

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
import { attachments } from "@axiomasoft/chatom/attachments/react";
import { poll } from "@axiomasoft/chatom/poll/react";
import { voiceMessage } from "@axiomasoft/chatom/voice-message/react";
import "@axiomasoft/chatom/attachments/react/style.css";
import "@axiomasoft/chatom/poll/react/style.css";
import "@axiomasoft/chatom/voice-message/react/style.css";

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
`@axiomasoft/chatom/attachments/vue`; the headless upload client is `createAttachmentsClient` from
`@axiomasoft/chatom/attachments`. The `<chatom-widget>` imports no module: list the factories you want in its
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
