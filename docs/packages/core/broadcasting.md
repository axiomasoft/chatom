---
title: Realtime broadcasting
---
<!-- Generated from packages/core/docs/broadcasting.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Realtime broadcasting

chatom keeps connected clients in sync through a swappable [`BroadcastDriver`](/reference/drivers). When a destination is configured, Record stores a `core.broadcast` delivery before commit. The `AfterCommit` stages only wake the relay and resolve the driver per [space](/concepts/spaces).

[[toc]]

## How it works

chatom never owns a socket layer. It only *publishes* small JSON payloads to logical channel names; an application's broadcasting stack (Reverb, Pusher, Ably, soketi, a Redis subscriber) carries them to the browser. The adapter contributes two kinds of stages:

1. **`chatom.message.created`** — `broadcasting.publish-message-created` on `message.send`, before `core.notify-offline`.
2. **Other mutations** — `broadcasting.publish-*` on the corresponding edit, delete, reaction, node, membership or read operation; viewer-scoped events use the same stages.

Both producers share three guarantees:

- **Durable intent.** Record stores the immutable envelope and one delivery row per configured destination before commit. The after-commit stage is only a wake. A rolled-back mutation stores no delivery.
- **Space-aware.** The driver is resolved from the originating model's `space` discriminator (`space-override ?? configured driver`), so different spaces can broadcast over different transports.
- **At-least-once transport.** A lost wake or a broker failure retries the stored row. With the `null` driver (the default) there is no destination and every transport call is a no-op, which is exactly what tests and CI use. Clients still deduplicate by event id and reconcile revision.

::: tip Inspect the graph
Run `php artisan chatom:pipelines message.send` or another operation name to see the installed stages. Core alone has no broadcasting stages.
:::

## The `BroadcastDriver` contract

All realtime fan-out goes through one transport-agnostic interface, `Chatom\Realtime\Contracts\BroadcastDriver`:

```php
interface BroadcastDriver
{
    /** @param array<string, mixed> $payload */
    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function toUser(ActorRef $actor, string $event, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void;
}
```

A channel is addressed within its space: two spaces may hold a channel with the same id, and they never share a realtime channel.

| Method | Used for | Laravel channel |
| --- | --- | --- |
| `toChannel` | message + mutation events (created/updated/deleted, reactions, members, reads) | private `chatom.channel.{channelId}` (default space), `chatom.space.{space}.channel.{channelId}` |
| `toUser` | [viewer-scoped events](#viewer-scoped-events) (`chatom.viewer.read`, `chatom.viewer.extension_state`) | private `chatom.user.{type}:{id}` |
| `toPresence` | typing and online-presence transitions | presence, named as `toChannel` |

The driver is resolved by the [`ChatManager`](/reference/drivers) (Laravel's Manager pattern: a config-keyed name maps to a registered factory; resolved instances are cached per type + name). The active driver comes from `chatom.drivers.broadcast`:

```php
// config/chatom.php
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis|null
    // ...
],
```

::: warning No silent fallback
Resolving an unregistered driver name throws — config flags mean what they say. If `chatom.drivers.broadcast` is empty or names a driver that was never registered, you get an `InvalidArgumentException` listing the available names, not a quiet fall back to `null`.
:::

### Built-in drivers

| Name | Class | Transport | Notes |
| --- | --- | --- | --- |
| `null` | `NullBroadcastDriver` | none | Default. No-op — used in tests, CI and "no realtime" deployments. |
| `echo` | `LaravelEchoBroadcastDriver` | Laravel broadcasting (Echo + Reverb/Pusher/Ably) | Builds anonymous events through the `Broadcast` facade — no per-event classes. |
| `redis` | `RedisBroadcastDriver` | Redis pub/sub | Publishes a `{ event, data }` transport frame whose `data` is the CloudEvents envelope; an external gateway (laravel-echo-server, soketi, custom subscriber) relays it. |

::: code-group

```php [NullBroadcastDriver]
// Swallows every fan-out. No configured destination means no durable obligation, so silence is correct.
final class NullBroadcastDriver implements BroadcastDriver
{
    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void {}
    public function toUser(ActorRef $actor, string $event, array $payload): void {}
    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
}
```

```php [LaravelEchoBroadcastDriver]
// The ChannelNamer names the channel; the Broadcast facade prepends `private-`/`presence-`, so we pass bare names.
public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
{
    Broadcast::private(channel: $this->names->channel($space, $channelId))
        ->as($event)
        ->with($payload)
        ->send();
}
```

```php [RedisBroadcastDriver]
// Mirrors Laravel's RedisBroadcaster envelope so any Echo + redis subscriber understands it.
private function publish(string $channel, string $event, array $payload): void
{
    Redis::connection($this->connection)->publish(
        $channel,
        (string) json_encode(['event' => $event, 'data' => $payload]),
    );
}
```

:::

Both real drivers take their channel names from the bound `Chatom\Realtime\Contracts\ChannelNamer`, so they are interchangeable behind one Echo client. The default namer gives:

- channel events → `chatom.channel.{channelId}` in the default space, `chatom.space.{space}.channel.{channelId}` in any other (private)
- user events → `chatom.user.{type}:{id}` (private)
- presence (typing and online state) → the same name as the channel events (presence)

Laravel matches a channel parameter as `[^.]+`, so a name segment outside `[A-Za-z0-9_:@-]` (a `.` or a non-ASCII character in an id) is written as `~` followed by its unpadded base64url bytes; uuid7, ulid and bigint ids and `type:id` stay as they are. The JS client's `channelName(channelId, space?)` and `userChannelName(actor)` build the same names. To name channels differently — for example to cooperate with a tenancy library that prefixes channels itself — bind your own `ChannelNamer` in a service provider and authorize the names it gives.

With `echo`, the `Broadcast` facade adds the `private-`/`presence-` prefix for you. The `redis` driver writes the fully-prefixed name (`private-chatom.channel.{id}`, `presence-chatom.channel.{id}`) into the published channel itself.

## `chatom.message.created` via the pipeline

`broadcasting.publish-message-created` reads the persisted `CompletedMessage` fact in `AfterCommit`. It skips silent messages and resolves the driver from the operation's space.

It emits `chatom.message.created` on the channel. Every broadcast payload is a CloudEvents 1.0 structured envelope; resource fields live in `data`:

```json
{
  "specversion": "1.0",
  "id": "message.created:0191e8c0-...",
  "source": "chatom://my-app/spaces/default",
  "type": "chatom.message.created",
  "time": "2026-06-30T10:15:00.000Z",
  "datacontenttype": "application/json",
  "dataschema": "urn:chatom:event:chatom.message.created:1",
  "subject": "channels/0191e7aa-...",
  "chatomspace": "default",
  "chatomactor": "user:42",
  "chatomorigin": "human",
  "chatomrevision": 1,
  "chatomposition": 1,
  "data": {
    "id": "0191e8c0-...",
    "channel_id": "0191e7aa-...",
    "sender": { "type": "user", "id": "42" },
    "type": "regular",
    "body": "hello",
    "content": { "schemaVersion": 1, "type": "doc", "content": [{ "type": "paragraph", "content": [{ "type": "text", "text": "hello" }] }] },
    "client_message_id": "optimistic-1"
  }
}
```

`data.content` is the canonical, viewer-independent message document; see [payload budget](#payload-budget-and-partial-delivery) for when it is dropped.

`data.client_message_id` echoes the sender's idempotency key (or `null` when none was supplied). Echo is safe: the client dedupes the optimistic message against the broadcast by `client_message_id`, so reconciliation does not depend on the REST `201` and there is no flicker.

::: tip Silent messages
A message sent with `silent: true` is persisted but **never broadcast** — useful for system bookkeeping that should not light up clients.
:::

## Payload budget and partial delivery

Hosted brokers reject large frames (Reverb `max_message_size` and `max_request_size` default to 10 000 bytes, Pusher Channels 10 KB, Ably 64 KiB, soketi follows its own `max_payload` setting), and a rejected broadcast fails in the queue instead of at the call site. Every channel envelope published by `RealtimePublisher` and `broadcasting.publish-message-created` is therefore measured conservatively as JSON with Unicode and slash escaping against `chatom.broadcasting.max_payload_bytes` (default `8192`, minimum `1024`, env `CHATOM_BROADCAST_MAX_PAYLOAD_BYTES`). The default leaves headroom below the 10 KB limits for the transport wrapper.

When `message.created` or `message.updated` exceeds the budget, the publisher degrades in a fixed order and sets `data.partial: true`:

1. drop `data.content`;
2. drop `data.body`.

Required fields (`id`, `channel_id`, `sender`, `type`) are never touched. If even the minimal form is larger than the budget, or an event without `content`/`body` exceeds it, the envelope is published unchanged and a `chatom.broadcasting.payload_over_budget` warning is logged with the event id, size and budget, so the problem is visible instead of silently failing in the queue.

Raise the budget only together with your broker limit. For Reverb set `REVERB_APP_MAX_MESSAGE_SIZE` and `REVERB_MAX_REQUEST_SIZE` (both default to `10_000`); Pusher and Ably limits are fixed by plan. Set it in `config/chatom.php` (`broadcasting.max_payload_bytes`) or with the env variable above; `php artisan vendor:publish --tag=chatom-config` publishes the file.

A client that receives `partial: true` (or an event without a document) completes the message with `GET /messages/{message}`. The SDK also hydrates documents containing extension nodes: their renderers may need companion resources such as files or viewer state that channel events omit. Plain text documents need no extra read. Concurrent events for one message share a read; a 404 removes its placeholder, and disconnect prevents pending reads from changing the store. Clearing a channel also prevents a pending read from restoring its messages. If reactions or node state change during a read, the SDK fetches the projection again; after three unsuccessful reads it requests channel recovery.

## Mutation stages

The broadcasting provider registers `broadcasting.publish-*` stages in `AfterCommit`, before `core.dispatch-events`. Each stage reads operation facts, resolves the operation's space-aware driver and publishes the matching event. Domain facts remain available to application listeners, but they are not the broadcasting trigger. Unknown space IDs fail at operation resolution rather than falling back to another space.

### Read receipts are channel-type gated

`chatom.message.read` fans out only when the channel type opts into read events (`ChannelTypeDefinition::readEvents`, default `true`). An unknown channel type produces no read fan-out.

::: tip Idempotent sources
The mutation events themselves are emitted idempotently by the services: `ReactionAdded`/`MessagePinned` fire only on create, `ReactionRemoved` only on real delete, `MessagesRead` only when the watermark actually advances. So a duplicate API call does not produce a duplicate broadcast.
:::

## Broadcast event names & payloads

The table lists the installed broadcasting producers and keys inside envelope `data`. The transport event name equals the CloudEvents `type`; subscription wire keys such as `message.created` remain separate identifiers. `chatomspace`, `chatomactor`, `chatomorigin`, and available revision/position metadata belong to the envelope. See [Event wire contract](/reference/events-wire) for the full family catalog and [Wire versioning](/reference/wire-versioning) for schema evolution.

| Event type | Producer | Driver call | `data` keys |
| --- | --- | --- | --- |
| `chatom.message.created` | `broadcasting.publish-message-created` | `toChannel` | `id`, `channel_id`, `sender`, `type`, `body`, `content`, `client_message_id`, `partial` |
| `chatom.message.updated` | `broadcasting.publish-message-updated` | `toChannel` | `id`, `channel_id`, `type`, `body`, `content`, `edited_at`, `partial` |
| `chatom.message.deleted` | `broadcasting.publish-message-deleted` | `toChannel` | `id`, `channel_id`, `scope` |
| `chatom.reaction.added` | `broadcasting.publish-reaction-added` | `toChannel` | `message_id`, `channel_id`, `emoji`, `reactor` |
| `chatom.reaction.removed` | `broadcasting.publish-reaction-removed` | `toChannel` | `message_id`, `channel_id`, `emoji`, `reactor` |
| `chatom.extension.updated` | `broadcasting.publish-extension-updated` | `toChannel` | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `data`, `actor`, `idempotency_key` |
| `chatom.member.added` | `broadcasting.publish-member-added` | `toChannel` | `channel_id`, `member`, `role` |
| `chatom.member.removed` | `broadcasting.publish-member-removed` | `toChannel` | `channel_id`, `member` |
| `chatom.message.read` | `broadcasting.publish-messages-read` | `toChannel` | `channel_id`, `reader`, `last_read_message_id` |
| `chatom.viewer.read` | `broadcasting.publish-messages-read` | `toUser` | `channel_id`, `reader`, `last_read_message_id`, `unread_count` |
| `chatom.viewer.extension_state` | `broadcasting.publish-extension-updated` | `toUser` | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `viewer_state`, `actor`, `idempotency_key` |
| `chatom.typing.started` | `TypingService::start` | `toPresence` | `channel_id`, `actor`, `ttl_seconds` |
| `chatom.typing.stopped` | `TypingService::stop` | `toPresence` | `channel_id`, `actor` |
| `chatom.presence.changed` | `PresenceService` transition | `toPresence` | `actor`, `online`, `last_seen_at` |

Actor roles (`sender`, `reactor`, `member`, `reader`, `actor`) are `{ "type": "user", "id": "42" }` references, preserving actor types that reuse an id. Resource ids are strings. Membership, read, and reaction fan-out targets the affected channel id.

### Example payloads

These examples show only the envelope `data` object.

::: code-group

```json [message.updated]
{
  "id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "type": "regular",
  "body": "edited body",
  "content": { "schemaVersion": 1, "type": "doc", "content": [{ "type": "paragraph", "content": [{ "type": "text", "text": "edited body" }] }] },
  "edited_at": "2026-06-30T10:15:00+00:00"
}
```

```json [reaction.added]
{
  "message_id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "emoji": "👍",
  "reactor": { "type": "user", "id": "42" }
}
```

```json [member.added]
{
  "channel_id": "0191e7aa-...",
  "member": { "type": "user", "id": "57" },
  "role": "member"
}
```

```json [message.read]
{
  "channel_id": "0191e7aa-...",
  "reader": { "type": "user", "id": "42" },
  "last_read_message_id": "0191e8c0-..."
}
```

:::

## Viewer-scoped events

Most events fan out to a **channel** (`toChannel`) — everyone subscribed sees them. Two events instead fan out to a single viewer's **private user channel** (`toUser` → private `chatom.user.{userId}`), carrying state that is only meaningful *for that viewer*. They ride **alongside** the channel event, so a subscriber that only wants the shared fact can ignore them.

Their purpose is cross-session reconciliation: they let a viewer's **other** sessions — including ones not subscribed to the originating channel, such as a channel-list or a global unread badge — reconcile their own state without a refetch.

| Event | Fires with | Fanned to | Carries |
| --- | --- | --- | --- |
| `chatom.viewer.read` | `chatom.message.read` (on a real cursor advance) | the reader (`toUser`) | `channel_id`, `reader`, `last_read_message_id`, `unread_count` |
| `chatom.viewer.extension_state` | `chatom.extension.updated` (on a real instance transition) | the actor (`toUser`) | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `viewer_state`, `actor`, `idempotency_key` |

- **`chatom.viewer.read`** carries the reader's freshly-computed `unread_count` as-of the read action. It is gated by the same `readEvents` channel-type flag and the same real cursor advance as `chatom.message.read` — re-reading the same position stays silent.
- **`chatom.viewer.extension_state`** carries the actor's **own** projected [per-viewer state](/concepts/per-viewer-projection) for the instance (e.g. a poll's `voted` / `option_ids`), which the shared `chatom.extension.updated` payload deliberately omits (it carries only the shared `data` tally). It is emitted **only when the kind's handler implements `ProvidesViewerProjection`** — otherwise an honest skip: no event, no fabricated state. It is gated by the same real-transition condition as `chatom.extension.updated`.

::: tip Transition-or-noop, and `null` is silent
Both viewer-scoped events fire only on a **real** transition (a cursor that actually moved, an extension instance that actually changed) — never on a no-op repeat. And like every fan-out, with the `null` driver they are silently swallowed.
:::

::: warning `/broadcasting/auth` is the host's concern
chatom fans `viewer.*` out to the private `chatom.user.{type}:{id}` channel but **does not** ship the channel authorization. The host app is responsible for authorizing `chatom.user.{id}` to the resolved chatom-actor whose canonical `type:id` reference equals `{id}` (typically one line in `routes/channels.php`). The broadcasting transport and its auth endpoint are transport-agnostic host concerns chatom never owns.
:::

On the client, subscribe to the user channel to reconcile a badge or a poll bit across tabs:

```js
window.Echo.private(`chatom.user.${myActor.type}:${myActor.id}`)
    .listen('.chatom.viewer.read', (e) => setUnreadBadge(e.data.channel_id, e.data.unread_count))
    .listen('.chatom.viewer.extension_state', (e) => reconcileMyPollVote(e.data.instance_id, e.data.viewer_state))
```

## Wiring Reverb / Echo

The `echo` driver is a thin shim over Laravel's native broadcasting — chatom never touches your broadcasting connection. You configure Reverb (or Pusher/Ably) the standard Laravel way and just point chatom at the `echo` driver.

::: code-group

```bash [.env]
CHATOM_BROADCAST=echo

BROADCAST_CONNECTION=reverb

REVERB_APP_ID=...
REVERB_APP_KEY=...
REVERB_APP_SECRET=...
REVERB_HOST=localhost
REVERB_PORT=8080
REVERB_SCHEME=http
```

```php [config/chatom.php]
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'), // set to 'echo'
],
```

```bash [serve]
php artisan reverb:start
php artisan queue:work   # if you queue broadcast events
```

:::

On the client, subscribe to the same logical channels the drivers publish to (Echo strips the `private-`/`presence-` prefix for you):

```js
import Echo from 'laravel-echo'

window.Echo.private(`chatom.channel.${channelId}`)
    .listen('.chatom.message.created', (e) => appendMessage(e.data))
    .listen('.chatom.message.updated', (e) => patchMessage(e.data))
    .listen('.chatom.message.deleted', (e) => removeMessage(e.data))
    .listen('.chatom.reaction.added', (e) => addReaction(e.data))
    .listen('.chatom.reaction.removed', (e) => removeReaction(e.data))
    .listen('.chatom.member.added', (e) => addMember(e.data))
    .listen('.chatom.member.removed', (e) => removeMember(e.data))
    .listen('.chatom.message.read', (e) => advanceReadCursor(e.data))
```

::: tip Leading dot
chatom names events with the `as($event)` builder (e.g. `chatom.message.created`). Laravel Echo prefixes app-namespaced events; the leading `.` in `listen('.chatom.message.created', ...)` tells Echo to use the raw name as broadcast.
:::

### Using Redis instead

Set `CHATOM_BROADCAST=redis` and run a gateway that subscribes to the published channels. The `redis` driver publishes the same `{ event, data }` transport frame Laravel's `RedisBroadcaster` emits, with the CloudEvents envelope inside its `data`, so an existing `laravel-echo-server` / soketi + redis setup understands chatom events without extra glue.

## Presence channels

Typing and online-presence transitions use `toPresence` with CloudEvents envelopes. Typing resolves the channel's space and its broadcast override; its TTL keys also include the space, so overlapping channel ids stay isolated. `chatom.typing.started` includes `data.ttl_seconds`; clients expire the affordance locally if a stop event is missed. Expiring a TTL key removes state without emitting a synthetic stop event.

`PresenceService::heartbeat` publishes `chatom.presence.changed` only on an offline-to-online transition. `markOffline` publishes the reverse transition, retaining the last observed heartbeat in `data.last_seen_at`. Fan-out visits the actor's active membership channels in each registered space and uses that space's driver. Heartbeat TTL expiry does not itself emit a presence event. See [presence](/packages/core/presence).

```js
const actorKey = (actor) => `${actor.type}:${actor.id}`

window.Echo.join(`chatom.channel.${channelId}`)
    .here((members) => { /* transport presence membership */ })
    .listen('.chatom.typing.started', (e) => showTyping(actorKey(e.data.actor), e.data.ttl_seconds))
    .listen('.chatom.typing.stopped', (e) => hideTyping(actorKey(e.data.actor)))
    .listen('.chatom.presence.changed', (e) => updatePresence(actorKey(e.data.actor), e.data.online))
```

::: tip You own channel authorization
chatom is headless: it never registers the broadcast auth callbacks. Authorize `chatom.channel.{id}`, `chatom.space.{space}.channel.{id}` (when you run more than the default space), `chatom.user.{id}` and the presence channels in your own `routes/channels.php`, typically by checking that the authenticated user is an active member of the channel in that space.
:::

## Testing

Because the default driver is `null`, the domain runs end-to-end without any gateway and broadcasts are silently dropped — tests never need a running socket server. To assert that a fan-out happened, register a custom driver that records calls:

```php
Chatom\Testkit\DriverTesting::register(app(), 'broadcast', 'spy', fn () => $spy = new SpyBroadcastDriver);
Chatom\Configuration\Testing\ChatomConfig::set('chatom.drivers.broadcast', 'spy');
```

See the [drivers reference](/reference/drivers) for the full `DriverFactory` contract and per-space driver overrides.

## Related

- [Drivers reference](/reference/drivers) — `ChatManager`, `BroadcastDriver` and the other swappable transports
- [Spaces](/concepts/spaces) — per-space driver overrides
- [Operation pipelines](/advanced/pipelines) — phase ordering and installed stage graph
- [Webhooks & outbox](/packages/webhooks/outbox-and-relay) — at-least-once delivery on the webhooks ledger, which core does not copy

## Query to index

Broadcasting owns no tables.
