---
title: Config schema reference
description: Every config('chatom.*') key — type, default, env var, per-space overridability — plus the rules that govern how chatom config behaves.
outline: [2, 3]
---

# Config schema reference

A complete inventory of the keys chatom (and its companion packages) publish under `config/chatom.php`, `config/chatom-forum.php` and `config/chatom-voice-message.php` — type, default, environment variable, whether a [space](/concepts/spaces) can override it (and how), and what it's for. For the narrative walkthrough with examples see the [Configuration guide](/guide/configuration); for the driver contracts behind `drivers.*` see the [Drivers reference](/reference/drivers).

[[toc]]

## Core — `config/chatom.php`

### `route` — HTTP routing

| Key | Type | Default | Env | Per-space | Purpose |
| --- | --- | --- | --- | --- | --- |
| `route.prefix` | string | `api/v1/chatom` | `CHATOM_ROUTE_PREFIX` | no | URL prefix every chatom route is mounted under. |
| `route.middleware` | `array<int, string>` | `['api']` | — | no | Base middleware stack, prepended before the package's own `chatom.user` middleware. |

### `actors` — typed actor resolution

| Key | Type | Default | Env | Per-space | Purpose |
| --- | --- | --- | --- | --- | --- |
| `actors.providers` | `list<class-string<ActorProvider>>` | `[]` | — | no | Providers for stable actor types such as `user` and `bot`; an empty list uses `EloquentUserProvider`. |
| `actors.user_model` | `?class-string` | `null` → falls back to `auth.providers.users.model` | `CHATOM_USER_MODEL` | no | Model used by the built-in `user` provider. |
| `actors.default_type` | string | `user` | — | no | Temporary type used for stored actor ids until typed actor columns land. |

### `table_names` — default-space table names

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `table_names.*` (11 entries) | map string→string | `chatom_channels` … `chatom_webhook_deliveries` | yes — `Space::tables()` | Table names for the **default** space, including `chatom_receipts`. A second space must use dedicated tables, a distinct `Space::connection()`, or `aliasOf('default')`; implicit sharing on the same connection is rejected at compile (D06). |

### `models` — swappable Eloquent models

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `models.*` (11 entries) | map string→class-string | core model FQCNs | yes — `Space::models()` | Model class each entity resolves through; extend and swap without forking the package. |

### `ids` — primary-key strategy

| Key | Type | Default | Env | Per-space | Purpose |
| --- | --- | --- | --- | --- | --- |
| `ids.default` | string | `uuid7` | `CHATOM_ID_STRATEGY` | yes — `Space::idStrategy()` | Key strategy for the default space: `uuid7` \| `ulid` \| `bigint`. |
| `ids.strategies` | map string→class-string | `uuid7`, `ulid`, `bigint` | — | no | Open registry mapping a strategy name to its implementation class. |

### `drivers` — swappable transports

Five interfaces resolved by `ChatManager`. Full contracts, built-in implementations and registration in the [Drivers reference](/reference/drivers).

| Key | Type | Default | Env | Per-space | Purpose |
| --- | --- | --- | --- | --- | --- |
| `drivers.broadcast` | string | `null` | `CHATOM_BROADCAST` | yes — `Space::driver()` / `Space::drivers()` | Realtime fan-out driver. |
| `drivers.storage` | string | `flysystem` | `CHATOM_STORAGE` | yes | Attachment binary storage driver. |
| `drivers.push` | string | `null` | `CHATOM_PUSH` | yes | Offline push-notification driver. |
| `drivers.search` | string | `database` | `CHATOM_SEARCH` | yes | Message search driver. |
| `drivers.presence` | string | `cache` | `CHATOM_PRESENCE` | **no** — the only one of the five axes without a space-override read path; the global value always applies | Presence/typing store backend. |

### `presence` — ephemeral presence & typing TTL

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `presence.heartbeat_ttl` | int (seconds) | `30` | no | Seconds an actor stays "online" after a heartbeat; the client must POST `presence/heartbeat` more often than this. |
| `presence.typing_ttl` | int (seconds) | `5` | no | Seconds a typing indicator lives before it auto-expires. |

::: tip Sizing the TTL against your heartbeat interval
Pick a TTL comfortably above your client's heartbeat/typing-ping interval so a single dropped beat doesn't flap an actor's status. The shipped defaults (`30`/`5`) assume a client heartbeat cadence around that order of magnitude; if your client polls less often, raise the TTLs to match — see [Read receipts, typing & presence](/features/presence).
:::

### `pagination` — cursor bounds

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `pagination.default_limit` | int | `50` | no | Page size when a request omits one. |
| `pagination.max_limit` | int | `100` | no | Hard upper bound; a larger requested limit is clamped to this. |

### `spaces` + `default_space` — registered modules

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `spaces` | `array<int, class-string>` | `[]` | no | List of `ChatSpaceProvider` FQCNs to register. |
| `default_space` | class-string | `Chatom\Spaces\Internal\DefaultSpaceProvider` | no | Provider used when a call omits a space. |

### `migrations` — generated per-space migration output

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `migrations.path` | `?string` | `null` → `database_path('migrations')` | no | Output directory for `SpaceMigrationGenerator` (`chatom:space:migrations`). |

### `extra_data` — the JSONB escape hatch

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `extra_data.enabled` | bool | `true` | yes — space feature flag `extra_data` | Whether migrations add the `extra_data` JSONB escape-hatch column. |

### `messages` — message body limits

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `messages.max_length` | int (characters) | `4000` | yes — `Space::settings()` | Max derived plaintext body length (`0` disables). |
| `messages.max_nodes` | int | `5000` | no | DoS ceiling on document node count during content-document validation. |
| `messages.max_content_bytes` | int (bytes) | `65536` | no | DoS ceiling on serialized document size. |
| `messages.max_depth` | int | `64` | no | Max nesting depth of a message-document; mirrors the client-side ceiling. |

### `content_filters` — cheap synchronous filtering

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `content_filters.blocklist` | `array<int, string>` | `[]` | no | Case-insensitive substrings that reject a message body (`422`). Heavier automoderation is a driver concern, not a config flag. |

### `pipeline.send_message` — the message send pipeline

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `pipeline.send_message` | `array<int, class-string>` | ordered list of pipe classes run by `MessageService::send` | yes — `Space::pipes()` appends, `Space::pipeline()` replaces | The ordered pipeline stages a message is validated and persisted through. See the [Configuration guide](/guide/configuration#pipeline-send-message-the-message-send-pipeline) for the full stage table. |

### `channel_types` — typed presets (override surface)

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `channel_types` | map string→array | `[]` (layered over the `messaging`/`team`/`support` presets) | partially — `Space::channelTypes()` narrows the allowed set; it cannot rewrite a type's definition | Override an existing preset wholesale or register a new channel type. Arrays only, hydrated via `ChannelTypeDefinition::fromArray` — config-cache safe. |

### `nodes` — document node registry

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `nodes` | map string→array | `[]` (layered over the built-in presets) | no | Allow-list of content-document node types — the write boundary for rich content. Scalars and FQCN strings only. |

### `idempotency` — action deduplication window

| Key | Type | Default | Env | Per-space | Purpose |
| --- | --- | --- | --- | --- | --- |
| `idempotency.store` | `?string` | `null` → default cache store | `CHATOM_IDEMPOTENCY_STORE` | no | Legacy cache store key. It is not the completion authority for `message.send` or `extension.act`. |
| `idempotency.ttl` | int (seconds) | `600` | `CHATOM_IDEMPOTENCY_TTL` | no | Legacy host setting. It does not expire a receipt, free a client key, or change a stored fingerprint. Receipt retention has no TTL. |

## Companion-package config

Attachment storage limits, webhook delivery, and presence backends each ship their own config file in their own package rather than `chatom.php` — chatom core only owns the `drivers.*` axis that selects the transport (see [Drivers reference](/reference/drivers)). If you have `chatom-attachments`, `chatom-delivery`, or a dedicated presence package installed, consult that package's own configuration reference for its keys — they are not part of chatom-core's `config('chatom.*')` surface.

## Forum space — `config/chatom-forum.php`

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `forum.space` | string | `forum` | no | Single source of the forum space name; the provider, per-space models and every side-table migration read it. |
| `forum.channel_type` | string | `forum_topic` | no | Channel-type name the forum package registers on the core `channel_types` override surface. |
| `forum.creator_role` | string | `member` | no | Seat role granted to a new topic's author — the create gate is pure grant logic against this role. |
| `forum.forum_mode` | string | `flat` | no | Default mode for a newly created topic. |
| `forum.forum_modes` | `array<int, string>` | `['flat', 'flat_with_reply_refs']` | no | Closed set of allowed `forum_mode` values; an unknown value is rejected (`422`). |
| `forum.moderation.default_trust_level` | int | `100` | no | Base trust level assigned to an unseeded member; permissive by default so a forum post behaves like an ordinary message until a host raises a threshold. |
| `forum.moderation.content_limits.below_trust_level` | int | `10` | no | Trust-level threshold below which the post-content caps below activate; above it the gate never fires. |
| `forum.moderation.content_limits.max_links` | `?int` | `null` (cap off) | no | Max links allowed in a post from a member below the threshold. |
| `forum.moderation.content_limits.max_mentions` | `?int` | `null` (cap off) | no | Max mentions allowed in a post from a member below the threshold. |

## Voice space — `config/chatom-voice-message.php`

| Key | Type | Default | Per-space | Purpose |
| --- | --- | --- | --- | --- |
| `voice.waveform.peaks` | int | `64` | no | Number of envelope buckets computed for a voice attachment's waveform metadata. |
| `voice.waveform.max_seconds` | int (seconds) | `300` | no | Decoding ceiling that bounds memory use on a long clip. |

## How chatom config works

These are structural rules the config tree is built to, not stylistic preferences — breaking them breaks a consumer's install, not just the code style.

::: warning `mergeConfigFrom` only merges first-level keys
Laravel's package config merge is shallow: it merges root keys of `chatom.*`, never keys nested inside them. If a consumer's published `config/chatom.php` predates a new nested key the package added, `config()` returns `null` for it — reading it raw would throw or silently misbehave. This is why every reader of a nested key in `Chatom\Configuration\Config` carries an inline default identical to the shipped config value; the inline default is what actually protects an out-of-date published file, not the package's own default.
:::

::: warning Partial overrides on nested array keys lose data
A handful of root keys hold an array a consumer typically edits *by one entry* — `table_names`, `models`, `drivers`, `presence`, `pagination`. `mergeConfigFrom`'s shallow merge does not help here either: if you republish only part of one of these arrays, the missing entries are gone, not defaulted. Three of them (`table_names`, `models`, `drivers`) have a space-level override method (`Space::tables()`, `Space::models()`, `Space::drivers()`) that sidesteps the problem entirely — override through the space, not by hand-editing a partial array. For the other two (`presence`, `pagination`), which have no space override, if you need to change one entry you must copy the whole array.
:::

::: warning config-cache safety: scalars, arrays and FQCN strings only
Closures and objects cannot be serialized by `config:cache`. Every chatom config value is a scalar, a string, an array, or a class-string — this is *why* spaces, channel types, nodes, id strategies and pipeline stages are declared as FQCN strings and arrays rather than fluent objects: it lets the whole config tree run under `config:cache` in production without losing behaviour.
:::

::: tip `env()` only inside config files
Calling `env()` outside a config file returns `null` once the config is cached — chatom's own source never does this; every `env()` call lives in `config/chatom.php`, `config/chatom-forum.php` or `config/chatom-voice-message.php`. Do the same in your own config edits.
:::

::: tip Space-override precedence: space value first, else global
Wherever a key is per-space overridable, the resolution order is always **space override, then global config** (`space-override ?? global`) — a space that sets nothing falls straight through to the value documented in the tables above.
:::

Always read chatom config through the typed `Chatom\Configuration\Config` facade (`Config::routePrefix()`, `Config::model('message')`, `Config::driver('broadcast')`, …) rather than raw `config('chatom.*')` calls in your own extension code — one place owns the key names and return types.

## Per-space override axis

Per-space overridability is a property of the *reader*, not the key — a `Space` doesn't blanket-cover the config tree, it exposes typed overrides along specific axes, and a key becomes space-dependent exactly where its reader goes through `Space`.

| Axis | Space mechanism | Keys it shadows | Notes |
| --- | --- | --- | --- |
| Tables | `Space::tables(array $map)` | `table_names.*` | The space isolation mechanism itself. |
| Models | `Space::models(array $map)` | `models.*` | Swap a model without forking the package. |
| Id strategy | `Space::idStrategy(string)` | `ids.default` | Shapes the primary/foreign keys of the space's own tables. |
| Drivers | `Space::driver()` / `Space::drivers()` | `drivers.*` | Wired for `broadcast`, `search`, `storage`, `push`; **not** for `presence`. |
| Channel types | `Space::channelTypes(array $keys)` | `channel_types` | Narrows the allowed set only — does not rewrite a type's definition. |
| Pipeline | `Space::pipes()` appends, `Space::pipeline()` replaces | `pipeline.send_message` | Prefer appending (`extra_pipes` / `pipes()`) over replacing wholesale. |
| Arbitrary setting | `Space::setting()` / `Space::settings()`, read via `Space::settingValue()` | any key in the closed list below | `messages.max_length`, `attachments.allowed_types`, `attachments.max_size`, `slow_mode`. |
| Policies | `Space::policies(array $map)` | no config key — space-only surface | — |
| Feature flags | `Space::features(array $flags)` / `Space::feature()` | `extra_data.enabled` and space-only flags | — |
| Table prefix, host, members, resource | `tablePrefix()`, `host()`, `members()`, `resource()` | no config key — space-only surface | — |

**What a space cannot override, and why:**

- **Routing** (`route.*`) — routes register once per application; the space arrives as a request parameter, not a route-time choice.
- **Actor resolution** (`user.*`) — the actor resolves *before* the space is known; it's an input to middleware, not a space property.
- **The id-strategy registry** (`ids.strategies`), **nodes registry** (`nodes`), **space list** (`spaces`), **default space** (`default_space`) — a space cannot override the registry it is itself a member of.
- **Document ceilings** (`messages.max_nodes`, `messages.max_content_bytes`, `messages.max_depth`) and the **idempotency window** (`idempotency.*`) — these are DoS-protection ceilings, not behaviour knobs; raising them at the space level would weaken protection for the whole application, not just that space.
- **Pagination** (`pagination.*`) — part of the wire contract; per-space variance would be observable as inconsistent API behaviour.

::: warning Space-only settings must be declared, not merely readable
`Space::settingValue($key, $default)` falls back to `config("chatom.{$key}")` when the space has no override — which means it will silently resolve *any* string, declared or not. Only rely on the closed list above; don't invent a space setting key that has no matching global config entry unless you intend it to read `null` by design.
:::

## Compilation and freeze

`config/chatom.php` is compiler **input**. At boot, `ConfigurationCompiler` validates the array and publishes one `RuntimeDefinitions` snapshot (space / channel-type / extension registries plus a SHA-256 digest). Core top-level keys are closed; a key such as `acme.widget` is an open namespaced extension bag. Closures are forbidden — they cannot survive `php artisan config:cache`. Compilation does not open a database; schema/connectivity checks belong to a later doctor path.

After freeze, mutating a compiled `Space` throws `FrozenDefinitionException`. Changing `config()` later does not rewrite the snapshot; that is a new configuration generation.

`Space::aliasOf($id)` names an explicit shared storage boundary. Two space ids that resolve to the same `connection` + `channels`/`members`/`messages` tables without an alias fail closed (`SharedStorageException`). Distinct named connections with the same table names are independent.

## See also

- [Configuration guide](/guide/configuration) — narrative walkthrough with `.env` examples
- [Drivers reference](/reference/drivers) — broadcast / storage / search / push / presence contracts
- [Public API surface](/reference/public-surface)
- [SemVer policy](/reference/semver-policy)
