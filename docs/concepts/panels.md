---
title: Panels (embeddable modules)
description: A panel is a self-contained, embeddable chat module — its own table map, model map, id strategy, feature flags, channel type and per-panel overrides for policy, pipeline, drivers, settings and channel-type scope. The differentiator that lets one app host many independent chats.
outline: [2, 3]
---

# Panels (embeddable modules)

A **panel** is the unit of embedding and isolation in chatom: one app can host many independent chats — a CRM task discussion, a support inbox, a community feed — each with its own tables, models, id strategy, feature set and behaviour, without forking the package. A panel is defined entirely as a small provider class you register in config; chatom does the rest (table resolution, migration generation, panel-aware models, policy/driver/pipeline overrides).

::: tip The two axes
A **panel** is the *storage / isolation* axis (where chat data lives and which features exist). A **channel type** is the *behaviour* axis (who may do what inside a channel — see [Members, roles & grants](./members-and-grants)). They are strictly separate: a panel picks a default channel type, but the two are configured independently.
:::

## Why panels are the differentiator

Most chat packages give you one chat. chatom gives you a **registry of panels**, each one a fully isolated chat domain that shares the same tested core. That means:

- **Embed many chats in one app** — each module's messages, members and channels live apart in dedicated tables, so they scale and reason about independently.
- **Per-panel storage** — a panel opts into its own prefixed or mapped tables (`crm_chat_*`) with its own `uuid7 | ulid | bigint` key strategy. Sharing the default `chatom_*` tables is an explicit `aliasOf('default')`, not implied isolation.
- **Per-panel behaviour** — feature flags, the authorization policy, the full send pipeline, infrastructure drivers, channel-type scope and ad-hoc settings can all be overridden, falling back to global config for everything you don't touch.
- **No core patching** — every override is declarative data on a `Panel` value object; the core reads it.

Every install ships with one panel already registered — the built-in **`default`** panel — so chatom works out of the box. You add panels only when you need a second, isolated chat.

## Anatomy of a panel

A panel is a [`ChatPanelProvider`](#the-provider) subclass that configures a fluent [`Panel`](#the-panel-value-object) value object. The provider FQCN goes into `config('chatom.panels')`; at boot the `PanelRegistry` resolves each provider into a `Panel`, keyed by id.

```php
// app/Chatom/Panels/CrmTasksChatPanel.php
namespace App\Chatom\Panels;

use Chatom\Spaces\ChatPanelProvider;
use Chatom\Spaces\Panel;

final class CrmTasksChatPanel extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('crm_tasks')                       // unique registry key
            ->host(\App\Models\Task::class)          // the model this chat embeds into
            ->tablePrefix('crm_chat')                // own tables: crm_chat_channels, ...
            ->idStrategy('ulid')                     // uuid7 | ulid | bigint for this panel
            ->channelType('messaging')               // default channel type
            ->models([
                'channels' => \App\Chatom\Models\CrmTasksChannel::class,
                'messages' => \App\Chatom\Models\CrmTasksMessage::class,
                // ...one concrete model per entity
            ])
            ->feature('attachments', false);         // off for this panel
    }
}
```

```php
// config/chatom.php
'panels' => [
    App\Chatom\Panels\CrmTasksChatPanel::class,
],

'default_panel' => Chatom\Spaces\DefaultChatPanel::class,
```

The `default_panel` is registered **first**, so an explicit panel may override the `default` id if it chooses to. Unknown panel ids throw `UnknownPanelException`.

### The provider

`Chatom\Spaces\ChatPanelProvider` is the base class you extend. One method is required; four hooks are optional.

| Method | Required | Purpose |
| --- | --- | --- |
| `panel(Panel $panel): Panel` | yes | Configure the fluent panel (set its id and overrides). |
| `resolve(): Panel` | — | Builds the panel from a fresh builder (called by the registry). |
| `fillMessage(SendMessageData $data): array` | no (hook) | Extra attributes to **persist** on an outgoing message. No-op by default. |
| `presentMessage(Message $message): array` | no (hook) | Extra attributes to **expose** when presenting a message. No-op by default. |
| `pipes(): array` | no (hook) | Extra `MessagePipe` classes to append to the send pipeline. No-op by default. |
| `booted(Panel $panel): void` | no (hook) | Runs after the panel is registered. No-op by default. |

::: warning Hook wiring status
The pipeline customization you configure **on the `Panel` itself** — `pipes()` (extra pipes) and `pipeline()` (full replacement) — is fully wired and consumed by `SendMessagePipeline` (see [Per-panel overrides](#per-panel-overrides)). The matching `presentMessage()` reception point exists in the API layer: `MessageResource::withPanelExtras()` merges extras under an `extra` key. As of this writing the *provider-level* hooks `fillMessage()`, `presentMessage()`, `provider::pipes()` and `booted()` are declared extension points but are **not yet invoked by the core** — they define the contract a future wiring (and your own consumer code) targets. Prefer the `Panel`-level `pipes()`/`pipeline()` methods for pipeline changes that must take effect today.
:::

### The Panel value object

`Chatom\Spaces\Panel` is a Filament-style fluent **mutable** builder. It carries only what a panel overrides; every unset value falls back to global `chatom.*` config. Configuration methods return `$this`:

| Method | Sets | Falls back to |
| --- | --- | --- |
| `id(string)` | registry key | — |
| `host(string)` | embedding host model FQCN | `null` |
| `participants(string)` / `withoutParticipants()` | participant model / disable members | app user model / enabled |
| `channelType(string)` | default channel-type key | `messaging` |
| `idStrategy(string)` | `uuid7\|ulid\|bigint` | `config('chatom.ids.default')` |
| `tablePrefix(string)` | own-table prefix | `null` (default panel tables; a **second** panel must prefix/map or `aliasOf()`) |
| `aliasOf(string)` | explicit alias of another panel's storage | `null` (this id is its own boundary) |
| `connection(string)` | named Laravel DB connection for atomic writes | `config('database.default')` |
| `tables(array)` | explicit entity → table map | prefix, then `chatom.table_names.*` |
| `models(array)` | entity → model class map | `chatom.models.*` |
| `policies(array)` | `channel\|message` → policy class | default policies |
| `driver(string,string)` / `drivers(array)` | kind → driver name | `chatom.drivers.*` |
| `channelTypes(array)` | allowed channel-type keys | all registered types |
| `features(array)` / `feature(string,bool)` | feature-flag overrides | per-feature defaults |
| `pipes(array)` | extra send-pipeline pipes | none appended |
| `pipeline(array)` | full base-pipeline replacement | `chatom.pipeline.send_message` |
| `setting(string,mixed)` / `settings(array)` | ad-hoc panel settings | `chatom.*` config |
| `resource(string)` | Filament resource class | `null` |

The corresponding query methods (`table()`, `model()`, `policyFor()`, `driverOverride()`, `allowedChannelTypes()`, `idStrategyKey()`, `featureEnabled()`, `settingValue()`, `hasOwnTables()`, …) are what the core calls at runtime. You normally never call them directly — the services, repositories, pipeline and migration generator do.

## Table map and the storage axis

Every entity (`channels`, `members`, `messages`, `reactions`, `attachments`, `pins`, `mentions`) resolves to a physical table through `Panel::table($base)`, which applies this precedence:

1. **Explicit map** — `tables(['messages' => 'crm_messages'])` wins.
2. **Prefix** — `tablePrefix('crm_chat')` yields `crm_chat_{base}` (e.g. `crm_chat_messages`).
3. **Global default** — `config("chatom.table_names.{$base}")`, i.e. the shared `chatom_*` table.

A panel is considered to **own its tables** (`hasOwnTables()` is true) when it has a prefix or an explicit table map. The built-in `default` panel uses the shipped `chatom_*` names. A **second** panel id that resolves to those same tables **on the same connection** without `aliasOf('default')` fails at compile (`SharedStorageException`, D06). Two panels may share table *names* across distinct named connections; that is physical isolation, not shared storage. A discriminator column is not isolation. Atomic writes open `DB::connection($panel->connectionName())->transaction(...)` — never the implicit default. Global outbox/webhook rows stay on the application connection and are **not** in that atomic claim (P06).

### Dedicated storage, or an explicit alias

Supported isolation is dedicated tables. Sharing one storage namespace is an explicit alias of one boundary:

::: code-group

```php [Dedicated tables]
$panel
    ->id('crm_tasks')
    ->tablePrefix('crm_chat')
    ->idStrategy('ulid');
// channels  -> crm_chat_channels
// messages  -> crm_chat_messages
```

```php [Explicit alias]
$panel
    ->id('crm_readonly')
    ->aliasOf('default')
    ->channelType('messaging');
// same tables as default; not a second isolated panel
```

:::

The `panel` string column remains on the default schema for uniformity and for aliases of that boundary. It does not make two non-alias panel ids safe on one table set.

::: tip When to use per-panel tables (and when not)
**Use the default `chatom_*` tables** only for the `default` panel, or for an explicit `aliasOf('default')`.

**Reach for own (prefixed or mapped) tables when:**
- you need a second isolated chat domain;
- the panel needs a **different id strategy** (e.g. `bigint` or `ulid` while the default is `uuid7`) — id type is a per-table physical decision;
- you want **independent scaling / retention / indexing**, separate backups, or to drop the whole module by dropping its tables;
- a different **feature set** changes which tables exist (a participant-less or attachment-less panel);
- compliance or tenancy rules demand physical separation of a module's data.

Own tables cost you one generated migration per panel (plus your own follow-up migrations for custom columns). An alias costs nothing extra and is the same boundary as its target.
:::

## Model map and panel-aware models

`Panel::model($entity)` resolves an entity key to a model class — the panel's `models()` map wins, else `config("chatom.models.{$entity}")`.

A panel with **own (prefixed) tables must use concrete per-panel models**, not the shipped base models. A base model (`Chatom\Models\*`) resolves its table from the shared config; a queued job, broadcast or Scout rehydration would then point at the wrong table. The fix is a thin concrete subclass that declares which panel and entity it is, via the `HasChatomPanel` concern:

```php
// app/Chatom/Models/CrmTasksMessage.php (generated by chatom:make-panel)
namespace App\Chatom\Models;

use Chatom\Spaces\Models\Concerns\HasChatomPanel;
use Chatom\Messages\Models\Message;

final class CrmTasksMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm_tasks';
    protected string $chatomEntity = 'messages';
}
```

`HasChatomPanel::getTable()` then resolves to `app(PanelRegistry)->get('crm_tasks')->table('messages')` (e.g. `crm_chat_messages`), and the key strategy comes from the same panel — never a runtime `$table` footgun. Add your custom casts, scopes and accessors here. When `$chatomPanel` is empty the concern is inert and behaviour falls back to the default-panel resolution.

## Id strategy (uuid7 / ulid / bigint)

Each panel chooses how its primary keys and references are typed, via `idStrategy()` (defaulting to `config('chatom.ids.default')`, normally `uuid7`). The key drives both the migration column types and the model concern:

| Strategy | Key column | References / actors | Eloquent cast | Model concern |
| --- | --- | --- | --- | --- |
| `uuid7` | `uuid` primary | `uuid` (indexed) | `string` | `HasUuids` (Laravel 12/13 emits ordered UUIDv7) |
| `ulid` | `ulid` primary | `ulid` (indexed) | `string` | `HasUlids` |
| `bigint` | `id` auto-increment | `foreignId` (unsigned bigint) | `integer` | — (none) |

The map of key → implementation lives in `config('chatom.ids.strategies')` and is resolved by `IdStrategyResolver`; an unknown key fails loudly with the list of available strategies.

::: warning Direct (1:1) channels require a uuid key
`Chatom::channels()->direct()` derives a deterministic, idempotent channel id from a UUIDv5 hash of the sorted participant pair, so it needs a uuid key column. On a panel whose id strategy is `bigint` or `ulid`, `direct()` throws `DirectChannelsUnsupportedException`. The default panel is `uuid7`, so direct channels work there out of the box.
:::

## Feature flags

`Panel::featureEnabled($name)` decides whether an optional capability is on for a panel. An explicit override (`feature('attachments', false)` / `features([...])`) always wins; otherwise these defaults apply:

| Feature | Default | Effect when off |
| --- | --- | --- |
| `participants` | enabled (set by `participants()` / `withoutParticipants()`) | no `members` table; a participant-less panel |
| `reactions` | on | no `reactions` table |
| `attachments` | on | no `attachments` table |
| `pins` | on | no `pins` table |
| `reads` | on | read-state behaviour gated off |
| `extra_data` | on | no `extra_data` json column on channels/messages |
| `threads` | off | — |
| `mixed_participants` | off | — |

Feature flags are not just behavioural — they shape the schema. `PanelTablesBuilder` only creates the `members`, `reactions`, `attachments` and `pins` tables when their flag is on (`channels`, `messages` and `mentions` are always present), and only adds the `extra_data` column when `extra_data` is enabled for the panel. So toggling a feature off **before** generating the panel's migration removes the corresponding tables/columns entirely.

## Channel type and the fill/present hooks

`channelType()` sets the panel's **default** channel type (`messaging` unless changed); it selects the behaviour grants applied inside that panel's channels. See [Members, roles & grants](./members-and-grants) for what a channel type controls.

The provider's `fillMessage()` / `presentMessage()` hooks are the intended seam for panel-specific message attributes — `fillMessage()` returns extra attributes to persist on send, `presentMessage()` returns extra attributes to expose when rendering. On the API side, `MessageResource::withPanelExtras($extras)` merges any extras under the response's `extra` key, keeping the core panel-agnostic. (See the wiring-status warning above for what is live today.)

## Per-panel overrides

Beyond storage, a panel can override almost every behavioural seam. Each override follows the same **panel-override ?? global** rule: set it on the panel, or inherit the configured default. All of the following are read by real consumers:

### Policy override

`policies(['channel' => CrmChannelPolicy::class, 'message' => CrmMessagePolicy::class])` swaps the authorization policy for that panel's channels and/or messages — custom logic layered on top of the channel-type grants. The override class **must extend** the matching default policy (`ChannelPolicy` / `MessagePolicy`) or `PanelPolicyResolver` throws an `InvalidArgumentException` at resolve time rather than failing later. The model's `panel` discriminator selects which panel's policy applies; an unknown/missing one falls back to the default policy.

```php
$panel->policies([
    'message' => \App\Chatom\Policies\CrmMessagePolicy::class,
]);
```

### Full pipeline replacement (and extra pipes)

The send pipeline for a message is composed per send as:

```
base pipes  ( panel->pipelineOverride()  ??  config('chatom.pipeline.send_message') )
  + channel-type extra pipes
  + panel extra pipes  ( panel->extraPipes() )
```

- `pipeline([...])` **replaces** the global base pipeline for the panel.
- `pipes([...])` **appends** extra `MessagePipe` classes on top.

A panel thus extends or rewrites the core send steps without patching the package. The whole pipeline runs inside a single transaction on the panel's named connection; pipes before `PersistMessage` may reject (auth, rate limit, oversized attachment), pipes after it are after-commit side effects bound to that same connection.

```php
$panel
    ->pipeline([                       // replace the base steps
        \App\Chatom\Pipes\NormalizeBody::class,
        \Chatom\Messages\Pipeline\PersistMessage::class,
    ])
    ->pipes([                          // append on top
        \App\Chatom\Pipes\StampTaskId::class,
    ]);
```

### Driver overrides

`driver($kind, $name)` / `drivers([...])` point a panel at a different infrastructure driver (`broadcast`, `push`, `search`, `storage`) instead of the configured default. Wired today:

| Kind | Consumed by | Effect |
| --- | --- | --- |
| `broadcast` | `BroadcastMessage` pipe + `BroadcastDomainEvents` | this panel fans out over the named broadcast driver |
| `push` | `NotifyOfflineMembers` pipe | offline notifications use the named push driver |
| `storage` | `AttachmentService` | attachments are stored via the named storage driver (paths are namespaced per panel) |
| `search` | `SearchService` | read where a search driver is configured; inert with the Null search driver |

See the [Drivers reference](/reference/drivers) for the driver contracts and bundled implementations.

```php
$panel->drivers([
    'broadcast' => 'redis',
    'push' => 'null',
]);
```

### Settings override

`setting($key, $value)` / `settings([...])` carry ad-hoc per-panel values. `Panel::settingValue($key, $default)` resolves a panel value first, then `config("chatom.{$key}")`, then the default. Example: `EnforceRateLimit` reads `settingValue('slow_mode')` to override the channel type's slow-mode seconds for a panel.

```php
$panel->setting('slow_mode', 10); // 10s slow-mode for this panel
```

### Channel-type scope

`channelTypes(['support', 'broadcast'])` restricts which channel types this panel may create; `ChannelService::create()` rejects any other type for that panel (`InvalidChannelTypeException`). Unset (`null`) allows every registered type. The internal `direct` type is exempt — `direct()` is its own dedicated API.

## Scaffolding a panel: the full flow

Three commands and one config edit take you from nothing to live per-panel tables.

### 1. Generate the provider and models

```bash
php artisan chatom:make-panel crm_tasks \
  --host="App\Models\Task" \
  --prefix=crm_chat \
  --id=ulid
```

| Option | Effect |
| --- | --- |
| `name` (arg) | panel id, snake/kebab-cased (e.g. `crm_tasks`) |
| `--host=MODEL` | host model the chat embeds into → `->host(...)` |
| `--prefix=PREFIX` | table prefix (defaults to `<name>_chat`) |
| `--no-participants` | participant-less panel — skips the members model and the members table |
| `--id=STRATEGY` | `uuid7\|ulid\|bigint` (defaults to `chatom.ids.default`) |
| `--force` | overwrite existing files |

This writes a `…ChatPanel` provider to `app/Chatom/Panels/` and a concrete model per entity to `app/Chatom/Models/` (each using `HasChatomPanel`). It deliberately does **not** touch config or generate migrations — those are explicit next steps it prints. `channels`/`messages`/`mentions` models are always generated; `reactions`/`attachments`/`pins` follow the feature defaults (on); `members` is skipped with `--no-participants`.

### 2. Register the provider

Add the printed FQCN to `config/chatom.php`:

```php
'panels' => [
    App\Chatom\Panels\CrmTasksChatPanel::class,
],
```

### 3. Edit the provider

Tune feature flags, the table/model maps, id strategy, policy/driver/setting overrides and the fill/present hooks. This is your file — chatom never regenerates it.

### 4. Generate the per-panel migration

```bash
php artisan chatom:panel:migrations crm_tasks
```

This resolves the **registered** panel from the registry and emits a real, timestamped migration to `config('chatom.migrations.path')` (or `database/migrations` when null). The generated file is intentionally thin and git-visible — at migration time it resolves the panel and delegates column definitions to `PanelTablesBuilder`, so it can never drift from the shared schema:

```php
return new class extends Migration
{
    public function up(): void
    {
        (new PanelTablesBuilder)->createAll(
            app(PanelRegistry::class)->get('crm_tasks'),
        );
    }

    public function down(): void
    {
        (new PanelTablesBuilder)->dropAll(
            app(PanelRegistry::class)->get('crm_tasks'),
        );
    }
};
```

::: warning No migration for a shared-schema panel
`chatom:panel:migrations` rejects a prefix-less, default-style panel — it writes to the shipped `chatom_*` schema and needs no generated file. Give it a `tablePrefix()` or a `tables()` map first. The command also refuses to overwrite an existing migration unless you pass `--force`. An unknown panel id is rejected with a hint to register its provider first.
:::

### 5. Run migrations and add your custom columns

```bash
php artisan migrate
```

::: tip Custom columns live in your own follow-up migrations — not the panel definition
`PanelTablesBuilder` builds **only** the base per-panel tables. Custom domain columns (e.g. a `task_id` on messages, a `priority` on channels) are deliberately **your** job: add them in your own follow-up migration against the panel's tables, and surface them on your per-panel models (casts/accessors) and through the `fillMessage()` / `presentMessage()` hooks. The generated migration stays canonical and drift-free; schema **evolution** is a separate concern handled by versioned delta migrations, never by regenerating the panel file.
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

## Using a panel at runtime

Most service and DTO calls accept a `?string $panel` (defaulting to `'default'`). Pass your panel id to route the operation through that panel's tables, models, policy, drivers and pipeline:

```php
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Messages\Data\SendMessageData;

$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $user->getChatomId(),
    panel: 'crm_tasks',
    name: 'Task #4711',
));

Chatom::messages()->send(new SendMessageData(
    channelId: $channel->id,
    sender: $user,
    body: 'On it.',
    panel: 'crm_tasks',
));
```

Resolve a panel object or the registry directly when you need to inspect configuration:

```php
$panel = Chatom::panel('crm_tasks');     // throws UnknownPanelException if unknown
$panel->table('messages');               // "crm_chat_messages"
$panel->idStrategyKey();                 // "ulid"
$panel->featureEnabled('attachments');   // false

Chatom::panels()->all();                 // ['default' => Panel, 'crm_tasks' => Panel]
Chatom::registerPanel(new MyPanelProvider); // register at runtime
```

## The default panel

`Chatom\Spaces\DefaultChatPanel` is shipped and registered on every install:

```php
final class DefaultChatPanel extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('default')
            ->channelType('messaging');
    }
}
```

It uses the shared `chatom_*` tables (no prefix), the application's user model as participants, the global `uuid7` id strategy and every feature on — so the core works out of the box. You only add panels when you need a second, isolated chat. Swap the default itself via `config('chatom.default_panel')`.

## See also

- [Channels & messages](./channels-and-messages) — the entities a panel stores.
- [Members, roles & grants](./members-and-grants) — the channel-type behaviour axis.
- [Drivers reference](/reference/drivers) — the broadcast/storage/search/push contracts a panel can override.
- [Events & console commands](/reference/events-and-commands) — `chatom:make-panel` and `chatom:panel:migrations` in the command reference.
