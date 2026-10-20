---
title: Upgrading
description: Upgrading to chatom 1.0 from 0.5, and the upgrade policy within 1.x.
---

# Upgrading

This page covers the upgrade to `1.0` from `0.5.0`, the last pre-1.0 release, and from `1.0.0-rc.1`, the interim
build of the main branch that was never tagged. Releases before `0.5.0` were internal and are not covered. The full list of changes is in the [CHANGELOG](https://github.com/axiomasoft/chatom/blob/main/CHANGELOG.md).

## Within 1.x

A minor or patch release needs no code, config, schema or wire change. After every update of any chatom package:

```bash
php artisan chatom:schema:sync   # writes migration files for your non-default spaces, if any
php artisan migrate
php artisan chatom:optimize      # or php artisan optimize
```

A cache written by another package version is ignored and recompiled on every boot until you run
`chatom:optimize`. Install all chatom packages of one application at the same version; they are released in
lockstep. Deprecations follow the [deprecation policy](/reference/semver-policy#deprecation-policy).

## From 1.0.0-rc.1 to 1.0

The `1.0.0-rc.1` build is the only documented starting point other than `0.5`. The compatibility promise starts at
`1.0.0`; this is the one documented transition from that build.

<!-- generated:upgrade-map:start -->

### Changes from `1.0.0-rc.1`

This section is generated from the API transition map. It lists every supported type, member, package, configuration key, command and wire surface that differs between `1.0.0-rc.1` and `1.0`; internal types are not listed.

#### Added types

| Type |
| --- |
| `Chatom\Agents\Triggers\TextMentionTrigger` |
| `Chatom\Attributes\SpiKind` |
| `Chatom\Events\Contracts\EventEnvelopeFactory` |
| `Chatom\Http\Enums\EndpointGroup` |
| `Chatom\Messages\Contracts\RejectionReason` |
| `Chatom\Messages\Data\SearchQuery` |
| `Chatom\Messages\Data\SearchResult` |
| `Chatom\Messages\Enums\RejectionCode` |
| `Chatom\Messages\MessageVisibility` |
| `Chatom\Operations\Pipeline\CoreStages` |
| `Chatom\Plugins\Enums\DriverKind` |
| `Chatom\Realtime\Contracts\ChannelNamer` |
| `Chatom\Repair\Contracts\EnumeratesProjectionTargets` |
| `Chatom\Repair\Data\ScanPage` |
| `Chatom\Spaces\Concerns\CapturesTenantContext` |
| `Chatom\Spaces\Contracts\SpaceSelector` |
| `Chatom\Spaces\Contracts\TenantContext` |
| `Chatom\Spaces\Data\TenantKey` |
| `Chatom\Spaces\Exceptions\TenantContextMismatchException` |
| `Chatom\Storage\Contracts\MediaProbe` |
| `Chatom\Storage\Contracts\MessageFileSource` |
| `Chatom\Storage\Data\FileReference` |
| `Chatom\Storage\Data\MediaProbeResult` |
| `Chatom\Storage\Enums\MediaKind` |

#### Changed types

| Type |
| --- |
| `Chatom\Agents\Triggers\MentionTrigger` |
| `Chatom\Attachments\AttachmentsServiceProvider` |
| `Chatom\Attachments\Data\AttachmentData` |
| `Chatom\Attributes\Spi` |
| `Chatom\Capabilities\Enums\Capability` |
| `Chatom\Configuration\Data\CompileContext` |
| `Chatom\Documents\Data\MessageDocument` |
| `Chatom\Events\EventEnvelope` |
| `Chatom\Events\EventFamily` |
| `Chatom\Forum\ForumPlugin` |
| `Chatom\Forum\ForumServiceProvider` |
| `Chatom\Forum\ForumSpaceProvider` |
| `Chatom\Messages\Contracts\MessageContributor` |
| `Chatom\Messages\Contracts\SearchDriver` |
| `Chatom\Messages\Exceptions\MessageRejectedException` |
| `Chatom\Notifications\Contracts\PushDriver` |
| `Chatom\Operations\Pipeline\OperationContext` |
| `Chatom\Outbox\OutboxWriter` |
| `Chatom\Plugins\PluginManifest` |
| `Chatom\Plugins\PluginRegistrar` |
| `Chatom\Plugins\Plugins` |
| `Chatom\Poll\PollServiceProvider` |
| `Chatom\Realtime\Contracts\BroadcastDriver` |
| `Chatom\VoiceMessage\Exceptions\MediaProbeUnavailableException` |
| `Chatom\VoiceMessage\VoiceMessagePlugin` |
| `Chatom\VoiceMessage\VoiceMessageServiceProvider` |
| `Chatom\Webhooks\Contracts\WebhookSecretStore` |
| `Chatom\Webhooks\Enums\WebhookEvent` |
| `Chatom\Webhooks\WebhooksServiceProvider` |

#### Moved or renamed types

| Type |
| --- |
| `Chatom\Storage\Contracts\DriverFactory` → `Chatom\Plugins\Contracts\DriverFactory` |
| `Chatom\Support\Models\Concerns\HasChatomKey` → `Chatom\Spaces\Models\Concerns\HasChatomKey` |
| `Chatom\Support\Models\Concerns\ResolvesConfiguredModel` → `Chatom\Spaces\Models\Concerns\ResolvesConfiguredModel` |
| `Chatom\Testkit\StagedAttachment` → `Chatom\Attachments\Testing\StagedAttachment` |
| `Chatom\VoiceMessage\Testing\FakeAttachmentProbe` → `Chatom\VoiceMessage\Testing\FakeMediaProbe` |

#### Closed or removed types

| Type |
| --- |
| `Chatom\Attachments\Contracts\AttachmentProbe` → removed |
| `Chatom\Attachments\Enums\AttachmentType` → removed |
| `Chatom\Broadcasting\BroadcastingPlugin` → closed (internal) |
| `Chatom\Broadcasting\BroadcastingServiceProvider` → removed |
| `Chatom\Outbox\OutboxRelay` → closed (internal) |
| `Chatom\Presence\PresencePlugin` → closed (internal) |
| `Chatom\Presence\PresenceServiceProvider` → removed |
| `Chatom\Search\SearchPlugin` → closed (internal) |
| `Chatom\Search\SearchServiceProvider` → removed |

#### Members

| Type | Member | Change |
| --- | --- | --- |
| `Chatom\Actors\Data\ActorRef` | `constants.TYPE_PATTERN` | added |
| `Chatom\Agents\Contracts\AgentTrigger` | `methods.invocationKey` | added |
| `Chatom\Agents\Contracts\AgentTrigger` | `methods.withInvocation` | added |
| `Chatom\ChatomServiceProvider` | `constants.CONFIG_SECTIONS` | changed |
| `Chatom\Configuration\Data\RouteSettings` | `methods.__construct` | changed |
| `Chatom\Configuration\Data\RouteSettings` | `properties.enabled` | added |
| `Chatom\Configuration\Data\RouteSettings` | `properties.endpoints` | added |
| `Chatom\Errors\Enums\ErrorCode` | `cases.RepairScanUnsupported` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.mayView` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.viewableChannelIds` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.visibleChannelOrFail` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.visibleMessageOrFail` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.visibleOrFail` | added |
| `Chatom\Messages\Contracts\MessagePipeData` | `methods.parentId` | added |
| `Chatom\Messages\Data\MessageView` | `methods.__construct` | changed |
| `Chatom\Messages\Data\MessageView` | `properties.attachments` | added |
| `Chatom\Messages\Data\MessageView` | `properties.threadRoot` | added |
| `Chatom\Outbox\Enums\OutboxEvent` | `cases.MessageHidden` | added |
| `Chatom\Outbox\Enums\OutboxEvent` | `cases.MessageRestored` | added |
| `Chatom\Schema\Data\SchemaSpace` | `methods.__construct` | changed |
| `Chatom\Schema\Data\SchemaSpace` | `methods.feature` | added |
| `Chatom\Schema\Data\SchemaSpace` | `properties.features` | added |
| `Chatom\Schema\Exceptions\SchemaStateException` | `methods.componentUnavailable` | added |
| `Chatom\Telemetry\Enums\ProjectionCode` | `cases.ThreadRoot` | added |
| `Chatom\Testkit\Contracts\HandlerContractTestCase` | `methods.unauthorizedCallerCanViewChannel` | added |
| `Chatom\Testkit\PackageTestCase` | `methods.tearDownInteractsWithMigrations` | added |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.a_text_mention_triggers_only_by_explicit_opt_in_and_only_as_a_whole_token` | added |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.an_unmentioned_bot_stays_silent_and_a_mention_is_an_actor_ref_not_an_id_or_text` | added |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.an_unmentioned_bot_stays_silent_and_typed_ids_do_not_prefix_match` | removed |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.mention` | added |

#### Composer packages and providers

| Owner | Key | Change | Value in 1.0 |
| --- | --- | --- | --- |
| `attachments` | `composer` | changed | `axiomasoft/chatom` |
| `attachments` | `providers` | changed | `Chatom\Attachments\AttachmentsServiceProvider, Chatom\ChatomServiceProvider, Chatom\Forum\ForumServiceProvider, Chatom\Poll\PollServiceProvider, Chatom\VoiceMessage\VoiceMessageServiceProvider, Chatom\Webhooks\WebhooksServiceProvider` |
| `broadcasting` | `composer` | removed |  |
| `broadcasting` | `providers` | removed |  |
| `broadcasting` | `publishTags` | removed |  |
| `core` | `providers` | changed | `Chatom\Attachments\AttachmentsServiceProvider, Chatom\ChatomServiceProvider, Chatom\Forum\ForumServiceProvider, Chatom\Poll\PollServiceProvider, Chatom\VoiceMessage\VoiceMessageServiceProvider, Chatom\Webhooks\WebhooksServiceProvider` |
| `core` | `route:GET channels/{channel}/online` | added | `chatom.presence.online` |
| `core` | `route:GET channels/{channel}/search` | added | `chatom.channels.search` |
| `core` | `route:POST channels/{channel}/typing/start` | added | `chatom.typing.start` |
| `core` | `route:POST channels/{channel}/typing/stop` | added | `chatom.typing.stop` |
| `core` | `route:POST presence/heartbeat` | added | `chatom.presence.heartbeat` |
| `forum` | `composer` | changed | `axiomasoft/chatom` |
| `forum` | `providers` | changed | `Chatom\Attachments\AttachmentsServiceProvider, Chatom\ChatomServiceProvider, Chatom\Forum\ForumServiceProvider, Chatom\Poll\PollServiceProvider, Chatom\VoiceMessage\VoiceMessageServiceProvider, Chatom\Webhooks\WebhooksServiceProvider` |
| `poll` | `composer` | changed | `axiomasoft/chatom` |
| `poll` | `providers` | changed | `Chatom\Attachments\AttachmentsServiceProvider, Chatom\ChatomServiceProvider, Chatom\Forum\ForumServiceProvider, Chatom\Poll\PollServiceProvider, Chatom\VoiceMessage\VoiceMessageServiceProvider, Chatom\Webhooks\WebhooksServiceProvider` |
| `presence` | `composer` | removed |  |
| `presence` | `providers` | removed |  |
| `presence` | `route:GET channels/{channel}/online` | removed |  |
| `presence` | `route:POST channels/{channel}/typing/start` | removed |  |
| `presence` | `route:POST channels/{channel}/typing/stop` | removed |  |
| `presence` | `route:POST presence/heartbeat` | removed |  |
| `search` | `composer` | removed |  |
| `search` | `providers` | removed |  |
| `search` | `route:GET channels/{channel}/search` | removed |  |
| `voice-message` | `composer` | changed | `axiomasoft/chatom` |
| `voice-message` | `providers` | changed | `Chatom\Attachments\AttachmentsServiceProvider, Chatom\ChatomServiceProvider, Chatom\Forum\ForumServiceProvider, Chatom\Poll\PollServiceProvider, Chatom\VoiceMessage\VoiceMessageServiceProvider, Chatom\Webhooks\WebhooksServiceProvider` |
| `webhooks` | `composer` | changed | `axiomasoft/chatom` |
| `webhooks` | `providers` | changed | `Chatom\Attachments\AttachmentsServiceProvider, Chatom\ChatomServiceProvider, Chatom\Forum\ForumServiceProvider, Chatom\Poll\PollServiceProvider, Chatom\VoiceMessage\VoiceMessageServiceProvider, Chatom\Webhooks\WebhooksServiceProvider` |

#### Configuration

| Owner | Key | Change | Value in 1.0 |
| --- | --- | --- | --- |
| `broadcasting` | `chatom-broadcasting.max_payload_bytes` | removed |  |
| `core` | `chatom.broadcasting.max_payload_bytes` | added | `8192` |
| `core` | `chatom.http.space_selector` | added | `null` |
| `core` | `chatom.modules` | added | `chatom.webhooks, chatom.attachments, chatom.poll, chatom.forum, chatom.voice-message` |
| `core` | `chatom.route.enabled` | added | `1` |
| `core` | `chatom.route.endpoints` | added |  |
| `core` | `chatom.tenancy.context` | added | `null` |
| `forum` | `chatom-forum.features` | added |  |
| `forum` | `chatom-forum.models` | added |  |
| `webhooks` | `chatom-webhooks.enabled` | removed |  |
| `webhooks` | `chatom-webhooks.max_redirects` | changed | `0` |

#### Commands

| Owner | Key | Change | Value in 1.0 |
| --- | --- | --- | --- |
| `core` | `chatom:relay` | added | `chatom:relay [options]` |
| `webhooks` | `chatom:redrive` | removed |  |
| `webhooks` | `chatom:relay` | removed |  |
| `webhooks` | `chatom:webhooks:disable` | added | `chatom:webhooks:disable [options] [--] <endpoint>` |
| `webhooks` | `chatom:webhooks:list` | added | `chatom:webhooks:list [options]` |
| `webhooks` | `chatom:webhooks:redrive` | added | `chatom:webhooks:redrive [options]` |
| `webhooks` | `chatom:webhooks:register` | added | `chatom:webhooks:register [options] [--] <url> <events>...` |
| `webhooks` | `chatom:webhooks:retry` | added | `chatom:webhooks:retry [options]` |
| `webhooks` | `chatom:webhooks:rotate` | added | `chatom:webhooks:rotate [options] [--] <endpoint>` |
| `webhooks` | `chatom:webhooks:show` | added | `chatom:webhooks:show [options] [--] <endpoint>` |

#### REST

- invisible private resource 403 -> 404; visible forbidden action stays 403
- thread_root_id in message view/resource/schema/TS
- member targeting ActorRef {type,id}; shorthand = default actor type
- unknown body fields of presence heartbeat/typing/forum flag resolve -> 422
- module error codes in owner schemas, composed by the generator
- message.attachments = core FileReference[] (type,url,size_bytes,name,meta + index)
- presence/typing/search routes load by chatom.route.endpoints (names and URIs unchanged)
- json-schema $id of the presence endpoints urn:chatom:schema:presence:* -> urn:chatom:schema:core:* (bodies unchanged)

#### Events

- realtime chatom.space.{space}.channel.{id} outside default; chatom.tenant.{tenant}. prefix
- message.hidden / message.restored shared families
- webhook 3xx: redirects off; opt-in same-origin 307/308 only

#### JavaScript clients

- mention click callback (actor: ActorRef)
- channelName(channelId, space?, tenant?), userChannelName(actor, tenant?); tenant option/attribute
- UserId aliases -> ActorRef
- @axiomasoft/chatom-attachments/{vue,react} (+ style.css) -> @axiomasoft/chatom/attachments/{vue,react}
- @axiomasoft/chatom-poll/* -> @axiomasoft/chatom/poll/*
- @axiomasoft/chatom-voice-message/* -> @axiomasoft/chatom/voice-message/*
- @axiomasoft/chatom-forum (/vue, /vue/style.css) -> @axiomasoft/chatom/forum (/vue, /vue/style.css)
- client.attachments.upload() -> createAttachmentsClient(client) from @axiomasoft/chatom/attachments
- Vue useAttachments (core ./vue) -> @axiomasoft/chatom/attachments/vue

#### Composer

- axiomasoft/chatom-{attachments,voice-message,poll,webhooks,forum,broadcasting,presence,search,full} removed; code in axiomasoft/chatom
- installing a companion package no longer enables a module: axiomasoft/chatom + chatom.modules

#### Configuration

- Broadcasting/Presence/Search ServiceProvider lines leave bootstrap/providers.php
- config/chatom-broadcasting.php -> chatom.broadcasting.max_payload_bytes (env unchanged)

#### Commands

- chatom:repair + --scan --limit --cursor (fixed cap)
- removing a module with a non-empty queue: drain it first; a job of an inactive module ends without effect

<!-- generated:upgrade-map:end -->

## From 0.5 to 1.0

### Data: start from a fresh database

`1.0` replaces every earlier migration with a new schema baseline built from immutable schema steps. There is no
in-place migration of a `0.5` database. Install `1.0` into a new database (or new tables) and move the data you
need with your own export and import; the [data model](/reference/data-model) lists every table and column.

Choose the id strategy, the table prefix and the table map before the first `migrate`. They are recorded per
space, and a later change is rejected as definition drift.

### Composer packages

| 0.5 | 1.0 |
| --- | --- |
| `axioma-studio/chatom` | `axiomasoft/chatom`, one package that also carries the optional modules |
| `axioma-studio/chatom-full` | Removed. Its engine is `axiomasoft/chatom` |
| `axioma-studio/chatom-delivery` | Part of `axiomasoft/chatom`: enable `chatom.webhooks` in `chatom.modules`; broadcasting is part of the core |
| `axioma-studio/chatom-attachments` | Part of `axiomasoft/chatom`; enable `chatom.attachments` in `chatom.modules` |
| `axioma-studio/chatom-presence`, `-search` | Part of `axiomasoft/chatom`; list the `presence`, `typing` and `search` groups in `chatom.route.endpoints` to expose their routes |
| `axioma-studio/chatom-push` | Removed. The core keeps the push driver contract and a null driver |
| `chatom/forum`, `chatom/poll`, `chatom/voice` | Part of `axiomasoft/chatom` (enable `chatom.forum`, `chatom.poll` and `chatom.voice-message` in `chatom.modules`) |
| Test doubles | `axiomasoft/chatom-testkit`, a separate development package |
| npm `@chatom/vue` and siblings | `@axiomasoft/chatom`, one package with the subpaths `./vue`, `./react`, `./widget`, `./attachments`, `./poll`, `./voice-message` and `./forum`; `@axiomasoft/chatom-testkit` for tests |

The platform floor is PHP 8.4 and Laravel 13.

### Names

| 0.5 | 1.0 |
| --- | --- |
| `Chatom\Contracts\Chatable` | `Chatom\Actors\Contracts\Actor` (same three methods) |
| `Chatom\Contracts\UserResolver`, config `user.resolver` / `user.model` | `Chatom\Actors\Contracts\ActorProvider`, config `actors.providers` / `actors.user_model` |
| `Chatom\Contracts\ChatAgent` | `Chatom\Agents\Contracts\Agent` and `AgentHandler`; see [Building a bot](/advanced/agents) |
| Panels: config `panels`, `default_panel`, `chatom:make-panel`, `chatom:panel:migrations` | Spaces: `spaces`, `default_space`, `chatom:make-space`, `chatom:schema:sync` |
| Participants | Members |
| `Chatom\Contracts\<Area>\…`, `Chatom\Models\…`, `Chatom\Services\…` | Module namespaces `Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}`; everything else is `Internal` |
| Config `extensions` (extension types) | Plugin nodes, declared with `PluginRegistrar::node()`; see [Writing a plugin](/advanced/plugins) |
| Config `webhooks` in `chatom.php` | `config/chatom-webhooks.php` of the webhooks module |
| Config `idempotency` | Removed. Sends deduplicate on `client_message_id`; plugin operations use receipts |

Messages and channels are written through the module interfaces (`Chatom::messages()->send(...)`); see the
[quick start](/getting-started/quick-start) for every call.

### Configuration

Republish the config (`php artisan vendor:publish --tag=chatom-config --force`) and carry your values over.
Unknown keys and out-of-range values now fail at boot, `0` no longer disables a limit, and only explicit
`unsafe_unbounded` flags lift limits.

### Behavior

- An archived channel is read-only: sends, edits, reactions and pins fail with `ChannelArchivedException`
  (REST `409 channel_archived`) until `unarchive()`. Reading, read receipts and message deletion still work.
- Role changes follow the rank owner > moderator > member > guest: a member can only lower its own role, a moderator
  acts only on lower ranks, and only an owner removes, mutes or demotes another owner.
- Mentions come only from `mention` nodes in the message document; `@name` text no longer creates a mention.
- Ids are looked up only in the spelling chatom generates (`1`, not `01`; lowercase uuid; uppercase ulid). Any other
  spelling is "not found".
- REST write endpoints reject unknown body fields with `422 validation_failed` instead of ignoring them.

### Wire formats

REST errors are RFC 9457 `application/problem+json`. Realtime and webhook payloads use CloudEvents 1.0. Webhooks
are signed with Standard Webhooks v1 headers and `whsec_` keys. History accepts only the signed `next_cursor` and
`prev_cursor`. Update clients and webhook receivers together; see [Wire versioning](/reference/wire-versioning).
