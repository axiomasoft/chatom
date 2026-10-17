---
title: Read receipts, typing & presence
---
<!-- Generated from packages/core/docs/presence.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Read receipts, typing & presence

These three features tell a chat UI **who has read what**, **who is typing right now**, and **who is online** — without a per-message read table, without a typing table, and without a presence column on any model. Read state is a single moving cursor per member; typing and presence are short-lived TTL keys in a swappable `PresenceStore` (Array / Cache / Redis) that self-expire, so a dropped client falls silent on its own.

::: info Which parts are opt-in
Read receipts (`POST .../read`, `GET .../unread`, `MessagesRead`) are always available. The presence heartbeat and online endpoints (`presence`) and the typing endpoints (`typing`) load only when `chatom.route.endpoints` lists the group; the `cache` and `redis` presence stores are always installed and chosen with `chatom.drivers.presence`. Both are described here because UIs use them together.
:::

[[toc]]

## At a glance

| Feature | Where state lives | Self-expires? | Event (transition-only) | REST |
| --- | --- | --- | --- | --- |
| Read receipts | Member row: `last_read_message_id`, `last_read_at` | No (durable cursor) | `MessagesRead` | `POST .../read`, `GET .../unread` |
| Typing | `PresenceStore` key `typing:{channelId}:{userId}` | Yes (typing TTL, default 5s) | `TypingStarted` / `TypingStopped` | `POST .../typing/start`, `POST .../typing/stop` |
| Presence | `PresenceStore` key `online:{userId}` | Yes (heartbeat TTL, default 30s) | `PresenceChanged` | `POST presence/heartbeat`, `GET .../online` |

::: tip Design invariant
Both presence services and the read-receipt cursor fire their domain event **only on a real state transition**, never on every refreshing call. A heartbeat that merely extends an already-online TTL is silent; re-marking a channel read at the position you already hold is silent. Listeners and realtime fan-out never see a spurious read or a spurious "came online".
:::

---

## Read receipts — a cursor, not a fan-out

chatom does **not** write one read row per recipient per message. Each member carries a single read **cursor** on their member row:

- `last_read_message_id` — the last message they have read,
- `last_read_at` — when that happened,

plus a denormalised unread counter that is reset on advance. Unread is then **computed on demand** from the cursor — there is no detailed-reads table and no per-recipient fan-out to maintain. This is the F7 read-state model.

### Marking a channel read

`ReadReceiptService::markRead()` advances the reader's cursor and (only on real movement) fires `MessagesRead`:

```php
use Chatom\Facades\Chatom;
use Chatom\ReadState\Data\MarkRead;

// Mark the channel read up to its latest message (the default).
Chatom::readState()->markRead(new MarkRead($channelId, $userRef));

// Or mark read up to a specific message (e.g. the last one rendered on screen).
Chatom::readState()->markRead(new MarkRead($channelId, $userRef, $messageId));
```

What it does, in order:

1. Resolves the reader's membership on the channel's space. **If the reader is not an active member, it is a no-op.**
2. Picks the target message — `$upTo` when given, otherwise the channel's latest message. **If the channel has no messages, it is a no-op.**
3. Writes `last_read_message_id` / `last_read_at` and resets the unread counter.
4. Compares the new cursor to the old one. `MessagesRead` is dispatched **only when the cursor actually moved forward** — re-marking the same position advances nothing and stays silent.

::: warning Forward-advance only
`MessagesRead` is a state-transition fact, not a request acknowledgement. If a client re-sends "mark read" for a position the member already holds, the write happens but **no event fires**. Build your realtime read-receipt fan-out on `MessagesRead`, not on the HTTP call, and you will never broadcast a duplicate read.
:::

### Unread counts

```php
// Unread in one channel for one actor.
$count = Chatom::readState()->unreadCount(new UnreadCount($channelId, $userRef));

// Unread across every channel the actor is an active member of.
$badge = Chatom::readState()->totalUnread(new TotalUnread($userRef));
$badge = Chatom::readState()->totalUnread(new TotalUnread($userRef, SpaceId::from('support')));
```

The count is derived from the cursor: it counts messages **after** `last_read_message_id`, and deliberately **excludes**:

- the reader's **own** messages (you never have unread of your own),
- **silent** messages (sent with `silent: true`),
- **soft-deleted** messages.

A non-member's unread count is `0`. `totalUnread()` simply sums each channel's cursor-derived count across the actor's memberships.

### Who read a message

`readBy()` answers "who has read this message" by reading member cursors — not a reads table:

```php
use Chatom\Members\Models\ChannelMember;

$readers = Chatom::readState()->readBy(new ReadBy($messageId)); // list<ActorRef>
```

It returns the channel's active members whose cursor reached **at or past** the message — concretely, those whose `last_read_at` is greater than or equal to the message's `created_at`. The **sender is excluded**.

::: warning Aggregate over active members
`readBy()` is an aggregate over the channel's active-member set, derived from cursors. For very large channels, page the active-member set yourself rather than asking for the whole read-by list at once.
:::

### REST — read receipts

Both endpoints are **view-authorized**: the actor must pass the channel's `view` policy (otherwise a `403 not_a_member`). An unknown channel id yields `404 channel_not_found`.

#### `POST channels/{channel}/read` — mark read

Body (all optional):

| Field | Type | Notes |
| --- | --- | --- |
| `up_to` | string \| null | Message id to advance the cursor to. Absent / null → the channel's latest. |
| `space` | string | Space selector; absent → default space. |

::: code-group
```http [Request]
POST /api/v1/chatom/channels/01J.../read
Content-Type: application/json

{ "up_to": "01J9F4K8MESSAGE..." }
```
```json [200 OK]
{
  "channel_id": "01J9F4K8CHANNEL...",
  "unread_count": 0
}
```
:::

The response echoes the channel id and the **freshly recomputed** unread count for the actor.

#### `GET channels/{channel}/unread` — read the count

::: code-group
```http [Request]
GET /api/v1/chatom/channels/01J.../unread
```
```json [200 OK]
{
  "channel_id": "01J9F4K8CHANNEL...",
  "unread_count": 12
}
```
:::

---

## Typing indicators — ephemeral by design

Typing state is a short-TTL key in the `PresenceStore`, shaped `typing:{channelId}:{userId}`. A live key means "still typing"; it self-expires after the typing TTL (`presence.typing_ttl`, default **5 seconds**), so a client that crashes mid-message stops typing without ever sending a "stop". Typing **never** touches the database and **never** fans out through the message tables — this is the F10 ephemeral model.

```php
use Chatom\Facades\Chatom;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Realtime\Data\StopTyping;
use Chatom\Realtime\Data\TypingIn;

// Refresh the typing key, fire TypingStarted, broadcast typing.started.
Chatom::realtime()->startTyping(new StartTyping($channelId, $userRef));

// Clear the key, fire TypingStopped, broadcast typing.stopped.
Chatom::realtime()->stopTyping(new StopTyping($channelId, $userRef));

// Ids of actors currently typing (live keys; expired ones are already gone).
$actors = Chatom::realtime()->typing(new TypingIn($channelId)); // list<ActorRef>
```

`start()` should be called repeatedly while the user types (the call refreshes the TTL); you do not need an explicit `stop()` if the user simply stops — the key expires. Each `start` / `stop` also broadcasts on the channel's **presence channel** over the configured `BroadcastDriver` (with the `Null` driver this is silent):

| Service call | Domain event | Broadcast event | Payload |
| --- | --- | --- | --- |
| `start()` | `TypingStarted` | `typing.started` | `{ channel_id, user_id }` |
| `stop()` | `TypingStopped` | `typing.stopped` | `{ channel_id, user_id }` |

::: warning Typing broadcast uses the default driver
Unlike the message send pipeline, the typing broadcast resolves the broadcast driver **without a space-level override**: the typing API carries no space context, so there is no space to read a `driverOverride('broadcast')` from. The default driver is used by design. A space-aware typing broadcast is deferred until the typing API gains a space selector.
:::

### REST — typing

Both endpoints are view-authorized and return **`204 No Content`**.

| Method | Path | Effect |
| --- | --- | --- |
| `POST` | `channels/{channel}/typing/start` | `TypingService::start()` |
| `POST` | `channels/{channel}/typing/stop` | `TypingService::stop()` |

```http
POST /api/v1/chatom/channels/01J.../typing/start
→ 204 No Content
```

---

## Presence & heartbeat — ephemeral by design

Online state is the same idea as typing: a short-TTL key `online:{userId}` in the `PresenceStore`. The client calls `heartbeat()` on an interval; the key self-expires after the heartbeat TTL (`presence.heartbeat_ttl`, default **30 seconds**), so a dropped client goes offline with no explicit signal. Presence is never stored in the database.

::: tip Pick a heartbeat interval below the TTL
Send a heartbeat comfortably more often than `presence.heartbeat_ttl` (e.g. every ~20s for the default 30s TTL) so a single dropped request does not flap the user offline.
:::

```php
use Chatom\Facades\Chatom;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\MarkOffline;
use Chatom\Realtime\Data\OnlineIn;
use Chatom\Realtime\Data\PresenceOf;

// Refresh the online key. Fires PresenceChanged(online: true) ONLY on offline → online.
Chatom::realtime()->heartbeat(new Heartbeat($userRef));

// Force offline now. Fires PresenceChanged(online: false) ONLY if they were online.
Chatom::realtime()->markOffline(new MarkOffline($userRef));

// State queries.
$isOnline = Chatom::realtime()->isOnline(new PresenceOf($userRef));
$online   = Chatom::realtime()->online(new OnlineIn($channelId)); // list<ActorRef>
$lastSeen = Chatom::realtime()->lastSeen(new PresenceOf($userRef)); // ?DateTimeImmutable
```

- `heartbeat()` refreshes the TTL every call but dispatches `PresenceChanged(online: true)` **only** on the transition from offline to online — repeated heartbeats while already online are silent.
- `markOffline()` clears the key and dispatches `PresenceChanged(online: false)` **only** if the actor was online; a no-op (and silent) otherwise.
- `onlineInChannel()` lists the channel's **active members** whose `online:{userId}` key is still live.
- `lastSeen()` returns the timestamp of the last heartbeat (when the key was last touched), or `null` once it has expired / was never set.

::: tip Same key, offline push
The `online:{userId}` key shape is the same convention the send pipeline's `NotifyOfflineMembers` stage reads to decide offline push fan-out — presence and "should I push?" share one source of truth.
:::

### REST — presence

#### `POST presence/heartbeat` — refresh online TTL

This endpoint is **not** channel-scoped: it acts on the resolved acting user and returns **`204 No Content`**.

```http
POST /api/v1/chatom/presence/heartbeat
→ 204 No Content
```

#### `GET channels/{channel}/online` — who is online here

View-authorized. Returns the ids of the channel's currently-online active members.

::: code-group
```http [Request]
GET /api/v1/chatom/channels/01J.../online
```
```json [200 OK]
{
  "channel_id": "01J9F4K8CHANNEL...",
  "online": ["42", "17", "1003"]
}
```
:::

---

## The PresenceStore contract

Typing and presence both go through one small, swappable interface — `Chatom\Realtime\Contracts\PresenceStore`. It is **TTL-based and ephemeral**, backed by Redis / Cache / Array, **never the database**:

```php
namespace Chatom\Realtime\Contracts;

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

The services speak **bare logical keys** (`online:{id}`, `typing:{channelId}:{userId}`); each store maps to/from its own internal namespace.

### Built-in implementations

| Name | Class | Backing | Use it for |
| --- | --- | --- | --- |
| `array` | `Chatom\Realtime\Internal\Drivers\ArrayPresenceStore` | In-process array | Tests and single-process use |
| `cache` | `Chatom\Presence\Internal\Drivers\CachePresenceStore` | Laravel cache repository | Default; any single cache store |
| `redis` | `Chatom\Presence\Internal\Drivers\RedisPresenceStore` | Redis (lazy connection) | Multi-process / multi-server |

::: details ArrayPresenceStore — in-memory, single process
State lives only for the lifetime of the instance, so nothing leaks between requests. Expiry is evaluated lazily on read: a key past its TTL reports as absent and is pruned. `keys()` uses `fnmatch` over the live entries. Ideal for tests.
:::

::: details CachePresenceStore — cache-backed (default)
TTL is delegated to the cache store via `put`/`has`, so entries self-expire. Because most cache drivers expose no key scan, it keeps an **auxiliary index** (a namespaced cache entry holding the set of live keys) refreshed on every `touch`/`forget`; `keys()` reads that index, re-validates each member against the store, prunes the dead ones, and applies `fnmatch`.

Compromise: the index is itself an ordinary cache value. If the cache is flushed or the index entry is independently evicted, `keys()` degrades to "no live keys" until the next `touch` repopulates it — but `exists()` / `lastTouchedAt()` for an individual key stay correct regardless, since they read the key directly. That is acceptable for presence/typing, where a missed enumeration only delays a heartbeat and never corrupts state.
:::

::: details RedisPresenceStore — multi-process / multi-server
Each key is a Redis string holding its touched-at unix timestamp, with TTL delegated to Redis via `SET ... EX`, so entries self-expire. The connection is resolved **lazily, per command**, through the injected Redis factory: building the store never opens a socket, so `presenceStore('redis')` resolves cleanly even where no live Redis is reachable (tests/CI).

`keys(pattern)` is implemented with the Redis `KEYS` command. `KEYS` is O(N) over the keyspace and blocks the server, so it is fine for the modest presence keyspace but **not a hot path**. A production hardening is a non-blocking `SCAN` loop; `KEYS` is the portable baseline because Laravel's `scan()` wrapper has divergent cursor semantics between phpredis and predis.
:::

### Selecting and swapping the store

The store is chosen by the `drivers.presence` config key (default `cache`, env `CHATOM_PRESENCE`) and resolved through `ChatManager::presenceStore()`:

```php
'drivers' => [
    'presence' => env('CHATOM_PRESENCE', 'cache'), // cache | array | redis
],

'presence' => [
    'heartbeat_ttl' => 30, // seconds an online key lives between heartbeats
    'typing_ttl'    => 5,   // seconds a typing key lives between keystrokes
],
```

Register your own implementation in a plugin — implement `PresenceStore` and provide a `DriverFactory`:

```php
// Inside your plugin's register(PluginRegistrar $registrar):
$registrar->driver(DriverKind::Presence, 'my-store', MyPresenceDriverFactory::class);
```

Then point config at it: `'presence' => 'my-store'`. See the [drivers reference](/reference/drivers) for the full driver-manager pattern.

---

## Events

All three features emit transition-only domain facts. Hang listeners off these to drive realtime UI, analytics, or webhooks.

| Event | Namespace | Fires when | Carries |
| --- | --- | --- | --- |
| `MessagesRead` | `Chatom\ReadState\Events` | The watermark moves **forward** | `Channel $channel`, `Actor $reader`, `string $lastReadMessageId` |
| `TypingStarted` | `Chatom\Realtime\Events` | `realtime()->startTyping()` | `Channel $channel`, `Actor $actor` |
| `TypingStopped` | `Chatom\Realtime\Events` | `realtime()->stopTyping()` | `Channel $channel`, `Actor $actor` |
| `PresenceChanged` | `Chatom\Realtime\Events` | Online state **transitions** | `Actor $actor`, `bool $online` |

See [Events & console commands](/reference/events-and-commands) for the full event catalogue.

---

## Notes & related

- All channel-scoped endpoints here require the acting user to pass the channel's **`view`** policy; the acting `Actor` is resolved by the `chatom.user` middleware, which returns `401` when no user can be resolved.
- Enable the endpoints with `chatom.route.endpoints` (`['presence', 'typing']`); a group that is not listed registers no route.
- The route prefix is configurable (`route.prefix`, default `api/v1/chatom`); paths above use that default.
- Read state, typing and presence each broadcast / fan out independently of the message tables — see [Realtime broadcasting](/packages/core/broadcasting).
- For the full HTTP surface and error-code mapping, see the [REST API reference](/reference/rest-api).
- For per-space isolation of members, channels and drivers, see [Spaces](/concepts/spaces).

## Query to index

Presence owns no tables.
