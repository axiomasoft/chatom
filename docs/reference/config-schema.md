---
title: Config schema reference
description: Every chatom configuration key — type, default, allowed range and purpose — plus the rules that govern how chatom config behaves.
outline: [2, 3]
---

# Config schema reference

A complete inventory of the keys chatom and its attachments, webhooks, forum and voice-message companions publish in their configuration files. For the narrative walkthrough with examples see the [Configuration guide](/reference/configuration); for the driver contracts behind `drivers.*` see the [Drivers reference](/reference/drivers).

[[toc]]

## Compiled configuration

Chatom compiles registered typed configuration sections at application boot and reports invalid values and unknown keys together, sorted by key path. Unknown keys may include a spelling suggestion. Core and registered companion roots have closed schemas; runtime consumers use immutable settings rather than raw configuration reads. The only raw reads are the companion model maps that service providers copy into `chatom.models` during registration, before compilation.

`php artisan chatom:optimize` writes compiled definitions to `bootstrap/cache/chatom.php`; Laravel's `php artisan optimize` also runs this command. The fingerprint includes raw configuration roots, section classes and compilation context. The fingerprint also covers the installed chatom package versions and the database connection identities. A mismatched fingerprint, or a cache that no longer decodes against the installed code, causes recompilation on every boot, so run `chatom:optimize` after each package update and with the production environment's configuration. The cache file is written with the process umask, so the web server may run as a different user. `php artisan chatom:clear` removes this cache and is included in `php artisan optimize:clear`.

Values must be scalar arrays suitable for Laravel configuration caching. Compiled settings preserve their complete state through promoted constructors; unsupported values are refused, never silently discarded. For tests that change configuration after boot, use `Chatom\Configuration\Testing\ChatomConfig` as described in the [configuration guide](/reference/configuration).

## Safety

Numeric settings have inclusive bounds. Invalid numbers cause `InvalidConfigurationException`: they are not silently clamped, and `0` does not disable safety limits. The only way to lift message or attachment limits is the corresponding explicit `unsafe_unbounded` flag, default `false`.

| Key | Range | Lift with |
| --- | --- | --- |
| `chatom.messages.max_length` | 1..100000 | `chatom.messages.unsafe_unbounded` |
| `chatom.messages.max_nodes` | 1..100000 | same message flag |
| `chatom.messages.max_content_bytes` | 256..16777216 | same message flag |
| `chatom.messages.max_depth` | 1..64 | same message flag |
| `chatom.pagination.default_limit`, `max_limit` | 1..1000; default ≤ max | — |
| `chatom.presence.heartbeat_ttl` | 1..3600 seconds | — |
| `chatom.presence.typing_ttl` | 1..600 seconds | — |
| `chatom-webhooks.timeout` | 1..120 seconds | — |
| `chatom-webhooks.lease_seconds` | 2..3600 seconds; greater than timeout | — |
| `chatom-webhooks.max_attempts` | 1..100 | — |
| `chatom-webhooks.backoff` | nonempty list; each 1..86400 seconds | — |
| `chatom-webhooks.disable_after_failures` | 1..1000 | — |
| `chatom-webhooks.retention_days` | 1..3650 | — |
| `chatom-webhooks.replay_window_seconds` | 1..3600 | — |
| `chatom-webhooks.rotation_window_seconds` | 60..2592000 | — |
| `chatom-webhooks.max_redirects` | 0..10; 0 is strictest | — |
| `chatom-webhooks.max_body_bytes` | 1024..16777216 | — |
| `chatom-attachments.max_size.<default\|type>` | 1..10737418240 bytes | `chatom-attachments.unsafe_unbounded` |
| `chatom-voice-message.probe.timeout_seconds` | 0.05..15.0 | — |
| `chatom-voice-message.waveform.peaks` | 1..1024 | — |
| `chatom-voice-message.waveform.max_seconds` | 1..300 | — |
| `chatom-forum.moderation.default_trust_level` | 0..1000 | — |
| `chatom-forum.moderation.content_limits.below_trust_level` | 0..1000 | — |

The two nullable numeric forum policies are deliberate exceptions, not safety-limit switches: `moderation.content_limits.max_links` / `max_mentions` (`null` disables that policy check). Their numeric values remain bounded to 0..1000.

Space overrides are validated too: `messages.max_length` must be an integer in 1..100000 and `slow_mode` an integer in 0..86400 seconds (0 means no slow-mode policy). Core collects errors across all spaces at compilation with paths such as `spaces.forum.settings.messages.max_length`. Attachments validates its own size maps and allowed-type lists when reading an override, with `spaces.<id>.settings.attachments.*` paths; core does not know companion keys. Unsafe flags do not permit malformed or out-of-range overrides.

In production, any enabled unsafe flag prevents compilation unless `chatom.unsafe.allow_in_production` is explicitly `true`. Its environment variable is `CHATOM_ALLOW_UNSAFE`; set it before configuration caching. This override accepts the risk, it does not hide it: `php artisan chatom:doctor` emits one `CFG-UNSAFE-001` warning per enabled unsafe path. Local environments permit unsafe flags but still report them. Keep these flags off unless accepting unbounded input is intentional.

The tables below are generated by `scripts/generate-config-schema.php` from registered sections. Run `composer test:config-schema` to check them. The architecture gate also checks numeric maps, so attachment size bounds cannot bypass the safe-defaults rules.

<!-- config-schema:begin -->

## Attachments — `config/chatom-attachments.php`

| Key | Type | Default | Range / values | Purpose |
| --- | --- | --- | --- | --- |
| `chatom-attachments.allowed_types` | `list<string>` | `[]` | image, document, voice, video | Allow-list of MediaKind values; empty allows every type. |
| `chatom-attachments.disk` | `?string` | `null` |  | Filesystem disk for attachment binaries; null uses the application default disk. |
| `chatom-attachments.max_size` | `map<string,int>` | `{"default":26214400}` | 1..10737418240 | Maximum upload size in bytes per attachment type, plus the required default entry. |
| `chatom-attachments.unsafe_unbounded` | `bool` | `false` | unsafe | Lift every attachment size limit. Unsafe: production requires chatom.unsafe.allow_in_production. |

## Core — `config/chatom.php`

| Key | Type | Default | Range / values | Purpose |
| --- | --- | --- | --- | --- |
| `chatom.actors.guard` | `?string` | `null` |  | Laravel auth guard used by the built-in user actor provider; null uses the default guard. |
| `chatom.actors.include_default_user_provider` | `bool` | `true` |  | Automatically append the built-in user actor provider when no configured provider handles the default user actor-kind. |
| `chatom.actors.providers` | `list<class-string>` | `["Chatom\\Actors\\Internal\\Providers\\EloquentUserProvider"]` |  | ActorProvider classes, one per stable actor type. |
| `chatom.actors.user_model` | `?class-string` | `null` |  | Model of the built-in user actor provider; null falls back to auth.providers.users.model. |
| `chatom.audit.destination` | `string` | `"core.database"` |  | Pinned AuditSinkDefinition ID; core.database uses the explicitly idempotent configured audit recorder. |
| `chatom.audit.enabled` | `bool` | `true` |  | Required first-party audit intents. Disabled creates no audit obligation. |
| `chatom.broadcasting.echo_connection` | `?string` | `null` |  | Named Laravel broadcasting connection passed to ->via() by the echo broadcast driver; null uses the default broadcasting connection. |
| `chatom.broadcasting.max_payload_bytes` | `int` | `8192` | 1024..1048576 | Largest serialized realtime envelope in bytes; message.created and message.updated drop content, then body, and set partial when they exceed it. |
| `chatom.broadcasting.redis_connection` | `?string` | `null` |  | Named Laravel Redis connection used by the redis broadcast driver; null uses the default Redis connection. |
| `chatom.channel_types` | `map` | `[]` |  | Channel type definitions that override or extend the built-in presets, keyed by type name. |
| `chatom.content_filters.blocklist` | `list<string>` | `[]` |  | Case-insensitive substrings that reject a message body. |
| `chatom.default_space` | `class-string` | `"Chatom\\Spaces\\Internal\\DefaultSpaceProvider"` |  | ChatSpaceProvider of the default space; null keeps the built-in provider. |
| `chatom.drivers.broadcast` | `string` | `"null"` |  | Broadcast driver name; null disables realtime broadcasting. |
| `chatom.drivers.presence` | `string` | `"array"` |  | Presence store driver name. |
| `chatom.drivers.push` | `string` | `"null"` |  | Push notification driver name; null disables push. |
| `chatom.drivers.search` | `string` | `"null"` |  | Search driver name; null disables search. |
| `chatom.drivers.storage` | `string` | `"null"` |  | File storage driver name; null disables binary storage. |
| `chatom.extra_data.enabled` | `bool` | `true` |  | Create and expose the extra_data column; false omits it from new installs. |
| `chatom.http.space_selector` | `class-string` | `"Chatom\\Spaces\\Internal\\InputSpaceSelector"` |  | SpaceSelector class that picks the space of an HTTP request; null keeps the built-in `space` input. An unknown space id answers 404, never the default space. |
| `chatom.ids.default` | `enum` | `"uuid7"` | uuid7, ulid, bigint | Primary key strategy of the default space; recorded at first migration. |
| `chatom.messages.max_content_bytes` | `int` | `65536` | 256..16777216 | Maximum JSON-encoded content size in bytes (also the HTTP edge rule). |
| `chatom.messages.max_depth` | `int` | `64` | 1..64 | Maximum nesting depth of a message-document (the frontend renders at most 64). |
| `chatom.messages.max_length` | `int` | `4000` | 1..100000 | Maximum derived plain-text body length (characters). |
| `chatom.messages.max_nodes` | `int` | `5000` | 1..100000 | Maximum number of nodes in a message-document (checked before the deep walk). |
| `chatom.messages.unsafe_unbounded` | `bool` | `false` | unsafe | Disable every message limit above. Unsafe: production requires chatom.unsafe.allow_in_production. |
| `chatom.migrations.path` | `?string` | `null` |  | Directory for migrations generated by chatom:schema:sync; null uses database/migrations/chatom. |
| `chatom.models` | `map<string,string>` | `{"channel":"Chatom\\Channels\\Internal\\Models\\DefaultChannel","member":"Chatom\\Members\\Internal\\Models\\DefaultChannelMember","message":"Chatom\\Messages\\Internal\\Models\\DefaultMessage","reaction":"Chatom\\Reactions\\Internal\\Models\\DefaultReaction","pin":"Chatom\\Pins\\Internal\\Models\\DefaultPin","mention":"Chatom\\Mentions\\Internal\\Models\\DefaultMention","receipt":"Chatom\\Operations\\Internal\\Models\\IdempotencyReceipt","outbox":"Chatom\\Outbox\\Internal\\Models\\OutboxMessage"}` |  | Default-space model overrides, keyed by singular entity (e.g. message => App\Models\ChatMessage); unlisted entities keep the built-in models. |
| `chatom.operations.audit_recorder` | `class-string` | `"Chatom\\Audit\\Internal\\DatabaseAuditRecorder"` |  | IdempotentAuditSink class; null keeps the built-in database recorder. |
| `chatom.operations.signal_recorder` | `class-string` | `"Chatom\\Telemetry\\Internal\\NullSignalRecorder"` |  | SignalRecorder class for operation telemetry; null keeps the built-in no-op recorder. |
| `chatom.pagination.default_limit` | `int` | `50` | 1..1000 | Page size when a request omits a limit; must not exceed max_limit. |
| `chatom.pagination.max_limit` | `int` | `100` | 1..1000 | Upper bound for a requested page size. |
| `chatom.plugins.disabled` | `list<string>` | `[]` |  | Plugin ids to leave out of the plugin graph, e.g. ["chatom.poll"]; an unknown id fails the compile. |
| `chatom.presence.cache_store` | `?string` | `null` |  | Named Laravel cache store used by the cache presence driver; null uses the default cache store. |
| `chatom.presence.heartbeat_ttl` | `int` | `30` | 1..3600 | Seconds an actor stays online after a heartbeat. |
| `chatom.presence.redis_connection` | `?string` | `null` |  | Named Laravel Redis connection used by the redis presence driver; null uses the default Redis connection. |
| `chatom.presence.typing_ttl` | `int` | `5` | 1..600 | Seconds a typing indicator lives before it expires. |
| `chatom.push.delivery_mode` | `enum` | `"durable"` | durable | Durable push delivery via the outbox delivery ledger. |
| `chatom.push.destination_revisions` | `map<string,string>` | `[]` |  | Driver key to semantic destination revision. Bump when the destination changes; exclude credentials and operational settings. Default revision is 1. |
| `chatom.route.core_enabled` | `bool` | `true` |  | Expose core REST and optional core endpoints. Feature routes remain independent. Rebuild config, definitions and routes and restart workers after changes. |
| `chatom.route.disabled_groups` | `list<string>` | `[]` |  | Installed typed feature route group IDs to disable; disabled plugins remain valid catalog entries. Remove entries when uninstalling packages. Rebuild caches and restart workers. |
| `chatom.route.enabled` | `bool` | `true` |  | Register core, plugin and optional endpoint REST routes. Env: CHATOM_ROUTES. Disable for GraphQL or CLI hosts; domain operations and commands stay available. Rebuild route:cache after a change. |
| `chatom.route.endpoints` | `list<string>` | `[]` | presence, typing, search | Optional HTTP endpoint groups to expose: presence, typing, search. Their routes load only when listed. Rebuild route:cache after a change. |
| `chatom.route.middleware` | `list<string>` | `["api"]` |  | Middleware applied to every chatom route before chatom.user. |
| `chatom.route.prefix` | `string` | `"api/v1/chatom"` |  | URL prefix for every chatom route. |
| `chatom.search_projection.destination` | `?string` | `null` |  | Opt-in external Forum projection destination; requires a SearchProjectionDefinition. Independent of the read-only search driver. |
| `chatom.search_projection.generation` | `int` | `1` | 1..9223372036854775807 | Monotonic destination index incarnation; never reuse an earlier generation. |
| `chatom.spaces` | `list<class-string>` | `[]` |  | Additional ChatSpaceProvider classes to register. |
| `chatom.table_names` | `map<string,string>` | `[]` |  | Default-space table name overrides, keyed by logical table name (plural, e.g. channels => chat_channels); unlisted tables keep the chatom_ prefix (chatom_channels). |
| `chatom.tenancy.context` | `class-string` | `"Chatom\\Spaces\\Internal\\NullTenantContext"` |  | TenantContext class that reports the tenant the host tenancy library has initialized; null keeps the built-in no-tenancy context. |
| `chatom.unsafe.allow_in_production` | `bool` | `false` |  | Accept settings that switch safety limits off (unsafe_unbounded) in production. |
| `chatom.wire.app_id` | `string` | `"laravel"` |  | CloudEvents source application id; defaults to the slug of app.name. |

## Forum — `config/chatom-forum.php`

| Key | Type | Default | Range / values | Purpose |
| --- | --- | --- | --- | --- |
| `chatom-forum.channel_type` | `string` | `"forum_topic"` |  | Channel type the forum registers for topics. |
| `chatom-forum.connection` | `?string` | `null` |  | Database connection for forum tables; null follows database.default. |
| `chatom-forum.creator_role` | `enum` | `"member"` | owner, moderator, member, guest | Member role a topic author is seated with; the CreateTopic grant is checked against it. |
| `chatom-forum.features` | `array` | `[]` |  | Feature switches of the forum space over its defaults (reactions, threads, pins; attachments when a model is bound). |
| `chatom-forum.forum_mode` | `enum` | `"flat"` | flat, flat_with_reply_refs | Default mode of new topics. |
| `chatom-forum.forum_modes` | `list<string>` | `["flat","flat_with_reply_refs"]` | flat, flat_with_reply_refs | Topic modes a client may choose. |
| `chatom-forum.http.profile` | `enum` | `"standard-ui"` | standard-ui, headless | standard-ui requires core message/read/reaction endpoints. Explicit headless profile requires host-owned protected post adapters. |
| `chatom-forum.models` | `map<string,string>` | `[]` |  | Host models added to the forum space, keyed by entity (e.g. attachment => App\Chatom\Models\ForumAttachment); scaffold them with chatom:make-space --entities-only. |
| `chatom-forum.moderation.content_limits.below_trust_level` | `int` | `10` | 0..1000 | Members below this trust level are subject to the content limits. |
| `chatom-forum.moderation.content_limits.max_links` | `?int` | `null` | 0..1000 | Maximum links per post for members below the trust threshold; null disables the check. |
| `chatom-forum.moderation.content_limits.max_mentions` | `?int` | `null` | 0..1000 | Maximum mentions per post for members below the trust threshold; null disables the check. |
| `chatom-forum.moderation.default_trust_level` | `int` | `100` | 0..1000 | Trust level of a member without a stored trust row. |
| `chatom-forum.space` | `string` | `"forum"` |  | Dedicated space the forum owns; must not be default. |

## Voice-message — `config/chatom-voice-message.php`

| Key | Type | Default | Range / values | Purpose |
| --- | --- | --- | --- | --- |
| `chatom-voice-message.probe.max_bytes` | `int` | `26214400` | 1..9223372036854775807 | Maximum bytes accepted by the local audio probe. |
| `chatom-voice-message.probe.timeout_seconds` | `float` | `15` | 0.05..15 | Timeout of the media probe in seconds. |
| `chatom-voice-message.waveform.max_seconds` | `int` | `300` | 1..300 | Seconds of audio decoded for the waveform envelope. |
| `chatom-voice-message.waveform.peaks` | `int` | `64` | 1..1024 | Number of peak buckets in the stored waveform envelope. |

## Webhooks — `config/chatom-webhooks.php`

| Key | Type | Default | Range / values | Purpose |
| --- | --- | --- | --- | --- |
| `chatom-webhooks.backoff` | `list<int>` | `[10,30,60,300]` | 1..86400 | Retry delays in seconds by failed attempt; the last entry repeats. |
| `chatom-webhooks.disable_after_failures` | `int` | `10` | 1..1000 | Consecutive endpoint failures that deactivate the endpoint. |
| `chatom-webhooks.egress.profiles` | `map` | `[]` |  | Named operator-managed private egress profiles; public is implicit and reserved. |
| `chatom-webhooks.lease_seconds` | `int` | `40` | 2..3600 | Seconds a worker holds a delivery lease; must exceed timeout. |
| `chatom-webhooks.max_attempts` | `int` | `5` | 1..100 | Delivery attempts before a delivery is marked dead. |
| `chatom-webhooks.max_body_bytes` | `int` | `262144` | 1024..16777216 | Largest request body sent; larger deliveries are suppressed as payload_too_large. |
| `chatom-webhooks.max_redirects` | `int` | `0` | 0..10 | Same-origin 307/308 redirects followed per delivery; 0 follows none. |
| `chatom-webhooks.models` | `map<string,string>` | `{"webhook_endpoint":"Chatom\\Webhooks\\Models\\Internal\\WebhookEndpoint","webhook_delivery":"Chatom\\Webhooks\\Models\\Internal\\WebhookDelivery"}` |  | Webhook model overrides; replacing them is not supported. |
| `chatom-webhooks.replay_window_seconds` | `int` | `300` | 1..3600 | Accepted signature timestamp skew in seconds. |
| `chatom-webhooks.retention_days` | `int` | `30` | 1..3650 | Days before dispatched outbox rows and terminal deliveries are pruned. |
| `chatom-webhooks.rotation_window_seconds` | `int` | `86400` | 60..2592000 | Seconds the previous signing secret stays valid after rotation. |
| `chatom-webhooks.timeout` | `int` | `10` | 1..120 | HTTP timeout in seconds of one delivery request. |

<!-- config-schema:end -->
