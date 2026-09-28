---
title: Extension points reference
description: A complete catalog of every seam in chatom a consumer can hook into — interfaces to implement, registries to feed, and config maps to extend.
outline: [2, 3]
---

# Extension points reference

chatom is built to be extended without ever patching the package. This page is the
canonical **index** of every extension seam the package ships today: what it is,
how you register against it, and what it lets you customize. Panels and drivers
already have their own deep-dive pages — this catalog lists them for
completeness and links out rather than repeating them; its own depth goes into
the seams that aren't fully covered elsewhere (the extension-node registry,
channel-type registry, attachment metadata probe, viewer projection, and the
schema-reuse helper for extension packages).

Every entry below is **live**: it has a real point of read/registration in the
code today, and it is exercised by a test. A few seams the package has talked
about — a repository swap-test, an agent-handler registry, a tagged
"erase this actor's content" hook, a typed `GrantableAction` enum for channel
grants — are design intent only: no registry, no container tag and no test
exist for them yet, so they are omitted here. Treat any of those as **not**
extendable until they land with a contract and a test.

## Registry of extension points

| Seam | Mechanism | What it customizes |
| --- | --- | --- |
| [Infrastructure drivers](#infrastructure-drivers) | Manager/driver | Broadcast, storage, push, search transport |
| [Presence store](#presence-store) | Manager/driver | Typing/online state backend |
| [Panels](#panels) | Abstract provider | Storage isolation and per-embedding behaviour |
| [Channel types](#channel-types) | Registry + config | Grant matrix and feature flags per channel kind |
| [Extension nodes](#extension-nodes) | Registry + config | Custom message-content node kinds (polls, badges, …) |
| [Send-pipeline pipes](#send-pipeline-pipes) | Registry + config | Steps run on every message send |
| [Id strategies](#id-strategies) | Config-swappable FQCN | Primary-key shape (uuid7 / ulid / bigint / your own) |
| [User resolver](#user-resolver) | Config-swappable FQCN | How the acting `Chatable` is resolved from a request |
| [Attachment metadata probe](#attachment-metadata-probe) | Contract + bind | Server-authoritative enrichment of upload metadata |
| [Models and table names](#models-and-table-names) | Config-swappable FQCN | Eloquent model classes and physical table names |
| [Authorization policies](#authorization-policies) | Config-swappable FQCN, per panel | Channel/message authorization rules |
| [Viewer projection](#viewer-projection) | Capability interface | Per-viewer state on a stateful extension node |
| [Schema reuse for extension packages](#schema-reuse-for-extension-packages) | Public helper | Building a child table for a stateful extension kind |
| [Compiled capability map](#compiled-capability-map) | `RuntimeDefinitions` snapshot | Optional read/write slots (attachments, reactions, pins, extension child storage) |

## Infrastructure drivers

Five infrastructure concerns — broadcast, storage, push, search, presence — are
resolved through `ChatManager`, the Laravel Manager pattern. Implement the
contract, register it under a type and name from a service provider's `boot()`,
then point `chatom.drivers.<type>` (or a panel override) at the name.
Resolving an unregistered name fails loud with an `InvalidArgumentException`
listing the available drivers — there is no silent fallback.

This is covered in full in the [drivers reference](/reference/drivers),
including all five contracts and the built-in implementations. See also
[Custom drivers](/advanced/extending#custom-drivers) for a worked example.

## Presence store

The `presence` driver type doubles as a dedicated contract: `PresenceStore` is
bound to whichever presence driver is active, so pipes and services depend on
the contract rather than on `ChatManager` directly.

```php
namespace Chatom\Contracts\Presence;

use Carbon\CarbonInterface;

interface PresenceStore
{
    public function touch(string $key, int $ttlSeconds): void;
    public function forget(string $key): void;
    public function exists(string $key): bool;

    /** @return array<int, string> */
    public function keys(string $pattern): array;

    public function lastTouchedAt(string $key): ?CarbonInterface;
}
```

Built-in backends: `array` (test fake), `cache`, `redis`. It is ephemeral,
TTL-based state — never the database. Register your own the same way as any
other driver (see [drivers reference](/reference/drivers)).

## Panels

A panel is the isolation unit for storage and presentation: it lets the same
core power multiple independently-tabled embeddings (a CRM's chat, a forum, a
support widget) inside one host application. Consumers extend
`Chatom\Spaces\ChatPanelProvider`, implement `panel(Panel $panel): Panel`, and
register the provider FQCN in `chatom.panels`. Optional hooks —
`fillMessage()`, `presentMessage()`, `pipes()`, `booted()` — customize
behaviour further. Resolving an unregistered panel name fails loud with
`UnknownPanelException`.

Panels are the deepest extension surface in the package and have their own
page: see [Panels (embeddable modules)](/concepts/panels) for the full builder
surface, per-panel driver/policy/pipeline overrides, and the
`chatom:make-panel` / `chatom:panel:migrations` workflow.

## Channel types

A channel type defines the grant matrix (who can send, react, mute whom) and
feature flags (`threads`, `attachments`, `slow_mode_seconds`, …) for a class of
channel. Types are declared in `chatom.channel_types` — a plain array keyed by
type name, hydrated through `ChannelTypeDefinition::fromArray`:

```php
// config/chatom.php
'channel_types' => [
    'support' => [
        'typing_events' => true,
        'read_events' => true,
        'reactions' => true,
        'threads' => false,
        'attachments' => true,
        'slow_mode_seconds' => 10,
        'grants' => [
            'member' => ['send_message', 'react'],
            'admin' => ['send_message', 'react', 'pin_message', 'mute_member'],
        ],
        'extra_pipes' => [
            \App\Chat\Pipes\RejectSpam::class,
        ],
    ],
],
```

A key that matches a built-in preset (`direct`, `group`, `channel`, …) **replaces
it wholesale**; a key that doesn't match adds a new type. `extra_pipes` declared
here is appended to the send pipeline for every send in a channel of that type
(see [send-pipeline pipes](#send-pipeline-pipes) below). Resolving an unknown
type name fails loud with `InvalidChannelTypeException`.

A panel narrows which types it accepts via `Panel::channelTypes([...])` — see
[Panels](/concepts/panels).

## Extension nodes

An extension node is a custom kind of content a message can carry beyond plain
text — a poll, a badge, a voice clip. Nodes are declared in `chatom.extensions`
— a map keyed by a `vendor.kind` slug — and the registry doubles as the
write-boundary allowlist: a document node whose slug isn't registered is
rejected with `content_invalid:extension_not_registered`.

```php
// config/chatom.php
'extensions' => [
    'acme.badge' => [
        'payload' => \Acme\Chatom\BadgeData::class,   // implements ExtensionPayload
        'storage' => 'inline',                         // rides in the node's attrs
    ],
    'chatom.poll' => [
        'payload' => \Chatom\Poll\PollData::class,
        'storage' => 'child_table',                    // its own typed child row
        'handler' => \Chatom\Poll\PollHandler::class,   // implements ExtensionHandler
        'model' => \Chatom\Poll\Models\PollExtension::class,
    ],
],
```

`storage` is one of `inline` (payload lives entirely in the node's `data`
attrs — no child row), `child_table` (a typed child row keyed by the node's
`instanceId`, built via [`PanelTablesBuilder`](#schema-reuse-for-extension-packages)),
or `attachment`. An **interactive** kind (one whose state changes through a
user action, e.g. a poll vote) additionally requires a `handler`.

Two contracts back a node kind:

```php
namespace Chatom\Contracts\Extensions;

// Content shape: hydrates/validates the node's `data` payload.
interface ExtensionPayload
{
    public static function fromArray(array $data): self;
    public function toArray(): array;

    /** @return array<string, mixed> Laravel validation rules, run at the write boundary. */
    public function rules(): array;
}

// State-transition shape for an interactive kind — deliberately separate from
// the payload: a payload describes content, a handler describes an action.
interface ExtensionHandler
{
    /**
     * Authorize and perform $actionId against $instance on behalf of $actor,
     * returning the actor's projected state after the transition.
     *
     * @return array<string, mixed>
     */
    public function handle(string $actionId, mixed $value, \Illuminate\Database\Eloquent\Model $instance, \Chatom\Actors\Contracts\Chatable $actor): array;
}
```

Registering a slug twice throws `DuplicateExtensionException`; resolving an
unregistered slug throws `UnknownExtensionException`.

::: tip Scaffold a new extension
`php artisan chatom:make-extension <vendor.kind>` stubs the payload DTO, a
per-engine renderer, and — unless `--render-only` is passed — the typed
child-table migration, child model, and (with `--interactive`) an action
handler under `app/Chatom/Extensions/<Studly>`. It prints the
`chatom.extensions` registration snippet rather than writing config for you,
so config-cache safety is preserved. See `php artisan chatom:make-extension --help`
for the full flag set (`--interactive`, `--render-only`, `--source=`, `--force`).
:::

## Send-pipeline pipes

Every message send runs through an ordered list of `MessagePipe` stages inside
a single `DB::transaction`. A pipe is a class with one method; call
`$next($data)` to continue or throw `MessageRejectedException` to reject the
send before persistence:

```php
namespace Chatom\Contracts\Messages;

use Chatom\Messages\Data\SendMessageData;
use Closure;

interface MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed;
}
```

Pipes can be added at four levels — global config, a channel type's
`extra_pipes`, a panel's `pipes()` (append) or `pipeline()` (full replace) —
and rejections are only valid on pipes ahead of the `PersistMessage` boundary.
This is documented in depth, with a full worked example and the ordering
table, in [Extending chatom → Custom send-pipeline pipes](/advanced/extending#custom-send-pipeline-pipes).

## Id strategies

Primary-key shape (`uuid7`, `ulid`, `bigint`, or your own) is pluggable via the
`IdStrategy` contract and selected by config key (`chatom.ids.default`) or per
panel (`Panel::idStrategy()`). Migrations never hardcode column types — they
call `ChatomSchema` helpers that delegate to the resolved strategy. An unknown
key fails loud with `InvalidArgumentException`.

Fully documented, with the contract and the three built-in strategies, in
[Extending chatom → Id strategies and the Chatable seam](/advanced/extending#id-strategies-and-the-chatable-seam).

## User resolver

chatom never owns the identity layer. The acting `Chatable` for an inbound
request is produced by a `UserResolver`; the default `AuthUserResolver` reads
the guard's authenticated user. A headless consumer (token auth, a gateway, a
bot identity) implements its own resolver and points `chatom.user.resolver` at
it:

```php
namespace Chatom\Contracts;

use Chatom\Actors\Contracts\Chatable;
use Illuminate\Http\Request;

interface UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable;
    public function resolveById(string|int $id): ?Chatable;
}
```

An unresolved actor on a protected route is a hard `401` — that is not an
exception path, it is the normal unauthenticated response. See
[REST API reference → Authentication](/reference/rest-api) for the full
resolution flow and the `chatom.user` middleware, and
[Extending chatom](/advanced/extending#id-strategies-and-the-chatable-seam) for
a worked custom-resolver example.

## Attachment metadata probe

Some attachment kinds carry facts a client must never be trusted for — a voice
message's duration, above all. `AttachmentProbe` is a server-side enrichment
seam run against the raw uploaded file:

```php
namespace Chatom\Contracts\Attachments;

use Chatom\Attachments\Enums\AttachmentType;
use Illuminate\Http\UploadedFile;

interface AttachmentProbe
{
    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function enrich(UploadedFile $file, AttachmentType $type, array $meta): array;
}
```

The core binding is `NullAttachmentProbe` — an identity pass-through, so
behaviour is byte-identical until a companion package binds a real
implementation over it. Bind your own in a service provider's `register()`;
the last bind wins, so a host application's binding always beats a package's.
An implementation must leave `$meta` untouched for types it doesn't handle and
must **never fabricate** a value it cannot measure — throw instead.

::: tip Reference implementation
`axiomasoft/chatom-voice-message` binds `FfprobeAttachmentProbe` to enrich audio uploads with
`duration_ms`, and ships a `FakeAttachmentProbe` test double so a consumer's
suite doesn't need `ffprobe` installed to exercise the seam.
:::

## Models and table names

Every core entity's Eloquent model class and physical table name are
swappable through two parallel config maps:

```php
// config/chatom.php
'models' => [
    'channel' => \Chatom\Models\Channel::class,
    'member' => \Chatom\Models\ChannelMember::class,
    'message' => \Chatom\Models\Message::class,
    // ...
],
```

Read them through the typed `Config::model()` / `Config::table()` accessors
rather than `config()` directly. A panel shadows both maps via
`Panel::models()` and `Panel::tables()` — this is the mechanism panel storage
isolation is built on; see [Panels](/concepts/panels).

## Authorization policies

Channel and message authorization can be overridden per panel:

```php
public function panel(Panel $panel): Panel
{
    return $panel->policies([
        'channel' => \App\Policies\CrmChannelPolicy::class,
        'message' => \App\Policies\CrmMessagePolicy::class,
    ]);
}
```

`PanelPolicyResolver` resolves the override when present and falls back to the
core policies (registered via `Gate::policy`) otherwise. A policy class that
doesn't extend the corresponding core policy is rejected with
`InvalidArgumentException` rather than silently falling back to the default.
See [Panels](/concepts/panels) for the complete override surface.

## Viewer projection

An extension handler can optionally contribute **per-viewer** state onto the
message read path — a poll's `voted`, a future map's own-pin — without a
per-recipient fan-out write, by additionally implementing
`ProvidesViewerProjection`:

```php
namespace Chatom\Contracts\Extensions;

interface ProvidesViewerProjection
{
    /**
     * Project this kind's viewer-scoped state for $viewerId across ALL the
     * page's (messageId, instanceId) pairs in a single batched query.
     *
     * @param  array<int, array{messageId: string, instanceId: string}>  $instances
     * @return array<string, array<string, array<string, mixed>>> messageId => instanceId => projection
     */
    public function projectForViewer(string $viewerId, array $instances): array;
}
```

This is a **capability** interface, not a required method: the read path calls
`projectForViewer()` only on handlers that implement it, grouped by kind, once
per page — a render-only kind with no viewer state simply doesn't implement
it. The one hard rule: answer for the whole page in **one** batched query, never
a per-instance loop, and key the result by `(messageId, instanceId)` — an
`instanceId` alone is only unique within a single message. The result is
read-time only and is never written back to canonical storage.

## Schema reuse for extension packages

A `storage: child_table` extension kind needs its own migration, but the table
name, key form and panel-prefix conventions belong to the panel, not to the
package writing the migration. `PanelTablesBuilder` exposes the same helper
core uses for its own tables:

```php
public function createExtensionTable(Panel $panel, string $tableName): void;
public function dropExtensionTable(string $tableName): void;
```

A package's migration calls `createExtensionTable()` with its own table name
(conventionally `chatom_<vendor>_<kind>_extensions`) and the builder derives
the key form and panel-prefix handling from the panel — so a third-party
extension's child table is indistinguishable, schema-wise, from a first-party
one. `chatom:make-extension` (see [extension nodes](#extension-nodes) above)
generates a migration built this way for you. `PanelTablesBuilder` itself is
instantiated directly, not resolved from the container — it is not a seam you
subclass or rebind, only a public method you call from your own migration.

## Compiled capability map

At boot, `ConfigurationCompiler` builds a frozen `CapabilityRegistry` alongside
`PanelRegistry` and `ExtensionRegistry` (D05). Each panel gets a posture for
optional slots — `attachments`, `reactions`, `pins`, and stateful extension
child storage — as `disabled`, `enabled`, or `misconfigured`. Read paths such as
message history and search consult `allowsRead()` before eager-loading optional
relations; write paths such as `ValidateAttachments` fail closed when
`allowsWrite()` is false. States come from the compiled config snapshot only,
not from `class_exists` probes or caught missing-table queries.

`ConfigurationDiagnostics::collect(RuntimeDefinitions)` exposes stable `CAP-*`
codes (severity, scope, remediation) with no database or network I/O — the P10
doctor consumes the same contract. Inject `CapabilityRegistry` when adding a new
optional read/write seam so absence-safe behaviour stays centralized.

## See also

- [Extending chatom](/advanced/extending) — worked examples for pipes, drivers, panels, id strategies, the agent seam and testing your own extensions
- [Drivers reference](/reference/drivers) — every driver contract and built-in implementation
- [Panels (embeddable modules)](/concepts/panels) — the full per-panel override surface
- [Public API surface](/reference/public-surface)
- [SemVer policy](/reference/semver-policy)
