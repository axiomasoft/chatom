---
title: Configuration
---

# Configuration

Core settings live in `config/chatom.php`; each companion owns its `config/chatom-<package>.php` file. This page walks through each block: what it controls, its default, how to override it (config key or `.env`), and which keys are safe under `config:cache`.

After [installation](./installation) the file is published to your application:

```bash
php artisan vendor:publish --tag=chatom-config
```

You then edit `config/chatom.php` (or set the documented environment variables). The tree compiles into immutable typed settings — the package never reads raw `config('chatom.*')` strings ad hoc, so the file below is the single source of truth for key names.

::: tip Config-cache safety
The whole file is **config-cache safe**: every value is a scalar, a string, an array, or a class-string (FQCN) — never a closure or object. You can run `php artisan config:cache` in production without losing any chatom behaviour. The one rule that keeps it that way: where chatom needs *behaviour* (channel-type presets, drivers, spaces), the config holds **class names and arrays**, and the package hydrates them at runtime.
:::

[[toc]]

## `route` — HTTP routing

The REST surface is mounted under a configurable prefix with a configurable base middleware stack.

```php
'route' => [
    'prefix' => env('CHATOM_ROUTE_PREFIX', 'api/v1/chatom'),
    'middleware' => ['api'],
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `route.prefix` | `api/v1/chatom` | URL prefix for every chatom route. Env: `CHATOM_ROUTE_PREFIX`. |
| `route.middleware` | `['api']` | Base middleware applied **before** chatom's own `chatom.user`. |

Routes are registered as:

```php
Route::prefix(app(\Chatom\Configuration\Data\RouteSettings::class)->prefix)
    ->middleware([...app(\Chatom\Configuration\Data\RouteSettings::class)->middleware, 'chatom.user'])
    ->name('chatom.')
    ->group(/* … */);
```

So the effective stack is **your `route.middleware` first, then `chatom.user`** (the `ResolveChatomUser` middleware, aliased by the service provider). `chatom.user` resolves the acting `Actor` and returns `401` when it cannot — chatom never owns authentication, only actor resolution.

::: warning Don't drop the base middleware
`route.middleware` is *prepended*; `chatom.user` is always appended. If you replace `['api']`, make sure your stack still establishes the auth context that your [actor provider](#user-acting-actor-resolution) relies on (e.g. `auth:sanctum`).
:::

To mount chatom elsewhere:

```php
'route' => [
    'prefix' => 'api/chat',
    'middleware' => ['api', 'auth:sanctum', 'throttle:120,1'],
],
```

See the [REST API reference](/reference/rest-api) for the full route table.

## `user` — acting actor resolution

chatom is headless: it has no users table and no login flow. The `chatom.user` middleware authenticates through the configured typed actor providers.

```php
'actors' => [
    'providers' => [],
    'user_model' => env('CHATOM_USER_MODEL'),
    'default_type' => 'user',
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `actors.providers` | `[]` | Provider FQCNs, one per stable actor type. Empty uses `EloquentUserProvider`. |
| `actors.user_model` | `null` → falls back to `auth.providers.users.model` | Model used by the built-in `user` provider. Env: `CHATOM_USER_MODEL`. |
| `actors.default_type` | `user` | Temporary type for actor ids stored before typed columns. |

```php
'actors' => [
    'providers' => [\App\Chat\TenantActorProvider::class],
    'user_model' => \App\Models\User::class,
    'default_type' => 'user',
],
```

::: tip Plug your own identity
Your actor model must implement `Chatom\Actors\Contracts\Actor`. Custom resolution (multi-tenant, API tokens, bot actors) goes in a `ActorProvider`. See [Members, roles & grants](/concepts/members-and-grants).
:::

## `models` — swappable Eloquent models

Every default-space entity resolves its class through this map (D3). Relations resolve the *related* class through the same map, so you can extend or replace a model without forking the package.

```php
'models' => [
    'channel' => Channel::class,
    'member' => ChannelMember::class,
    'message' => Message::class,
    'reaction' => Reaction::class,
    'attachment' => Attachment::class,
    'pin' => Pin::class,
    'mention' => Mention::class,
    'outbox' => OutboxMessage::class,
    'webhook_endpoint' => WebhookEndpoint::class,
    'webhook_delivery' => WebhookDelivery::class,
],
```

| Key | Default model |
| --- | --- |
| `models.channel` | `Chatom\Channels\Models\Channel` |
| `models.member` | `Chatom\Members\Models\ChannelMember` |
| `models.message` | `Chatom\Messages\Models\Message` |
| `models.reaction` | `Chatom\Reactions\Models\Reaction` |
| `models.attachment` | `Chatom\Attachments\Models\Attachment` |
| `models.pin` | `Chatom\Pins\Models\Pin` |
| `models.mention` | `Chatom\Mentions\Models\Mention` |
| `models.outbox` | `Chatom\Outbox\Internal\Models\OutboxMessage` |
| `models.webhook_endpoint` | `Chatom\Webhooks\Models\Internal\WebhookEndpoint` |
| `models.webhook_delivery` | `Chatom\Webhooks\Models\Internal\WebhookDelivery` |

To override, extend the model and swap the binding:

```php
'models' => [
    // …
    'message' => \App\Chat\Models\Message::class,
],
```

::: tip Subclass, don't reimplement
Extend the bundled model (`class Message extends \Chatom\Messages\Models\Message`) so casts, relations and key-strategy behaviour carry over. Resolve a model in code with `app(\Chatom\Configuration\Data\StorageSettings::class)->model('message')`.
:::

## `table_names` — default-space table names

Migrations and models read these at runtime (D12). They name the **default space's** shared schema. Custom [spaces](/concepts/spaces) override table names per entity via their own map.

```php
'table_names' => [
    'channels' => 'chatom_channels',
    'members' => 'chatom_members',
    'messages' => 'chatom_messages',
    'reactions' => 'chatom_reactions',
    'attachments' => 'chatom_attachments',
    'pins' => 'chatom_pins',
    'mentions' => 'chatom_mentions',
    'outbox' => 'chatom_outbox',
    'webhook_endpoints' => 'chatom_webhook_endpoints',
    'webhook_deliveries' => 'chatom_webhook_deliveries',
],
```

| Key | Default table |
| --- | --- |
| `table_names.channels` | `chatom_channels` |
| `table_names.members` | `chatom_members` |
| `table_names.messages` | `chatom_messages` |
| `table_names.reactions` | `chatom_reactions` |
| `table_names.attachments` | `chatom_attachments` |
| `table_names.pins` | `chatom_pins` |
| `table_names.mentions` | `chatom_mentions` |
| `table_names.outbox` | `chatom_outbox` (transactional outbox for webhooks) |
| `table_names.webhook_endpoints` | `chatom_webhook_endpoints` |
| `table_names.webhook_deliveries` | `chatom_webhook_deliveries` |

::: warning Change names before you migrate
These are read by the migrations themselves. Rename them **before** running `php artisan migrate`, or you'll create the default tables and have to migrate again. Resolve a name in code with `app(\Chatom\Configuration\Data\StorageSettings::class)->table('messages')`.
:::

## `ids` — primary-key strategy

chatom keys are issued by a pluggable strategy. The default applies to the default space; each custom space can pick its own strategy at generation time.

```php
'ids' => [
    'default' => env('CHATOM_ID_STRATEGY', 'uuid7'),
    'strategies' => [
        'uuid7' => Uuid7Ids::class,
        'ulid' => UlidIds::class,
        'bigint' => AutoIncrementIds::class,
    ],
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `ids.default` | `uuid7` | Default key strategy: `uuid7` \| `ulid` \| `bigint`. Env: `CHATOM_ID_STRATEGY`. |
| `ids.strategies` | the three built-ins below | The strategy registry (key → implementation class). |

| Strategy | Implementation | When to use |
| --- | --- | --- |
| `uuid7` | `Chatom\Schema\Internal\Uuid7Ids` | **Recommended.** Time-sortable UUIDs — good index locality, no central counter, deterministic DM ids. |
| `ulid` | `Chatom\Schema\Internal\UlidIds` | Lexicographically sortable 26-char ids. |
| `bigint` | `Chatom\Schema\Internal\AutoIncrementIds` | Classic auto-increment integers (smallest keys; sacrifices the global-uniqueness and DM-determinism the UUID path provides). |

`ids.strategies` is an **open registry**, not a closed enum — register your own:

```php
'ids' => [
    'default' => 'snowflake',
    'strategies' => [
        'uuid7' => \Chatom\Schema\Internal\Uuid7Ids::class,
        'ulid' => \Chatom\Schema\Internal\UlidIds::class,
        'bigint' => \Chatom\Schema\Internal\AutoIncrementIds::class,
        'snowflake' => \App\Chat\SnowflakeIds::class,
    ],
],
```

::: warning Pick the strategy before migrating
The id strategy decides the column type of every primary and foreign key. `php artisan chatom:install` prompts for it and stamps `ids.default`. Changing it after tables exist requires a fresh migration.
:::

## `user`-model vs `spaces` — quick map

`models`/`table_names`/`ids.default` configure the **default space**. To embed multiple isolated chats — each with its own tables, models, id strategy, feature flags and driver overrides — register a space instead. See `spaces` / `default_space` below and the [Spaces concept](/concepts/spaces).

## `spaces` + `default_space` — registered modules

```php
'spaces' => [],
'default_space' => DefaultSpaceProvider::class,
```

| Key | Default | Purpose |
| --- | --- | --- |
| `spaces` | `[]` | List of `ChatSpaceProvider` FQCNs to register (config-cache safe — class-strings only). |
| `default_space` | `Chatom\Spaces\Internal\DefaultSpaceProvider` | The provider used when a call omits a space. Ships pre-registered so the core works out of the box. |

The `DefaultSpaceProvider` simply sets `id('default')` and `channelType('messaging')`, mapping onto the `chatom_*` tables and your user model.

Register custom spaces by listing their providers:

```php
'spaces' => [
    \App\Chat\SupportSpace::class,
    \App\Chat\CommunitySpace::class,
],
```

Each provider's `space(Space $space)` method overrides tables, models, id strategy, [channel types](#channel-types-typed-presets-override-surface), drivers, policies, features and the pipeline for that embedding — anything left unset falls back to the global config here. Scaffold a space with `php artisan chatom:make-space`. See [Spaces](/concepts/spaces) and `migrations.path` below.

## `migrations` — generated per-space migration output

```php
'migrations' => [
    'path' => null,
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `migrations.path` | `null` → `database_path('migrations')` | Output directory for `SpaceMigrationGenerator` (`chatom:space:migrations`). `null` writes to your app's `database/migrations`. |

Only relevant when you generate per-space tables. Point it elsewhere to keep generated migrations in a dedicated folder:

```php
'migrations' => [
    'path' => database_path('migrations/chat'),
],
```

## `channel_types` — typed presets (override surface) {#channel-types-typed-presets-override-surface}

A **channel type** is the behaviour/policy axis (feature toggles, slow-mode, and the role→action grant matrix), strictly separate from a *space* (storage/isolation). The three built-in presets — `messaging`, `team`, `support` — are the **typed source of truth** in `Chatom\Channels\Internal\ChannelTypePresets`, with grant matrices derived directly from the `ChannelAction` and `MemberRole` enums. They are *not* repeated in the config.

```php
'channel_types' => [],
```

This map is the **override / extend surface**:

- A key matching a built-in (`messaging` | `team` | `support`) **replaces that preset wholesale**.
- A new key **registers a new custom type**.

Entries are **arrays only** (so the config stays cache-safe); each is hydrated via `ChannelTypeDefinition::fromArray`. Grant keys are `MemberRole` values; grant values are `ChannelAction` values.

### Built-in preset defaults

| Type | typing | reads | reactions | threads | attachments | slow-mode |
| --- | --- | --- | --- | --- | --- | --- |
| `messaging` | ✓ | ✓ | ✓ | ✗ | ✓ | `0` |
| `team` | ✓ | ✓ | ✓ | ✓ | ✓ | `0` |
| `support` | ✓ | ✓ | ✗ | ✗ | ✓ | `5` |

`ChannelTypeDefinition::fromArray` keys and their fallbacks: `typing_events` (`true`), `read_events` (`true`), `reactions` (`true`), `threads` (`false`), `attachments` (`true`), `slow_mode_seconds` (`0`), `grants` (`[]`), `extra_pipes` (`[]`).

### Override a built-in and add a custom type

```php
'channel_types' => [

    // Replaces the built-in 'support' preset wholesale.
    'support' => [
        'typing_events' => true,
        'read_events' => true,
        'reactions' => false,
        'threads' => false,
        'attachments' => true,
        'slow_mode_seconds' => 15, // raise the slow-mode floor
        'grants' => [
            'owner' => [
                'send_message', 'edit_own_message', 'delete_own_message',
                'delete_any_message', 'add_members', 'remove_members',
                'update_channel', 'pin_message', 'mute_members', 'add_reaction',
            ],
            'moderator' => ['send_message', 'delete_any_message', 'mute_members'],
            'member' => ['send_message'],
            'guest' => ['send_message'],
        ],
    ],

    // A brand-new type.
    'announcement' => [
        'reactions' => false,
        'attachments' => false,
        'grants' => [
            'owner' => ['send_message', 'update_channel', 'pin_message'],
            'member' => ['add_reaction'],
        ],
    ],
],
```

::: warning Overriding replaces, not merges
A matching key swaps the entire preset — there is no deep merge. Restate every flag and grant you want, including the ones that matched the default. `MemberRole` values are `owner` / `moderator` / `member` / `guest`; `ChannelAction` values include `send_message`, `edit_own_message`, `delete_own_message`, `delete_any_message`, `add_members`, `remove_members`, `update_channel`, `pin_message`, `mute_members`, `add_reaction`.
:::

See [Members, roles & grants](/concepts/members-and-grants) for the grant model.

## `pipeline.send_message` — the message send pipeline

The ordered stages run on the internal `SendMessageInput` (ADR-004). Pipes **before** `PersistMessage` are synchronous and may reject the send. `PersistMessage` stores the message; later pipes apply side effects.

```php
'pipeline' => [
    'send_message' => [
        NormalizeContent::class,
        ParseMentions::class,
        AuthorizeSender::class,
        ValidateAttachments::class,
        ApplyContentFilters::class,
        EnforceRateLimit::class,
        PersistMessage::class,     // ← persistence boundary
        PersistMentions::class,
        BroadcastMessage::class,
        TriggerWebhooks::class,
        NotifyOfflineMembers::class,
    ],
],
```

| # | Pipe | Role |
| --- | --- | --- |
| 1 | `NormalizeContent` | Trim & enforce body length (see [`messages.max_length`](#messages-message-body-normalisation)). |
| 2 | `ParseMentions` | Extract mentions from the body into the command. |
| 3 | `AuthorizeSender` | Enforce sender membership + channel-type send grant. |
| 4 | `ValidateAttachments` | Type allow-list + size limits (see [`attachments`](#attachments-validation)). |
| 5 | `ApplyContentFilters` | Substring blocklist (see [`content_filters`](#content_filters-cheap-synchronous-filtering)). |
| 6 | `EnforceRateLimit` | Slow-mode check (channel-type defined). |
| 7 | **`PersistMessage`** | **Boundary:** persist the message in a transaction. |
| 8 | `PersistMentions` | Persist mention rows (same transaction). |
| 9 | `BroadcastMessage` | Realtime fan-out to the channel. |
| 10 | `TriggerWebhooks` | Stage an outbox row for webhook delivery. |
| 11 | `NotifyOfflineMembers` | Push notifications to offline recipients. |

You can replace this list wholesale here, but the **additive** path is preferred: a channel type can append `extra_pipes`, and a space can append `extraPipes()` or fully replace the base list via `pipeline()` — all without patching the package.

```php
'pipeline' => [
    'send_message' => [
        \Chatom\Messages\Internal\Pipeline\NormalizeContent::class,
        \App\Chat\Pipes\TranslateBody::class, // custom pre-persist enrichment
        \Chatom\Messages\Internal\Pipeline\ParseMentions::class,
        // …keep the rest…
    ],
],
```

::: tip Order matters
A pipe that needs the persisted `Message` (an id, timestamps) must sit **after** `PersistMessage`. A pipe that may reject the send must sit **before** it.
:::

## `drivers` — swappable transports

Five concerns are interfaces resolved by `ChatManager` against these driver names. Run on the bundled defaults or swap in your own.

```php
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis|null
    'storage' => env('CHATOM_STORAGE', 'flysystem'),    // flysystem|null
    'push' => env('CHATOM_PUSH', 'null'),               // null|…
    'search' => env('CHATOM_SEARCH', 'database'),       // database|null
    'presence' => env('CHATOM_PRESENCE', 'cache'),      // cache|array
],
```

| Key | Default | Env | Built-in names |
| --- | --- | --- | --- |
| `drivers.broadcast` | `null` | `CHATOM_BROADCAST` | `echo`, `redis`, `null` |
| `drivers.storage` | `flysystem` | `CHATOM_STORAGE` | `flysystem`, `null` |
| `drivers.push` | `null` | `CHATOM_PUSH` | `null` |
| `drivers.search` | `database` | `CHATOM_SEARCH` | `database`, `null` |
| `drivers.presence` | `cache` | `CHATOM_PRESENCE` | `cache`, `array`, `redis` |

::: tip Realtime is off by default
`broadcast` ships as `null` (a no-op) so an install does nothing surprising. Set `CHATOM_BROADCAST=echo` (or `redis`) to turn realtime on. See [Realtime broadcasting](/realtime/broadcasting).
:::

Drivers are an **open registry** — register a custom one and reference it by name:

```php
// In a service provider:
$this->app->make(\Chatom\ChatManager::class)
    ->extend('search', 'meilisearch', fn () => new \App\Chat\MeilisearchDriver());
```

```ini
CHATOM_SEARCH=meilisearch
```

Spaces can override any driver per embedding (`space-override ?? global`). Full contracts and built-ins in the [Drivers reference](/reference/drivers).

## `presence` — ephemeral presence & typing TTL

Online and typing state never touch the database — they live in the [presence store](/reference/drivers) under a TTL (seconds).

```php
'presence' => [
    'heartbeat_ttl' => 30,
    'typing_ttl' => 5,
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `presence.heartbeat_ttl` | `30` | Seconds an actor stays "online" after a heartbeat. The client must POST `presence/heartbeat` more often than this. |
| `presence.typing_ttl` | `5` | Seconds a typing indicator lives before it auto-expires. |

::: tip Tune the heartbeat together with the client
Pick a `heartbeat_ttl` comfortably above your client's heartbeat interval (e.g. heartbeat every 20s, TTL 30s) so a single dropped beat doesn't flap an actor offline. See [Read receipts, typing & presence](/features/presence).
:::

## `chatom-attachments` — validation

Publish `chatom-attachments-config` and edit `config/chatom-attachments.php`. The companion registers its message contribution, schema and send pipes.

The `ValidateAttachments` pipe and the upload request enforce these. The `disk` is where `FlysystemStorageDriver` writes binaries.

```php
return [
    'disk' => env('CHATOM_ATTACHMENTS_DISK'),
    'allowed_types' => [],
    'max_size' => [
        'default' => 25 * 1024 * 1024, // 25 MB
    ],
];
```

| Key | Default | Purpose |
| --- | --- | --- |
| `chatom-attachments.disk` | `null` → app default disk (`filesystems.default`) | Filesystem disk for binaries. Env: `CHATOM_ATTACHMENTS_DISK`. |
| `chatom-attachments.allowed_types` | `[]` (allow all) | Allow-list of `AttachmentType` values (`image`, `voice`, `video`, `document`). |
| `chatom-attachments.max_size` | `{ default: 26214400 }` | Max size in **bytes**, keyed by `AttachmentType` value plus a `default`. Every value must be 1..10737418240; `default` is required. Only `unsafe_unbounded=true` lifts the bound. |

A null disk uses the app default disk. A configured disk must be a nonempty string. Per-type caps override the `default`:

```php
return [
    'disk' => 's3',
    'allowed_types' => ['image', 'document'],
    'max_size' => [
        'default' => 10 * 1024 * 1024,
        'image' => 5 * 1024 * 1024,
        'video' => 100 * 1024 * 1024,
    ],
];
```

Oversized uploads raise `AttachmentTooLargeException` (`413`); a disallowed type raises a validation error. See [Attachments & search](/features/attachments-and-search).

## `webhooks` — outbox relay HTTP fan-out

The reliable side-channel (distinct from low-latency realtime broadcast). `OutboxRelay` drains pending outbox rows into per-endpoint `WebhookDelivery` rows and dispatches signed POSTs with **at-least-once** delivery — exponential backoff on failure, a dead-letter terminal state after `max_attempts`, and endpoint auto-disable after `disable_after_failures` consecutive dead deliveries.

```php
'webhooks' => [
    'timeout' => env('CHATOM_WEBHOOK_TIMEOUT', 10),
    'max_attempts' => env('CHATOM_WEBHOOK_MAX_ATTEMPTS', 5),
    'backoff' => [10, 30, 60, 300],
    'disable_after_failures' => env('CHATOM_WEBHOOK_DISABLE_AFTER', 10),
    'retention_days' => env('CHATOM_WEBHOOK_RETENTION_DAYS', 30),
],
```

| Key | Default | Env | Purpose |
| --- | --- | --- | --- |
| `webhooks.timeout` | `10` | `CHATOM_WEBHOOK_TIMEOUT` | HTTP timeout (seconds) for a single delivery POST. |
| `webhooks.max_attempts` | `5` | `CHATOM_WEBHOOK_MAX_ATTEMPTS` | Total tries before a delivery is parked as dead (DLQ). |
| `webhooks.backoff` | `[10, 30, 60, 300]` | — | Per-retry delay (seconds), indexed by the just-failed **1-based** attempt; the last entry caps further retries. |
| `webhooks.disable_after_failures` | `10` | `CHATOM_WEBHOOK_DISABLE_AFTER` | Consecutive endpoint failures that flip `is_active` off (circuit breaker). |
| `webhooks.retention_days` | `30` | `CHATOM_WEBHOOK_RETENTION_DAYS` | Age (days) past which dispatched outbox rows and terminal (`delivered`/`dead`) deliveries are pruned by `chatom:prune`. |

`WebhookDeliveryPolicy::backoffFor($attempt)` returns the delay for the just-failed attempt; once the attempt exceeds the list length the last entry repeats. Backoff must be nonempty, with every delay in 1..86400 seconds; invalid schedules fail compilation.

```php
'webhooks' => [
    'timeout' => 5,
    'max_attempts' => 8,
    'backoff' => [5, 15, 60, 300, 900],
    'disable_after_failures' => 20,
    'retention_days' => 14,
],
```

::: tip Schedule the workers
Webhook delivery only happens when `chatom:relay` runs, and pruning when `chatom:prune` runs. Schedule both (relay frequently, prune daily). See [Webhooks & the outbox](/realtime/webhooks) and [Events & console commands](/reference/events-and-commands).
:::

## `pagination` — cursor bounds

All list endpoints are cursor-paginated.

```php
'pagination' => [
    'default_limit' => 50,
    'max_limit' => 100,
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `pagination.default_limit` | `50` | Page size when a request omits one. |
| `pagination.max_limit` | `100` | Hard upper bound; a larger requested limit is clamped to this. |

## `extra_data` — the JSONB escape hatch

A global toggle for the `extra_data` JSONB column added to chatom tables — a per-row escape hatch for app-specific fields without forking the schema.

```php
'extra_data' => [
    'enabled' => true,
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `extra_data.enabled` | `true` | When `false`, migrations skip the `extra_data` column. |

::: warning Decide at migration time
`ChatomSchema` only adds the column when this is enabled, so it's effectively a **migration-time** decision for the default space. Spaces can toggle the `extra_data` feature independently (it defaults to enabled per space via `Space::featureEnabled('extra_data')`).
:::

## `messages` — message body normalisation

```php
'messages' => [
    'max_length' => 4000,
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `messages.max_length` | `4000` | Max body length (characters, `mb_strlen`) enforced by `NormalizeContent`. Range: 1..100000. Only the explicit `messages.unsafe_unbounded` flag lifts the bound. |

`NormalizeContent` reads this through the space: a typed message limit plus `$space->settingValue('messages.max_length')` for an explicit space override. So a space can tighten or relax the limit, but this value is the application-wide default.

```php
'messages' => [
    'max_length' => 4000,
    'unsafe_unbounded' => true, // explicit risk acceptance; guarded in production
],
```

## `content_filters` — cheap synchronous filtering

A case-insensitive substring blocklist applied by the `ApplyContentFilters` pipe. Empty = no-op. Heavier automoderation is a *driver* concern, not a config flag.

```php
'content_filters' => [
    'blocklist' => [],
],
```

| Key | Default | Purpose |
| --- | --- | --- |
| `content_filters.blocklist` | `[]` | Case-insensitive substrings that reject a message body. |

```php
'content_filters' => [
    'blocklist' => ['spamword', 'badlink.example'],
],
```

A blocked message raises `MessageRejectedException` (`422`).

## Putting it together — production `.env`

A common production override using only environment variables (keeps `config:cache` intact, no file edits):

```ini
CHATOM_ROUTE_PREFIX=api/chat
CHATOM_ID_STRATEGY=uuid7
CHATOM_USER_MODEL=App\Models\User

CHATOM_BROADCAST=echo
CHATOM_STORAGE=flysystem
CHATOM_SEARCH=database
CHATOM_PRESENCE=redis
CHATOM_PUSH=null

CHATOM_ATTACHMENTS_DISK=s3

CHATOM_WEBHOOK_TIMEOUT=10
CHATOM_WEBHOOK_MAX_ATTEMPTS=5
CHATOM_WEBHOOK_DISABLE_AFTER=10
CHATOM_WEBHOOK_RETENTION_DAYS=30
```

::: tip Reading config in code
Runtime code reads compiled settings, not raw configuration. Core CALL values include `StorageSettings`, `IdStrategySettings`, `DriverSettings`, `PaginationLimits` and `RouteSettings`; companions own their internal settings and register sections through `LegacyRegistration::configSections()`. Configure before boot; use `ChatomConfig` to reset a generation in tests.
:::

## Related

- [Installation](./installation) — publishing config & migrations, `chatom:install`
- [Quick start](./quick-start) — first channel and message
- [Spaces](/concepts/spaces) — per-embedding overrides of these settings
- [Drivers reference](/reference/drivers) — broadcast / storage / search / push / presence contracts
- [Webhooks & the outbox](/realtime/webhooks) — the `webhooks` block in action
- [Events & console commands](/reference/events-and-commands) — `chatom:install`, `chatom:relay`, `chatom:prune`

## Compiled configuration

Chatom compiles configuration once at boot into immutable definitions. Configuration sections read through `ConfigReader`, declare their settings class through `ConfigSection`, and receive application facts through `CompileContext`. Invalid settings are reported together in one `InvalidConfigurationException`, with full key paths and suggestions for unknown keys. The [schema reference](/reference/config-schema) is generated from the same compilation reads.

Run `php artisan chatom:optimize`, or Laravel's `php artisan optimize`, to cache definitions in `bootstrap/cache/chatom.php`. Cached definitions are used only when their fingerprint matches the current configuration, registered sections and compilation context. Run `php artisan chatom:clear` or `php artisan optimize:clear` to remove the cache.

Changing configuration after boot requires clearing the compiled generation. Tests use the public helper, which writes the override and resets resolved Chatom instances:

```php
use Chatom\Configuration\Testing\ChatomConfig;

ChatomConfig::set('chatom.unsafe.allow_in_production', false);
ChatomConfig::override(['chatom.pagination.default_limit' => 25]);
```

The next resolution compiles the new settings. Invalid overrides raise `InvalidConfigurationException` at that point. Production applications configure Chatom before boot.

For inclusive numeric bounds, space overrides, explicit unsafe flags and the production guard (`CHATOM_ALLOW_UNSAFE`), see [Configuration safety](/reference/config-schema#safety). Zero does not lift safety limits; doctor reports every enabled unsafe flag as `CFG-UNSAFE-001`.
