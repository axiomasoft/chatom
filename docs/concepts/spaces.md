---
title: Spaces (embeddable modules)
description: A space is a self-contained, embeddable chat module — its own table map, model map, id strategy, feature flags, channel type and per-space overrides for policy, pipeline, drivers, settings and channel-type scope. The differentiator that lets one app host many independent chats.
outline: [2, 3]
---

# Spaces (embeddable modules)

A **space** is the unit of embedding and isolation in chatom: one app can host many independent chats — a CRM task discussion, a support inbox, a community feed — each with its own tables, models, id strategy, feature set and behaviour, without forking the package. A space is defined entirely as a small provider class you register in config; chatom does the rest (table resolution, migration generation, space-aware models, policy/driver/pipeline overrides).

::: tip The two axes
A **space** is the *storage / isolation* axis (where chat data lives and which features exist). A **channel type** is the *behaviour* axis (who may do what inside a channel — see [Members, roles & grants](./members-and-grants)). They are strictly separate: a space picks a default channel type, but the two are configured independently.
:::

## Why spaces are the differentiator

Most chat packages give you one chat. chatom gives you a **registry of spaces**, each one a fully isolated chat domain that shares the same tested core. That means:

- **Embed many chats in one app** — each module's messages, members and channels live apart in dedicated tables, so they scale and reason about independently.
- **Per-space storage** — a space opts into its own prefixed or mapped tables (`crm_chat_*`) with its own `uuid7 | ulid | bigint` key strategy. Sharing the default `chatom_*` tables is an explicit `aliasOf('default')`, not implied isolation.
- **Per-space behaviour** — feature flags, the authorization policy, the full send pipeline, infrastructure drivers, channel-type scope and ad-hoc settings can all be overridden, falling back to global config for everything you don't touch.
- **No core patching** — every override is declarative data on a `Space` value object; the core reads it.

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
                'channels' => \App\Chatom\Models\CrmTasksChannel::class,
                'messages' => \App\Chatom\Models\CrmTasksMessage::class,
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

'default_space' => Chatom\Spaces\DefaultChatSpace::class,
```

The `default_space` is registered **first**, so an explicit space may override the `default` id if it chooses to. Unknown space ids throw `UnknownSpaceException`.

### The provider

`Chatom\Spaces\ChatSpaceProvider` is the base class you extend. One method is required; four hooks are optional.

| Method | Required | Purpose |
| --- | --- | --- |
| `space(Space $space): Space` | yes | Configure the fluent space (set its id and overrides). |
| `resolve(): Space` | — | Builds the space from a fresh builder (called by the registry). |
| `fillMessage(SendMessageData $data): array` | no (hook) | Extra attributes to **persist** on an outgoing message. No-op by default. |
| `presentMessage(Message $message): array` | no (hook) | Extra attributes to **expose** when presenting a message. No-op by default. |
| `pipes(): array` | no (hook) | Extra `MessagePipe` classes to append to the send pipeline. No-op by default. |
| `booted(Space $space): void` | no (hook) | Runs after the space is registered. No-op by default. |

::: warning Hook wiring status
The pipeline customization you configure **on the `Space` itself** — `pipes()` (extra pipes) and `pipeline()` (full replacement) — is fully wired and consumed by `SendMessagePipeline` (see [Per-space overrides](#per-space-overrides)). The matching `presentMessage()` reception point exists in the API layer: `MessageResource::withSpaceExtras()` merges extras under an `extra` key. As of this writing the *provider-level* hooks `fillMessage()`, `presentMessage()`, `provider::pipes()` and `booted()` are declared extension points but are **not yet invoked by the core** — they define the contract a future wiring (and your own consumer code) targets. Prefer the `Space`-level `pipes()`/`pipeline()` methods for pipeline changes that must take effect today.
:::

### The Space value object

`Chatom\Spaces\Space` is a Filament-style fluent **mutable** builder. It carries only what a space overrides; every unset value falls back to global `chatom.*` config. Configuration methods return `$this`:

| Method | Sets | Falls back to |
| --- | --- | --- |
| `id(string)` | registry key | — |
| `host(string)` | embedding host model FQCN | `null` |
| `participants(string)` / `withoutParticipants()` | participant model / disable members | app user model / enabled |
| `channelType(string)` | default channel-type key | `messaging` |
| `idStrategy(string)` | `uuid7\|ulid\|bigint` | `config('chatom.ids.default')` |
| `tablePrefix(string)` | own-table prefix | `null` (default space tables; a **second** space must prefix/map or `aliasOf()`) |
| `aliasOf(string)` | explicit alias of another space's storage | `null` (this id is its own boundary) |
| `connection(string)` | named Laravel DB connection for atomic writes | `config('database.default')` |
| `tables(array)` | explicit entity → table map | prefix, then `chatom.table_names.*` |
| `models(array)` | entity → model class map | `chatom.models.*` |
| `policies(array)` | `channel\|message` → policy class | default policies |
| `driver(string,string)` / `drivers(array)` | kind → driver name | `chatom.drivers.*` |
| `channelTypes(array)` | allowed channel-type keys | all registered types |
| `features(array)` / `feature(string,bool)` | feature-flag overrides | per-feature defaults |
| `pipes(array)` | extra send-pipeline pipes | none appended |
| `pipeline(array)` | full base-pipeline replacement | `chatom.pipeline.send_message` |
| `setting(string,mixed)` / `settings(array)` | ad-hoc space settings | `chatom.*` config |
| `resource(string)` | Filament resource class | `null` |

The corresponding query methods (`table()`, `model()`, `policyFor()`, `driverOverride()`, `allowedChannelTypes()`, `idStrategyKey()`, `featureEnabled()`, `settingValue()`, `hasOwnTables()`, …) are what the core calls at runtime. You normally never call them directly — the services, repositories, pipeline and migration generator do.

## Table map and the storage axis

Every entity (`channels`, `members`, `messages`, `reactions`, `attachments`, `pins`, `mentions`) resolves to a physical table through `Space::table($base)`, which applies this precedence:

1. **Explicit map** — `tables(['messages' => 'crm_messages'])` wins.
2. **Prefix** — `tablePrefix('crm_chat')` yields `crm_chat_{base}` (e.g. `crm_chat_messages`).
3. **Global default** — `config("chatom.table_names.{$base}")`, i.e. the shared `chatom_*` table.

A space is considered to **own its tables** (`hasOwnTables()` is true) when it has a prefix or an explicit table map. The built-in `default` space uses the shipped `chatom_*` names. A **second** space id that resolves to those same tables **on the same connection** without `aliasOf('default')` fails at compile (`SharedStorageException`, D06). Two spaces may share table *names* across distinct named connections; that is physical isolation, not shared storage. A discriminator column is not isolation. Atomic writes open `DB::connection($space->connectionName())->transaction(...)` — never the implicit default. Global outbox/webhook rows stay on the application connection and are **not** in that atomic claim (P06).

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
- a different **feature set** changes which tables exist (a participant-less or attachment-less space);
- compliance or tenancy rules demand physical separation of a module's data.

Own tables cost you one generated migration per space (plus your own follow-up migrations for custom columns). An alias costs nothing extra and is the same boundary as its target.
:::

## Model map and space-aware models

`Space::model($entity)` resolves an entity key to a model class — the space's `models()` map wins, else `config("chatom.models.{$entity}")`.

A space with **own (prefixed) tables must use concrete per-space models**, not the shipped base models. A base model (`Chatom\Models\*`) resolves its table from the shared config; a queued job, broadcast or Scout rehydration would then point at the wrong table. The fix is a thin concrete subclass that declares which space and entity it is, via the `HasChatomSpace` concern:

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

The map of key → implementation lives in `config('chatom.ids.strategies')` and is resolved by `IdStrategyResolver`; an unknown key fails loudly with the list of available strategies.

::: warning Direct (1:1) channels require a uuid key
`Chatom::channels()->direct()` derives a deterministic, idempotent channel id from a UUIDv5 hash of the sorted participant pair, so it needs a uuid key column. On a space whose id strategy is `bigint` or `ulid`, `direct()` throws `DirectChannelsUnsupportedException`. The default space is `uuid7`, so direct channels work there out of the box.
:::

## Feature flags

`Space::featureEnabled($name)` decides whether an optional capability is on for a space. An explicit override (`feature('attachments', false)` / `features([...])`) always wins; otherwise these defaults apply:

| Feature | Default | Effect when off |
| --- | --- | --- |
| `participants` | enabled (set by `participants()` / `withoutParticipants()`) | no `members` table; a participant-less space |
| `reactions` | on | no `reactions` table |
| `attachments` | on | no `attachments` table |
| `pins` | on | no `pins` table |
| `reads` | on | read-state behaviour gated off |
| `extra_data` | on | no `extra_data` json column on channels/messages |
| `threads` | off | — |
| `mixed_participants` | off | — |

Feature flags are not just behavioural — they shape the schema. `SpaceTablesBuilder` only creates the `members`, `reactions`, `attachments` and `pins` tables when their flag is on (`channels`, `messages` and `mentions` are always present), and only adds the `extra_data` column when `extra_data` is enabled for the space. So toggling a feature off **before** generating the space's migration removes the corresponding tables/columns entirely.

## Channel type and the fill/present hooks

`channelType()` sets the space's **default** channel type (`messaging` unless changed); it selects the behaviour grants applied inside that space's channels. See [Members, roles & grants](./members-and-grants) for what a channel type controls.

The provider's `fillMessage()` / `presentMessage()` hooks are the intended seam for space-specific message attributes — `fillMessage()` returns extra attributes to persist on send, `presentMessage()` returns extra attributes to expose when rendering. On the API side, `MessageResource::withSpaceExtras($extras)` merges any extras under the response's `extra` key, keeping the core space-agnostic. (See the wiring-status warning above for what is live today.)

## Per-space overrides

Beyond storage, a space can override almost every behavioural seam. Each override follows the same **space-override ?? global** rule: set it on the space, or inherit the configured default. All of the following are read by real consumers:

### Policy override

`policies(['channel' => CrmChannelPolicy::class, 'message' => CrmMessagePolicy::class])` swaps the authorization policy for that space's channels and/or messages — custom logic layered on top of the channel-type grants. The override class **must extend** the matching default policy (`ChannelPolicy` / `MessagePolicy`) or `SpacePolicyResolver` throws an `InvalidArgumentException` at resolve time rather than failing later. The model's `space` discriminator selects which space's policy applies; an unknown/missing one falls back to the default policy.

```php
$space->policies([
    'message' => \App\Chatom\Policies\CrmMessagePolicy::class,
]);
```

### Full pipeline replacement (and extra pipes)

The send pipeline for a message is composed per send as:

```
base pipes  ( space->pipelineOverride()  ??  config('chatom.pipeline.send_message') )
  + channel-type extra pipes
  + space extra pipes  ( space->extraPipes() )
```

- `pipeline([...])` **replaces** the global base pipeline for the space.
- `pipes([...])` **appends** extra `MessagePipe` classes on top.

A space thus extends or rewrites the core send steps without patching the package. The whole pipeline runs inside a single transaction on the space's named connection; pipes before `PersistMessage` may reject (auth, rate limit, oversized attachment), pipes after it are after-commit side effects bound to that same connection.

```php
$space
    ->pipeline([                       // replace the base steps
        \App\Chatom\Pipes\NormalizeBody::class,
        \Chatom\Messages\Pipeline\PersistMessage::class,
    ])
    ->pipes([                          // append on top
        \App\Chatom\Pipes\StampTaskId::class,
    ]);
```

### Driver overrides

`driver($kind, $name)` / `drivers([...])` point a space at a different infrastructure driver (`broadcast`, `push`, `search`, `storage`) instead of the configured default. Wired today:

| Kind | Consumed by | Effect |
| --- | --- | --- |
| `broadcast` | `BroadcastMessage` pipe + `BroadcastDomainEvents` | this space fans out over the named broadcast driver |
| `push` | `NotifyOfflineMembers` pipe | offline notifications use the named push driver |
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

`channelTypes(['support', 'broadcast'])` restricts which channel types this space may create; `ChannelService::create()` rejects any other type for that space (`InvalidChannelTypeException`). Unset (`null`) allows every registered type. The internal `direct` type is exempt — `direct()` is its own dedicated API.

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
| `--no-participants` | participant-less space — skips the members model and the members table |
| `--id=STRATEGY` | `uuid7\|ulid\|bigint` (defaults to `chatom.ids.default`) |
| `--force` | overwrite existing files |

This writes a `…ChatSpace` provider to `app/Chatom/Spaces/` and a concrete model per entity to `app/Chatom/Models/` (each using `HasChatomSpace`). It deliberately does **not** touch config or generate migrations — those are explicit next steps it prints. `channels`/`messages`/`mentions` models are always generated; `reactions`/`attachments`/`pins` follow the feature defaults (on); `members` is skipped with `--no-participants`.

### 2. Register the provider

Add the printed FQCN to `config/chatom.php`:

```php
'spaces' => [
    App\Chatom\Spaces\CrmTasksChatSpace::class,
],
```

### 3. Edit the provider

Tune feature flags, the table/model maps, id strategy, policy/driver/setting overrides and the fill/present hooks. This is your file — chatom never regenerates it.

### 4. Generate the per-space migration

```bash
php artisan chatom:space:migrations crm_tasks
```

This resolves the **registered** space from the registry and emits a real, timestamped migration to `config('chatom.migrations.path')` (or `database/migrations` when null). The generated file is intentionally thin and git-visible — at migration time it resolves the space and delegates column definitions to `SpaceTablesBuilder`, so it can never drift from the shared schema:

```php
return new class extends Migration
{
    public function up(): void
    {
        (new SpaceTablesBuilder)->createAll(
            app(SpaceRegistry::class)->get('crm_tasks'),
        );
    }

    public function down(): void
    {
        (new SpaceTablesBuilder)->dropAll(
            app(SpaceRegistry::class)->get('crm_tasks'),
        );
    }
};
```

::: warning No migration for a shared-schema space
`chatom:space:migrations` rejects a prefix-less, default-style space — it writes to the shipped `chatom_*` schema and needs no generated file. Give it a `tablePrefix()` or a `tables()` map first. The command also refuses to overwrite an existing migration unless you pass `--force`. An unknown space id is rejected with a hint to register its provider first.
:::

### 5. Run migrations and add your custom columns

```bash
php artisan migrate
```

::: tip Custom columns live in your own follow-up migrations — not the space definition
`SpaceTablesBuilder` builds **only** the base per-space tables. Custom domain columns (e.g. a `task_id` on messages, a `priority` on channels) are deliberately **your** job: add them in your own follow-up migration against the space's tables, and surface them on your per-space models (casts/accessors) and through the `fillMessage()` / `presentMessage()` hooks. The generated migration stays canonical and drift-free; schema **evolution** is a separate concern handled by versioned delta migrations, never by regenerating the space file.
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

Most service and DTO calls accept a `?string $space` (defaulting to `'default'`). Pass your space id to route the operation through that space's tables, models, policy, drivers and pipeline:

```php
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Messages\Data\SendMessageData;

$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $user->getChatomId(),
    space: 'crm_tasks',
    name: 'Task #4711',
));

Chatom::messages()->send(new SendMessageData(
    channelId: $channel->id,
    sender: $user,
    body: 'On it.',
    space: 'crm_tasks',
));
```

Resolve a space object or the registry directly when you need to inspect configuration:

```php
$space = Chatom::space('crm_tasks');     // throws UnknownSpaceException if unknown
$space->table('messages');               // "crm_chat_messages"
$space->idStrategyKey();                 // "ulid"
$space->featureEnabled('attachments');   // false

Chatom::spaces()->all();                 // ['default' => Space, 'crm_tasks' => Space]
Chatom::registerSpace(new MySpaceProvider); // register at runtime
```

## The default space

`Chatom\Spaces\DefaultChatSpace` is shipped and registered on every install:

```php
final class DefaultChatSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('default')
            ->channelType('messaging');
    }
}
```

It uses the shared `chatom_*` tables (no prefix), the application's user model as participants, the global `uuid7` id strategy and every feature on — so the core works out of the box. You only add spaces when you need a second, isolated chat. Swap the default itself via `config('chatom.default_space')`.

## See also

- [Channels & messages](./channels-and-messages) — the entities a space stores.
- [Members, roles & grants](./members-and-grants) — the channel-type behaviour axis.
- [Drivers reference](/reference/drivers) — the broadcast/storage/search/push contracts a space can override.
- [Events & console commands](/reference/events-and-commands) — `chatom:make-space` and `chatom:space:migrations` in the command reference.
