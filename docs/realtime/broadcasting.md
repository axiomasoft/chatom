---
title: Realtime broadcasting
---

# Realtime broadcasting

chatom keeps every connected client in sync by fanning each domain fact out over a swappable [`BroadcastDriver`](/reference/drivers). Message creation flows through the send pipeline, every other mutation flows through the `BroadcastDomainEvents` subscriber — both fire **after the database transaction commits** and **resolve the driver per [space](/concepts/spaces)**.

[[toc]]

## How it works

chatom never owns a socket layer. It only *publishes* small JSON payloads to logical channel names; an application's broadcasting stack (Reverb, Pusher, Ably, soketi, a Redis subscriber) carries them to the browser. There are two independent producers:

1. **`message.created`** — emitted by the `BroadcastMessage` pipe, stage 9 of the [send-message pipeline](/advanced/extending#custom-send-pipeline-pipes). It runs once a message has been persisted, on the side-effect side of the pipeline boundary.
2. **Every other mutation** — `message.updated`, `message.deleted`, `reaction.added`, `reaction.removed`, `extension.updated`, `member.added`, `member.removed`, `message.read` (plus the [viewer-scoped](#viewer-scoped-events) `viewer.read` / `viewer.extension_state`) — emitted by the `Chatom\Broadcasting\Internal\Services\BroadcastDomainEvents` subscriber, which listens to the domain events the services already dispatch after they commit their row work.

Both producers share three guarantees:

- **After-commit.** The transport call is wrapped in `DB::afterCommit(...)`. Inside a transaction it is deferred until commit; outside one it runs immediately. A mutation a surrounding transaction later rolls back is therefore never broadcast.
- **Space-aware.** The driver is resolved from the originating model's `space` discriminator (`space-override ?? configured driver`), so different spaces can broadcast over different transports.
- **Best-effort.** With the `null` driver (the default) every call is silently swallowed — the domain runs without any WebSocket gateway, which is exactly what tests and CI use.

::: tip Two producers, one transport
`message.created` is **not** handled by `BroadcastDomainEvents` — the send pipeline owns it. The subscriber covers only the mutations. Keep that split in mind when tracing where an event comes from.
:::

## The `BroadcastDriver` contract

All realtime fan-out goes through one transport-agnostic interface, `Chatom\Realtime\Contracts\BroadcastDriver`:

```php
interface BroadcastDriver
{
    /** @param array<string, mixed> $payload */
    public function toChannel(string $channelId, string $event, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function toUser(string|int $userId, string $event, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function toPresence(string $channelId, string $event, array $payload): void;
}
```

| Method | Used for | Laravel channel |
| --- | --- | --- |
| `toChannel` | message + mutation events (created/updated/deleted, reactions, members, reads) | private `chatom.channel.{channelId}` |
| `toUser` | [viewer-scoped events](#viewer-scoped-events) (`viewer.read`, `viewer.extension_state`) | private `chatom.user.{userId}` |
| `toPresence` | typing indicators | presence `chatom.channel.{channelId}` |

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
| `redis` | `RedisBroadcastDriver` | Redis pub/sub | Publishes a `{ event, data }` JSON envelope; an external gateway (laravel-echo-server, soketi, custom subscriber) relays it. |

::: code-group

```php [NullBroadcastDriver]
// Swallows every fan-out. Broadcasting is best-effort, so silence is correct.
final class NullBroadcastDriver implements BroadcastDriver
{
    public function toChannel(string $channelId, string $event, array $payload): void {}
    public function toUser(string|int $userId, string $event, array $payload): void {}
    public function toPresence(string $channelId, string $event, array $payload): void {}
}
```

```php [LaravelEchoBroadcastDriver]
// The Broadcast facade prepends `private-`/`presence-`, so we pass bare names.
public function toChannel(string $channelId, string $event, array $payload): void
{
    Broadcast::private(channel: 'chatom.channel.'.$channelId)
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

Both real drivers use the same channel naming, so they are interchangeable behind one Echo client:

- channel events → `chatom.channel.{channelId}` (private)
- user events → `chatom.user.{userId}` (private)
- presence (typing) → `chatom.channel.{channelId}` (presence)

With `echo`, the `Broadcast` facade adds the `private-`/`presence-` prefix for you. The `redis` driver writes the fully-prefixed name (`private-chatom.channel.{id}`, `presence-chatom.channel.{id}`) into the published channel itself.

## `message.created` via the pipeline

The `Chatom\Messages\Pipeline\BroadcastMessage` pipe is stage 9 of the send pipeline — a side-effect that runs **after** `PersistMessage`. It broadcasts only when a message actually exists and is **not silent**:

```php
public function handle(SendMessageData $data, Closure $next): mixed
{
    if ($this->context->hasMessage() && ! $data->silent) {
        $message = $this->context->message();
        $broadcastDriver = $this->spaces->get($data->space ?? 'default')->driverOverride('broadcast');

        DB::afterCommit(fn () => $this->broadcast($data, $message, $broadcastDriver));
    }

    return $next($data);
}
```

It resolves the driver from the message's space override (falling back to the configured driver when the space has none) and emits `message.created` on the channel:

```json
{
  "id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "sender_id": "42",
  "type": "regular",
  "body": "hello",
  "client_message_id": "optimistic-1"
}
```

`client_message_id` echoes the sender's idempotency key (or `null` when none was supplied). Echo is safe: the client dedupes the optimistic message against the broadcast by `client_message_id`, so reconciliation does not depend on the REST `201` and there is no flicker.

::: tip Silent messages
A message sent with `silent: true` on `SendMessageData` is persisted but **never broadcast** — useful for system bookkeeping that should not light up clients.
:::

## Mutations via `BroadcastDomainEvents`

`Chatom\Broadcasting\Internal\Services\BroadcastDomainEvents` is registered as an event subscriber in the service provider:

```php
// ChatomServiceProvider::boot()
Event::subscribe(BroadcastDomainEvents::class);
```

Its `subscribe()` maps each domain fact to a handler:

```php
public function subscribe(Dispatcher $events): array
{
    return [
        MessageEdited::class    => 'handleMessageEdited',
        MessageDeleted::class   => 'handleMessageDeleted',
        ReactionAdded::class    => 'handleReactionAdded',
        ReactionRemoved::class  => 'handleReactionRemoved',
        ExtensionUpdated::class => 'handleExtensionUpdated',
        MemberAdded::class      => 'handleMemberAdded',
        MemberRemoved::class    => 'handleMemberRemoved',
        MessagesRead::class     => 'handleMessagesRead',
    ];
}
```

Every handler delegates to one private `fanOut()` that resolves the space-aware driver and defers the transport call:

```php
private function fanOut(Model $model, string $channelId, string $event, array $payload): void
{
    $driver = $this->spaceOf($model)->driverOverride('broadcast');

    DB::afterCommit(fn () => $this->manager->broadcastDriver($driver)->toChannel(
        channelId: $channelId,
        event: $event,
        payload: $payload,
    ));
}
```

`spaceOf()` reads the model's `space` attribute; an unknown or missing value falls back to the **default** space (parity with policy resolution), so the broadcast override always resolves to a real driver.

### Read receipts are channel-type gated

`message.read` is special: it fans out **only when the channel type opts into read events** (`ChannelTypeDefinition::readEvents`, default `true`). An unknown channel type does not throw here — it simply means no read fan-out:

```php
public function handleMessagesRead(MessagesRead $event): void
{
    $channel = $event->channel;

    if (! $this->readEventsEnabled($channel->getAttribute('type'))) {
        return; // channel type opted out, or stray/unknown type
    }

    $this->fanOut(/* ... event: 'message.read' ... */);
}
```

::: tip Idempotent sources
The mutation events themselves are emitted idempotently by the services: `ReactionAdded`/`MessagePinned` fire only on create, `ReactionRemoved` only on real delete, `MessagesRead` only when the read cursor actually advances. So a duplicate API call does not produce a duplicate broadcast.
:::

## Broadcast event names & payloads

| Event | Producer | Driver call | Payload keys |
| --- | --- | --- | --- |
| `message.created` | `BroadcastMessage` pipe | `toChannel(channelId, ...)` | `id`, `channel_id`, `sender_id`, `type`, `body`, `client_message_id` (idempotency key or `null`), `actor_id`, `space` |
| `message.updated` | `BroadcastDomainEvents` (`MessageEdited`) | `toChannel` | `id`, `channel_id`, `type`, `body`, `edited_at` (ISO-8601 or `null`), `space` |
| `message.deleted` | `BroadcastDomainEvents` (`MessageDeleted`) | `toChannel` | `id`, `channel_id`, `scope` (`self`/`everyone`), `space` |
| `reaction.added` | `BroadcastDomainEvents` (`ReactionAdded`) | `toChannel` | `message_id`, `channel_id`, `emoji`, `user_id`, `actor_id`, `space` |
| `reaction.removed` | `BroadcastDomainEvents` (`ReactionRemoved`) | `toChannel` | `message_id`, `channel_id`, `emoji`, `user_id`, `actor_id`, `space` |
| `extension.updated` | `BroadcastDomainEvents` (`ExtensionUpdated`) | `toChannel` | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `data` (shared tally), `actor_id`, `idempotency_key`, `space` |
| `member.added` | `BroadcastDomainEvents` (`MemberAdded`) | `toChannel` (channel id) | `channel_id`, `user_id`, `role`, `space` |
| `member.removed` | `BroadcastDomainEvents` (`MemberRemoved`) | `toChannel` (channel id) | `channel_id`, `user_id`, `space` |
| `message.read` | `BroadcastDomainEvents` (`MessagesRead`) | `toChannel` (channel id) | `channel_id`, `reader_id`, `last_read_message_id`, `space` |
| `viewer.read` | `BroadcastDomainEvents` (`MessagesRead`) | `toUser` (reader) | `channel_id`, `reader_id`, `last_read_message_id`, `unread_count`, `space` |
| `viewer.extension_state` | `BroadcastDomainEvents` (`ExtensionUpdated`) | `toUser` (actor) | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `viewer_state`, `actor_id`, `idempotency_key`, `space` |
| `typing.started` | `TypingService::start` | `toPresence` | `channel_id`, `user_id`, `space` |
| `typing.stopped` | `TypingService::stop` | `toPresence` | `channel_id`, `user_id`, `space` |

::: warning Channel id vs. message id
`member.*` and `message.read` broadcast on the **channel's** channel (`toChannel(channelId: channel id, ...)`), where `channel_id` equals the channel key. `reaction.*` carry the affected `message_id` but still broadcast on the message's `channel_id`. All values in payloads are stringified.
:::

### Example payloads

::: code-group

```json [message.updated]
{
  "id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "type": "regular",
  "body": "edited body",
  "edited_at": "2026-06-30T10:15:00+00:00"
}
```

```json [reaction.added]
{
  "message_id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "emoji": "👍",
  "user_id": "42"
}
```

```json [member.added]
{
  "channel_id": "0191e7aa-...",
  "user_id": "57",
  "role": "member"
}
```

```json [message.read]
{
  "channel_id": "0191e7aa-...",
  "reader_id": "42",
  "last_read_message_id": "0191e8c0-..."
}
```

:::

## Viewer-scoped events

Most events fan out to a **channel** (`toChannel`) — everyone subscribed sees them. Two events instead fan out to a single viewer's **private user channel** (`toUser` → private `chatom.user.{userId}`), carrying state that is only meaningful *for that viewer*. They ride **alongside** the channel event, so a subscriber that only wants the shared fact can ignore them.

Their purpose is cross-session reconciliation: they let a viewer's **other** sessions — including ones not subscribed to the originating channel, such as a channel-list or a global unread badge — reconcile their own state without a refetch.

| Event | Fires with | Fanned to | Carries |
| --- | --- | --- | --- |
| `viewer.read` | `message.read` (on a real cursor advance) | the reader (`toUser`) | `channel_id`, `reader_id`, `last_read_message_id`, `unread_count`, `space` |
| `viewer.extension_state` | `extension.updated` (on a real instance transition) | the actor (`toUser`) | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `viewer_state`, `actor_id`, `idempotency_key`, `space` |

- **`viewer.read`** carries the reader's freshly-computed `unread_count` as-of the read action. It is gated by the same `readEvents` channel-type flag and the same real cursor advance as `message.read` — re-reading the same position stays silent.
- **`viewer.extension_state`** carries the actor's **own** projected [per-viewer state](/features/per-viewer-projection) for the instance (e.g. a poll's `voted` / `option_ids`), which the shared `extension.updated` payload deliberately omits (it carries only the shared `data` tally). It is emitted **only when the kind's handler implements `ProvidesViewerProjection`** — otherwise an honest skip: no event, no fabricated state. It is gated by the same real-transition condition as `extension.updated`.

::: tip Transition-or-noop, and `null` is silent
Both viewer-scoped events fire only on a **real** transition (a cursor that actually moved, an extension instance that actually changed) — never on a no-op repeat. And like every fan-out, with the `null` driver they are silently swallowed.
:::

::: warning `/broadcasting/auth` is the host's concern
chatom fans `viewer.*` out to the private `chatom.user.{userId}` channel but **does not** ship the channel authorization. The host app is responsible for authorizing `chatom.user.{id}` to the resolved chatom-actor whose id equals `{id}` (typically one line in `routes/channels.php`). The broadcasting transport and its auth endpoint are transport-agnostic host concerns the package never owns.
:::

On the client, subscribe to the user channel to reconcile a badge or a poll bit across tabs:

```js
window.Echo.private(`chatom.user.${myActorId}`)
    .listen('.viewer.read', (e) => setUnreadBadge(e.channel_id, e.unread_count))
    .listen('.viewer.extension_state', (e) => reconcileMyPollVote(e.instance_id, e.viewer_state))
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
    .listen('.message.created', (e) => appendMessage(e))
    .listen('.message.updated', (e) => patchMessage(e))
    .listen('.message.deleted', (e) => removeMessage(e))
    .listen('.reaction.added', (e) => addReaction(e))
    .listen('.reaction.removed', (e) => removeReaction(e))
    .listen('.member.added', (e) => addMember(e))
    .listen('.member.removed', (e) => removeMember(e))
    .listen('.message.read', (e) => advanceReadCursor(e))
```

::: tip Leading dot
chatom names events with the `as($event)` builder (e.g. `message.created`). Laravel Echo prefixes app-namespaced events; the leading `.` in `listen('.message.created', ...)` tells Echo to use the raw name as broadcast.
:::

### Using Redis instead

Set `CHATOM_BROADCAST=redis` and run a gateway that subscribes to the published channels. The `redis` driver publishes the same `{ event, data }` envelope Laravel's `RedisBroadcaster` emits, so an existing `laravel-echo-server` / soketi + redis setup understands chatom events without extra glue.

## Presence channels

chatom uses presence channels for **typing indicators** only. `TypingService::start` / `stop` touch a short-TTL key in the [`PresenceStore`](/reference/drivers) and broadcast over `toPresence` on the channel's presence channel:

```php
$this->manager->broadcastDriver()->toPresence(
    channelId: (string) $channel->getKey(),
    event: $event, // 'typing.started' | 'typing.stopped'
    payload: [
        'channel_id' => (string) $channel->getKey(),
        'user_id' => (string) $actor->getChatomId(),
    ],
);
```

::: warning Typing is not space-aware
Unlike the message and mutation paths, typing broadcasts resolve the **default** broadcast driver — the typing API carries no space context, so there is no space to read a `driverOverride('broadcast')` from. If you run space-specific broadcast transports, typing currently goes over the globally configured driver.
:::

Online presence (`heartbeat`, `markOffline`, `lastSeen`, `onlineInChannel`) is tracked in the `PresenceStore` and surfaces `PresenceChanged` domain events, but it does **not** broadcast through the `BroadcastDriver` — it is a read-side concern exposed through the presence endpoints and `PresenceService`. See [presence](/features/presence) for that side.

On the client, subscribe to the presence channel to render the typing affordance:

```js
window.Echo.join(`chatom.channel.${channelId}`)
    .here((members) => { /* current presence membership */ })
    .listen('.typing.started', (e) => showTyping(e.user_id))
    .listen('.typing.stopped', (e) => hideTyping(e.user_id))
```

::: tip You own channel authorization
chatom is headless: it never registers the broadcast auth callbacks. Authorize `chatom.channel.{id}`, `chatom.user.{id}` and the presence channels in your own `routes/channels.php`, typically by checking that the authenticated user is an active member of the channel.
:::

## Testing

Because the default driver is `null`, the domain runs end-to-end without any gateway and broadcasts are silently dropped — tests never need a running socket server. To assert that a fan-out happened, register a custom driver that records calls:

```php
app(ChatManager::class)->extend('broadcast', 'spy', fn () => $spy = new SpyBroadcastDriver);
config()->set('chatom.drivers.broadcast', 'spy');
```

See the [drivers reference](/reference/drivers) for the full `ChatManager::extend()` contract and per-space driver overrides.

## Related

- [Drivers reference](/reference/drivers) — `ChatManager`, `BroadcastDriver` and the other swappable transports
- [Spaces](/concepts/spaces) — per-space driver overrides
- [Send pipeline](/advanced/extending#custom-send-pipeline-pipes) — where `BroadcastMessage` sits among the stages
- [Webhooks & outbox](/realtime/webhooks) — the reliable, at-least-once side-channel (distinct from best-effort realtime)
