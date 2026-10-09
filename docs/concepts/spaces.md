---
title: Spaces
description: A space is an isolated chat inside one application, with its own tables, models, id strategy, feature flags, default channel type and overrides for policies, stages, drivers and settings.
outline: [2, 3]
---

# Spaces

A **space** is the unit of isolation in chatom. One application can host several independent chats (task discussions, a support inbox, order conversations), each with its own tables, models, id strategy, features and behaviour. A space is a small provider class registered in config; chatom resolves its tables, generates its migrations and applies its overrides.

::: tip The two axes
A **space** is the *storage / isolation* axis (where chat data lives and which features exist). A **channel type** is the *behaviour* axis (who may do what inside a channel — see [Members, roles & grants](/concepts/members-and-grants)). They are strictly separate: a space picks a default channel type, but the two are configured independently.
:::

## What a space controls

- **Storage.** A space owns its tables (`tablePrefix('crm_chat')` gives `crm_chat_channels` and so on) and its key strategy (`uuid7`, `ulid` or `bigint`). Sharing another space's tables is an explicit `aliasOf()`.
- **Behaviour.** Feature flags, policies, operation stages, drivers, allowed channel types and settings can be overridden per space. Anything not overridden falls back to the global config.

Every install ships with one space already registered — the built-in **`default`** space — so chatom works out of the box. You add spaces only when you need a second, isolated chat.

## Anatomy of a space

A space is a [`ChatSpaceProvider`](#the-provider) subclass that configures a fluent [`Space`](#the-space-value-object) value object. The provider FQCN goes into `config('chatom.spaces')`; at boot the `SpaceRegistry` resolves each provider into a `Space`, keyed by id.

```php
// app/Chatom/Spaces/CrmTasksChatSpace.php
namespace App\Chatom\Spaces;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class CrmTasksChatSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('crm_tasks')                       // unique registry key
            ->host(\App\Models\Task::class)          // the model this chat embeds into
            ->tablePrefix('crm_chat')                // own tables: crm_chat_channels, ...
            ->idStrategy('ulid')                     // uuid7 | ulid | bigint for this space
            ->channelType('messaging')               // default channel type
            ->models([
                'channel' => \App\Chatom\Models\CrmTasksChannel::class,
                'message' => \App\Chatom\Models\CrmTasksMessage::class,
                // ...one concrete model per entity
            ])
            ->feature('attachments', false);         // off for this space
    }
}
```

```php
// config/chatom.php
'spaces' => [
    App\Chatom\Spaces\CrmTasksChatSpace::class,
],

'default_space' => null, // built-in default space provider
```

The `default_space` is registered **first**, so an explicit space may override the `default` id if it chooses to. Unknown space ids throw `UnknownSpaceException`.

### The provider

`Chatom\Spaces\ChatSpaceProvider` is the base class you extend.

| Method | Purpose |
| --- | --- |
| `space(Space $space): Space` | Required. Configure the space with the builder below. |
| `validate(array $spaces): void` | Optional. Called once while definitions compile, with every compiled space; throw `InvalidConfigurationException` to refuse the set. |
| `fillMessage()`, `presentMessage()`, `booted()` | Declared hooks that chatom does not call in `1.0.0-rc.1`. Do not rely on them; use `Space::stage()` to add behaviour to an operation. |

### The Space value object

`Chatom\Spaces\Space` is a fluent builder. It carries only what a space overrides; every unset value falls back to global `chatom.*` config. Configuration methods return `$this`:

| Method | Sets | Falls back to |
| --- | --- | --- |
| `id(string)` | registry key | — |
| `host(string)` | embedding host model FQCN | `null` |
| `members(string)` / `withoutMembers()` | member model / disable members | app user model / enabled |
| `channelType(string)` | default channel-type key | `messaging` |
| `idStrategy(string)` | `uuid7\|ulid\|bigint` | `config('chatom.ids.default')` |
| `tablePrefix(string)` | own-table prefix | `null` (default space tables; a **second** space must prefix/map or `aliasOf()`) |
| `aliasOf(string)` | explicit alias of another space's storage | `null` (this id is its own boundary) |
| `connection(string)` | named Laravel DB connection for atomic writes | `config('database.default')` |
| `tables(array)` | explicit entity → table map | space prefix; the default space also accepts `chatom.table_names` overrides |
| `models(array)` | entity → model class map; keys `channel`, `member`, `message`, `reaction`, `pin`, `mention` | `chatom.models.*` |
| `policies(array)` | `channel\|message` → policy class | default policies |
| `driver(string,string)` / `drivers(array)` | kind → driver name | `chatom.drivers.*` |
| `channelTypes(array)` | allowed channel-type keys | all registered types |
| `features(array)` / `feature(string,bool)` | feature-flag overrides | per-feature defaults |
| `stage(StageDefinition)` | space-scoped operation stage | none contributed |
| `setting(string,mixed)` / `settings(array)` | ad-hoc space settings | `chatom.*` config |
| `resource(string)` | a class name for your own admin integration; chatom stores it and never reads it | `null` |

The corresponding query methods (`table()`, `model()`, `policyFor()`, `driverOverride()`, `allowedChannelTypes()`, `idStrategyKey()`, `featureEnabled()`, `settingValue()`, `hasOwnTables()`, …) are what the core calls at runtime. You normally never call them directly — the services, repositories, pipeline and migration generator do.

## Table map and the storage axis

Every entity (`channels`, `members`, `messages`, `reactions`, `attachments`, `pins`, `mentions`) resolves to a physical table through `Space::table($base)`, which applies this precedence:

1. **Explicit map** — `tables(['messages' => 'crm_messages'])` wins.
2. **Prefix** — `tablePrefix('crm_chat')` yields `crm_chat_{base}` (e.g. `crm_chat_messages`).
3. **Global default** — `config("chatom.table_names.{$base}")`, i.e. the shared `chatom_*` table.

Every storage owner has a compiled table map. Two owners claiming the same physical table on the same database fail compilation. An explicit `aliasOf()` shares the target storage. Writes, receipts, outbox and companion rows use the space connection and its transaction. Rows derive their storage owner from `chatomSpaceId()`; only outbox emitter metadata and webhook endpoint subscriptions retain a `space` field.

### Dedicated storage, or an explicit alias

Supported isolation is dedicated tables. Sharing one storage namespace is an explicit alias of one boundary:

::: code-group

```php [Dedicated tables]
$space
    ->id('crm_tasks')
    ->tablePrefix('crm_chat')
    ->idStrategy('ulid');
// channels  -> crm_chat_channels
// messages  -> crm_chat_messages
```

```php [Explicit alias]
$space
    ->id('crm_readonly')
    ->aliasOf('default')
    ->channelType('messaging');
// same tables as default; not a second isolated space
```

:::

The `space` string column remains on the default schema for uniformity and for aliases of that boundary. It does not make two non-alias space ids safe on one table set.

::: tip When to use per-space tables (and when not)
**Use the default `chatom_*` tables** only for the `default` space, or for an explicit `aliasOf('default')`.

**Reach for own (prefixed or mapped) tables when:**
- you need a second isolated chat domain;
- the space needs a **different id strategy** (e.g. `bigint` or `ulid` while the default is `uuid7`) — id type is a per-table physical decision;
- you want **independent scaling / retention / indexing**, separate backups, or to drop the whole module by dropping its tables;
- a different **feature set** changes which tables exist (a member-less or attachment-less space);
- compliance or tenancy rules demand physical separation of a module's data.

Own tables cost you one generated migration per space (plus your own follow-up migrations for custom columns). An alias costs nothing extra and is the same boundary as its target.
:::

## Model map and space-aware models

`Space::model($entity)` resolves an entity key to a model class — the space's `models()` map wins, else `config("chatom.models.{$entity}")`.

A space with **own (prefixed) tables must use concrete per-space models**, not the shipped base models. A base model (`Chatom\Channels\Models\Channel`, `Chatom\Messages\Models\Message` and the other shipped base models) resolves its table from the shared config; a queued job, broadcast or Scout rehydration would then point at the wrong table. The fix is a thin concrete subclass that declares which space and entity it is, via the `HasChatomSpace` concern:

```php
// app/Chatom/Models/CrmTasksMessage.php (generated by chatom:make-space)
namespace App\Chatom\Models;

use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Messages\Models\Message;

final class CrmTasksMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm_tasks';
    protected string $chatomEntity = 'messages';
}
```

`HasChatomSpace::getTable()` then resolves to `app(SpaceRegistry)->get('crm_tasks')->table('messages')` (e.g. `crm_chat_messages`), and the key strategy comes from the same space — never a runtime `$table` footgun. Add your custom casts, scopes and accessors here. When `$chatomSpace` is empty the concern is inert and behaviour falls back to the default-space resolution.

## Id strategy (uuid7 / ulid / bigint)

Each space chooses how its primary keys and references are typed, via `idStrategy()` (defaulting to `config('chatom.ids.default')`, normally `uuid7`). The key drives both the migration column types and the model concern:

| Strategy | Key column | References / actors | Eloquent cast | Model concern |
| --- | --- | --- | --- | --- |
| `uuid7` | `uuid` primary | `uuid` (indexed) | `string` | `HasUuids` (Laravel 12/13 emits ordered UUIDv7) |
| `ulid` | `ulid` primary | `ulid` (indexed) | `string` | `HasUlids` |
| `bigint` | `id` auto-increment | `foreignId` (unsigned bigint) | `integer` | — (none) |

The strategy is the closed `IdStrategy` enum (`uuid7`, `ulid`, `bigint`). Choose it before the first migration; actor identities use independent type/id pairs.

::: warning Direct (1:1) channels require a uuid key
`Chatom::channels()->openDirect()` derives a deterministic, idempotent channel id from a UUIDv5 hash of the sorted member pair, so it needs a uuid key column. On a space whose id strategy is `bigint` or `ulid`, `openDirect()` throws `DirectChannelsUnsupportedException`. The default space is `uuid7`, so direct channels work there out of the box.
:::

## Feature flags

`feature('attachments', false)` or `features([...])` overrides a flag for the space. Defaults:

| Feature | Default |
| --- | --- |
| `members` | on (off with `withoutMembers()`) |
| `reactions`, `pins`, `reads`, `extra_data` | on |
| `threads`, `mixed_members` | off |
| plugin capabilities such as `attachments` | decided by the plugin |

Flags change behaviour only. Every installed component creates its complete tables whatever the flags say, so changing a flag never changes the schema.

## Default channel type

`channelType()` sets the type used when a channel in this space is created without one (`messaging` unless changed). See [Members, roles and grants](/concepts/members-and-grants) for what a type controls.

## Per-space overrides

Beyond storage, a space can override almost every behavioural seam. Each override follows the same **space-override ?? global** rule: set it on the space, or inherit the configured default. All of the following are read by real consumers:

### Policy override

`policies(['channel' => CrmChannelPolicy::class, 'message' => CrmMessagePolicy::class])` swaps the authorization policy for that space's channels and/or messages — custom logic layered on top of the channel-type grants. The override class **must extend** the matching default policy (`ChannelPolicy` / `MessagePolicy`) or `SpacePolicyResolver` throws an `InvalidArgumentException` at resolve time rather than failing later. The model's `chatomSpaceId()` selects the storage owner's policy.

```php
$space->policies([
    'message' => \App\Chatom\Policies\CrmMessagePolicy::class,
]);
```

### Operation stages

`Space::stage(StageDefinition)` contributes a stage scoped to the space. Core stages cannot be removed or reordered. Specify the operation, phase, handler and optional core anchors. `php artisan chatom:pipelines` prints the compiled graph.

### Driver overrides

`driver($kind, $name)` / `drivers([...])` point a space at a different infrastructure driver (`broadcast`, `push`, `search`, `storage`) instead of the configured default. Wired today:

| Kind | Consumed by | Effect |
| --- | --- | --- |
| `broadcast` | broadcasting package `AfterCommit` stages | this space fans out over the named broadcast driver |
| `push` | `core.notify-offline` stage | offline notifications use the named push driver |
| `storage` | `AttachmentService` | attachments are stored via the named storage driver (paths are namespaced per space) |
| `search` | `SearchService` | read where a search driver is configured; inert with the Null search driver |

See the [Drivers reference](/reference/drivers) for the driver contracts and bundled implementations.

```php
$space->drivers([
    'broadcast' => 'redis',
    'push' => 'null',
]);
```

### Settings override

`setting($key, $value)` / `settings([...])` carry ad-hoc per-space values. `Space::settingValue($key, $default)` resolves a space value first, then `config("chatom.{$key}")`, then the default. Example: `EnforceRateLimit` reads `settingValue('slow_mode')` to override the channel type's slow-mode seconds for a space.

```php
$space->setting('slow_mode', 10); // 10s slow-mode for this space
```

### Channel-type scope

`channelTypes(['support', 'broadcast'])` restricts which channel types this space may create; `ChannelService::create()` rejects any other type for that space (`InvalidChannelTypeException`). Unset (`null`) allows every registered type. The internal `direct` type is exempt; `openDirect()` is its own call.

## Scaffolding a space: the full flow

Three commands and one config edit take you from nothing to live per-space tables.

### 1. Generate the provider and models

```bash
php artisan chatom:make-space crm_tasks \
  --host="App\Models\Task" \
  --prefix=crm_chat \
  --id=ulid
```

| Option | Effect |
| --- | --- |
| `name` (arg) | space id, snake/kebab-cased (e.g. `crm_tasks`) |
| `--host=MODEL` | host model the chat embeds into → `->host(...)` |
| `--prefix=PREFIX` | table prefix (defaults to `<name>_chat`) |
| `--no-members` | member-less space — skips the members model and the members table |
| `--id=STRATEGY` | `uuid7\|ulid\|bigint` (defaults to `chatom.ids.default`) |
| `--force` | overwrite existing files |

This writes a `…ChatSpace` provider to `app/Chatom/Spaces/` and a concrete model per entity to `app/Chatom/Models/` (each using `HasChatomSpace`). It deliberately does **not** touch config or generate migrations — those are explicit next steps it prints. It generates a model for channels, members, messages, reactions, pins and mentions; `--no-members` skips the member model. Check the [model map keys](/guides/add-a-space#steps) before the first write.

### 2. Register the provider

Add the printed FQCN to `config/chatom.php`:

```php
'spaces' => [
    App\Chatom\Spaces\CrmTasksChatSpace::class,
],
```

### 3. Edit the provider

Tune feature flags, the table and model maps, the id strategy and the policy, driver and setting overrides. This is your file; chatom never regenerates it.

### 4. Sync the per-space migrations

```sh
php artisan chatom:schema:sync --space=crm_tasks
```

The command writes one thin migration per component step into `database/migrations/chatom` (or `chatom.migrations.path`). Existing files are never overwritten. Each file identifies its space, component and immutable step. The Laravel migrations journal records execution. A non-default storage owner requires a table prefix; an alias shares its owner's schema and creates no tables.

### 5. Run migrations and add your custom columns

```bash
php artisan migrate
```

::: tip Custom columns live in your own follow-up migrations — not the space definition
Schema components create their package-owned baseline tables. Custom domain columns (e.g. a `task_id` on messages, a `priority` on channels) are deliberately **your** job: add them in your own follow-up migration against the space's tables, and surface them on your per-space models (casts and accessors). The generated migration stays canonical and drift-free; schema **evolution** is a separate concern handled by versioned delta migrations, never by regenerating the space file.
:::

```php
// database/migrations/2026_06_30_000000_add_task_id_to_crm_chat_messages.php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_chat_messages', function (Blueprint $table): void {
            $table->ulid('task_id')->nullable()->index();
        });
    }
};
```

## Using a space at runtime

Application API commands accept a `?SpaceId` (defaulting to the default space). Pass it to route the operation through that space's tables, models, policy, drivers and pipeline:

```php
use Chatom\Channels\Data\CreateChannel;
use Chatom\Messages\Data\SendMessage;
use Chatom\Spaces\Data\SpaceId;

$space = SpaceId::from('crm_tasks');
$channel = Chatom::channels()->create(new CreateChannel(
    type: 'messaging',
    createdBy: $userRef,
    space: $space,
    name: 'Task #4711',
));

Chatom::messages()->send(SendMessage::text($channel->id, $userRef, 'On it.', $space));
```

Resolve a public space view when you need its stable id, features or channel types:

```php
$space = Chatom::spaces()->find(new FindSpace(SpaceId::from('crm_tasks')));
$space->features;
$space->channelTypes;
Chatom::spaces()->all(); // list<SpaceView>
```

## The default space

`Chatom\Spaces\Internal\DefaultSpaceProvider` is shipped and registered on every install:

```php
final class DefaultSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('default')
            ->channelType('messaging');
    }
}
```

It uses the shared `chatom_*` tables (no prefix), the application's user model as members, the global `uuid7` id strategy and every feature on — so the core works out of the box. You only add spaces when you need a second, isolated chat. Swap the default itself via `config('chatom.default_space')`.

## See also

- [Channels & messages](/concepts/channels-and-messages) — the entities a space stores.
- [Members, roles & grants](/concepts/members-and-grants) — the channel-type behaviour axis.
- [Drivers reference](/reference/drivers) — the broadcast/storage/search/push contracts a space can override.
- [Events & console commands](/reference/events-and-commands) — `chatom:make-space` and `chatom:schema:sync` in the command reference.
