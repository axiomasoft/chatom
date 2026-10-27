---
title: Drivers reference
description: The Manager + Driver pattern behind chatom's swappable infrastructure — broadcast, storage, search, push and presence — with every contract, built-in driver, custom registration and per-space override.
---

# Drivers reference

chatom keeps its domain core free of infrastructure by routing every transport-level concern — realtime fan-out, attachment storage, full-text search, push notifications and ephemeral presence — through a small set of **driver contracts** resolved by a single **`ChatManager`** registry (the Laravel Manager pattern). You pick a driver by name in config, swap it per environment, override it per [space](/concepts/spaces), or register your own — and an unknown name **fails fast** instead of silently degrading.

[[toc]]

## The Manager + Driver pattern

There are two halves:

- A **driver contract** (interface) for each pluggable concern. The domain depends only on the interface, never on a concrete transport.
- The **`ChatManager`** (`Chatom\ChatManager`) — a registry that maps a config-keyed *name* (`echo`, `flysystem`, `database`, `redis`, …) to a registered factory, builds the instance lazily, and **caches resolved instances per type + name** (so each driver is effectively a singleton for the life of the manager).

`ChatManager` is bound as a singleton in the service provider, so the cache is process-wide:

```php
// ChatomServiceProvider
$this->app->singleton(
    ChatManager::class,
    static fn (Application $app): ChatManager => new ChatManager(container: $app),
);
```

There are exactly **five driver types**, each tied to one contract:

| Type key   | Contract                                          | Config key (env)                              | Core default | Default with the shipped adapters or companion |
| ---------- | ------------------------------------------------- | --------------------------------------------- | ------------ | ------------------------------------ |
| `broadcast`| `Chatom\Realtime\Contracts\BroadcastDriver`        | `chatom.drivers.broadcast` (`CHATOM_BROADCAST`)| `null`       | still `null`: set `echo` or `redis` explicitly (core adapter) |
| `storage`  | `Chatom\Storage\Contracts\StorageDriver`          | `chatom.drivers.storage` (`CHATOM_STORAGE`)    | `null`       | `flysystem` (chatom-attachments) |
| `push`     | `Chatom\Notifications\Contracts\PushDriver`        | `chatom.drivers.push` (`CHATOM_PUSH`)          | `null`       | — (no bundled push driver) |
| `search`   | `Chatom\Messages\Contracts\SearchDriver`           | `chatom.drivers.search` (`CHATOM_SEARCH`)      | `null`       | still `null`: set `database` explicitly (core adapter) |
| `presence` | `Chatom\Realtime\Contracts\PresenceStore`         | `chatom.drivers.presence` (`CHATOM_PRESENCE`)  | `array`      | still `array`: set `cache` or `redis` explicitly (core adapter) |

The broadcasting, presence and search adapters ship inside `axiomasoft/chatom` and are always registered, but they never become the default: the host picks `echo`/`redis` (broadcast), `cache`/`redis` (presence) or `database` (search) by name, and the core fallbacks (`null`, `array`, `null`) stay until it does. A module plugin may register its driver as the default for its type (storage resolves to `FlysystemStorageDriver` once the attachments module is on); that default applies while the config value is still the core default, and an explicit config value always wins.

You resolve a driver through the manager. Pass `null` (or omit the argument) to use the configured default; pass a name to force a specific driver:

```php
$manager = app(ChatManager::class);

$manager->broadcastDriver();          // chatom.drivers.broadcast (configured default)
$manager->broadcastDriver('redis');   // force the redis driver
$manager->storageDriver();            // chatom.drivers.storage
$manager->searchDriver('database');
$manager->pushDriver();
$manager->presenceStore('array');
```

The resolver methods are:

```php
public function broadcastDriver(?string $name = null): BroadcastDriver;
public function storageDriver(?string $name = null): StorageDriver;
public function pushDriver(?string $name = null): PushDriver;
public function searchDriver(?string $name = null): SearchDriver;
public function presenceStore(?string $name = null): PresenceStore;
```

::: tip You rarely call the manager directly
Operation stages and services resolve drivers for you. You reach for `ChatManager` only when registering a custom driver, or in advanced code that needs a specific transport. For typical use you just set `chatom.drivers.*` in config.
:::

## Driver contracts

Every contract is transport-agnostic and works on **scalar identifiers**, never Eloquent models, so an implementation can target any backend (or none).

### BroadcastDriver

`Chatom\Realtime\Contracts\BroadcastDriver` — realtime fan-out to a private channel, a single user, or a presence channel.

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

A configured broadcast destination records a durable `core.broadcast` row before commit and the relay delivers it at least once. Dropping that transport must never break a domain flow: the `null` driver is a valid choice and creates no delivery obligation. Presence and typing publications remain best effort. See [Realtime broadcasting](/packages/core/broadcasting) for channel naming and authorization.

### StorageDriver

`Chatom\Storage\Contracts\StorageDriver` — stores attachment binaries; only the returned URL/locator is persisted by the domain, the bytes stay behind the driver.

```php
use Illuminate\Http\UploadedFile;

interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string; // returns the persisted url/locator

    public function delete(string $url): bool;

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
```

::: warning Storage is not best-effort
A null broadcast or push driver creates no transport obligation. Faking a storage locator would persist a reference to bytes that were never written. The `null` storage driver therefore **throws** on `store()` (see below) rather than returning a phantom URL.
:::

### SearchDriver

`Chatom\Messages\Contracts\SearchDriver` — full-text search over the message bodies of one channel in one space. `search()` takes a `SearchQuery` (`SpaceId`, channel id, text, limit, cursor) and answers a `SearchResult`: message ids, best first, and the cursor of the next page. Core reads the ids back in that space and shows only what the viewer may see, so a driver has no indexing methods and its ids are never trusted.

```php
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;

interface SearchDriver
{
    public function search(SearchQuery $query): SearchResult;
}
```

See [Search](/packages/core/search) for how `SearchService` consumes the result.

### PushDriver

`Chatom\Notifications\Contracts\PushDriver` — push notifications to offline recipients, carrying a `PushNotificationData` payload (`title`, `body`, provider-agnostic `data`).

```php
use Chatom\Actors\Data\ActorRef;
use Chatom\Notifications\Data\PushNotificationData;

interface PushDriver
{
    public function send(ActorRef $recipient, PushNotificationData $notification): void;

    /** @param list<ActorRef> $recipients */
    public function sendBulk(array $recipients, PushNotificationData $notification): void;
}
```

Push is optional. The `null` driver is the default and creates no obligation. A configured non-null driver in the default `durable` mode records one `core.push.fanout` intent before commit; a staging failure rolls the operation back, and a transport failure retries that intent. `legacy_after_commit` is the migration-only best-effort bulk path and is not the target guarantee.

### PresenceStore

`Chatom\Realtime\Contracts\PresenceStore` — an **ephemeral, TTL-based** store for online and typing state. Backed by Redis / Cache / Array — never the database. Keys are bare logical strings; each store maps them to its own namespace internally.

```php
use Carbon\CarbonInterface;

interface PresenceStore
{
    public function touch(string $key, int $ttlSeconds): void;

    public function forget(string $key): void;

    public function exists(string $key): bool;

    /** @return array<int, string> */
    public function keys(string $pattern): array; // glob/fnmatch pattern

    public function lastTouchedAt(string $key): ?CarbonInterface;
}
```

::: tip Presence lives in `chatom.drivers.presence`, TTLs live in `chatom.presence`
The store backend is chosen by `chatom.drivers.presence`; the heartbeat (`30s`) and typing (`5s`) TTLs are separate keys under `chatom.presence`. See [Read receipts, typing & presence](/packages/core/presence).
:::

## Built-in drivers

Every contract ships with a zero-dependency default and, where it makes sense, real production drivers. Names below are the values you put in `chatom.drivers.*`.

### Broadcast

| Name    | Class                                                | Behaviour |
| ------- | ---------------------------------------------------- | --------- |
| `null`  | `Chatom\Realtime\Internal\Drivers\NullBroadcastDriver`       | No-op — swallows every event. Tests, CI, "no realtime" deployments. **Default.** |
| `echo`  | `Chatom\Broadcasting\Internal\Drivers\LaravelEchoBroadcastDriver`| Fans out over Laravel's broadcasting stack (Echo + Reverb/Pusher/Ably) via anonymous events. The connection (reverb/pusher/redis-via-Echo) is *your* `config/broadcasting.php`. |
| `redis` | `Chatom\Broadcasting\Internal\Drivers\RedisBroadcastDriver`      | Publishes a `{ event, data }` JSON envelope to Redis pub/sub, mirroring Laravel's `RedisBroadcaster` format so an existing Echo + redis subscriber understands it. |

Both real drivers name channels through the bound `Chatom\Realtime\Contracts\ChannelNamer`: private `chatom.channel.{id}` in the default space and `chatom.space.{space}.channel.{id}` in any other, private `chatom.user.{type}:{id}`, and presence channels named as the private ones. chatom never owns the channel auth callbacks — you authorize them in your own `routes/channels.php`.

### Storage

| Name        | Class                                          | Behaviour |
| ----------- | ---------------------------------------------- | --------- |
| `flysystem` | `Chatom\Attachments\Internal\Drivers\FlysystemStorageDriver`| Writes to the configured `chatom-attachments.disk` (any Flysystem adapter: local, S3, …) and returns its public URL. `temporaryUrl()` degrades to the plain URL on disks that can't sign one. **Default.** |
| `null`      | `Chatom\Storage\Internal\Drivers\NullStorageDriver`     | Fail-fast: `store()` throws `StorageDriverUnavailableException`; `delete()` returns `false`; `temporaryUrl()` is an identity pass-through. |

### Search

| Name       | Class                                         | Behaviour |
| ---------- | --------------------------------------------- | --------- |
| `database` | `Chatom\Search\Internal\Drivers\DatabaseSearchDriver`  | Zero-infrastructure: the messages table *is* the index. `search()` runs a portable, case-insensitive `LIKE` over message bodies, scoped to the channel and to the space of the query. **Default.** |
| `null`     | `Chatom\Messages\Internal\Drivers\NullSearchDriver`      | No-op: every query returns no ids. Degrades gracefully (no hits, never an error). |

The `database` driver resolves the `Message` model of the query's space — a per-space `Message` subclass on its own table is searched correctly.

### Push

| Name   | Class                                  | Behaviour |
| ------ | -------------------------------------- | --------- |
| `null` | `Chatom\Notifications\Internal\Drivers\NullPushDriver`   | No-op: drops notifications silently. FCM/APNs drivers are add-ons you register yourself. **Default and only built-in.** |

### Presence

| Name    | Class                                     | Behaviour |
| ------- | ----------------------------------------- | --------- |
| `cache` | `Chatom\Presence\Internal\Drivers\CachePresenceStore`      | TTL delegated to the cache store; keeps an auxiliary index so `keys()` can enumerate. Works on any cache backend. **Default.** |
| `array` | `Chatom\Realtime\Internal\Drivers\ArrayPresenceStore`      | In-memory, single-process; state lives only for the instance lifetime. Tests / single-process use. |
| `redis` | `Chatom\Presence\Internal\Drivers\RedisPresenceStore`      | Each key is a Redis string with `SET … EX` self-expiry; connection resolved lazily per command. Multi-process / multi-server deployments. |

## Config keys

All driver wiring lives under `chatom.drivers` in `config/chatom.php`, each backed by an env var:

```php
// config/chatom.php
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo | redis | null
    'storage'   => env('CHATOM_STORAGE',   'flysystem'),// flysystem | null
    'push'      => env('CHATOM_PUSH',       'null'),     // null | <custom>
    'search'    => env('CHATOM_SEARCH',    'database'),  // database | null
    'presence'  => env('CHATOM_PRESENCE',  'cache'),     // cache | array | redis
],

// TTLs for the presence store (seconds) — separate from the driver choice
'presence' => [
    'heartbeat_ttl' => 30,
    'typing_ttl'    => 5,
],
```

```ini
# .env — a realtime, S3-backed deployment
CHATOM_BROADCAST=echo
CHATOM_STORAGE=flysystem
CHATOM_PRESENCE=redis
CHATOM_SEARCH=database
CHATOM_PUSH=null
```

::: tip Driver name vs. backend connection
The driver *name* selects a chatom driver. Where that driver wraps a Laravel subsystem, the actual connection is your app's own config — broadcasting via `config/broadcasting.php`, storage disk via `chatom-attachments.disk`, presence cache/redis via your cache/redis config. chatom owns the *which*, your app owns the *where*.
:::

See [Configuration](/reference/configuration) for the full config reference.

## Registering a custom driver

Declare a `DriverFactory` class in a plugin's `register()` method, then register that plugin from the service provider's `register()` with `Plugins::add()`. The factory receives the container, the `DriverKind` and the requested driver name and returns the port of that kind; any other port fails resolution with `StorageDriverUnavailableException`. The same kind and name from two plugins is a compile error. Core checks contribution keys and namespaces when it compiles the graph.

```php
use Chatom\Actors\Data\ActorRef;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;

final class FcmPushDriver implements PushDriver
{
    public function __construct(private readonly FcmClient $client) {}

    public function send(ActorRef $recipient, PushNotificationData $notification): void
    {
        $this->client->push((string) $recipient, $notification->title, $notification->body, $notification->data);
    }

    public function sendBulk(array $recipients, PushNotificationData $notification): void
    {
        foreach ($recipients as $recipient) {
            $this->send($recipient, $notification);
        }
    }
}

final class FcmDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return new FcmPushDriver(client: $container->make(FcmClient::class));
    }
}

// Inside your Plugin::register(PluginRegistrar $registrar):
$registrar->driver(DriverKind::Push, 'fcm', FcmDriverFactory::class);
```

Then select it in config:

```ini
CHATOM_PUSH=fcm
```

The same shape works for `broadcast`, `storage`, `search` and `presence`. The result is cached per type and name. Set `default: true` to supply a default while the host keeps the core fallback; an explicit host choice wins. Unknown driver types, duplicate names and names that collide with core built-ins are rejected during graph compilation.

See [Extending chatom](/advanced/extending) for the broader extension surface (operation stages, spaces, channel types).

## Per-space driver override

A [space](/concepts/spaces) can override a driver for its own embedding without touching global config. The rule is **space-override ?? global**: the space names a driver and that is used instead of the configured default; if the space sets nothing, the global `chatom.drivers.*` applies.

Set overrides fluently when configuring the space:

```php
use Chatom\Spaces\Space;

public function space(Space $space): Space
{
    return $space
        ->id('support')
        ->driver('broadcast', 'redis')        // one kind
        ->drivers([                            // or several at once
            'storage' => 'flysystem',
            'search'  => 'database',
        ]);
}
```

The override is read back via `Space::driverOverride(string $kind): ?string`, which returns the space's name for that kind or `null`. Consumers pass it straight to the manager, where `null` falls back to the configured default — the two-line pattern you'll see throughout the core:

```php
// e.g. a broadcasting AfterCommit stage
$driver = $this->spaces->get($data->space ?? 'default')->driverOverride('broadcast');

$this->manager->broadcastDriver($driver)->toChannel(/* … */);
```

Which kinds are actually wired to a consumer today:

| Kind        | Consumer that honours the override                                  |
| ----------- | ------------------------------------------------------------------- |
| `broadcast` | broadcasting package `AfterCommit` stages                           |
| `push`      | `core.notify-offline` stage                                          |
| `storage`   | `AttachmentService`                                                 |
| `search`    | `SearchService` (inert while the `null` search driver is active)    |

::: warning `presence` has no per-space override
Presence/typing state has no space context at the point it is touched, so `Space::driverOverride('presence')` is not consulted — the global `chatom.drivers.presence` always applies. You can still *store* a `presence` override on a space, but nothing reads it today.
:::

## Fail-fast on an unknown driver

chatom never silently falls back to a no-op when a configured driver is wrong — config flags mean exactly what they say. Resolution fails fast in three distinct ways:

**1. Configured name not registered** — you set `chatom.drivers.broadcast=pusher` but never registered a `pusher` broadcast driver:

```
Chatom [broadcast] driver [pusher] is not registered. Available: null, echo, redis.
Register it via PluginRegistrar::driver() or fix chatom.drivers.broadcast.
```

**2. Nothing configured** — `chatom.drivers.<type>` is empty or not a string:

```
No chatom [broadcast] driver configured. Set chatom.drivers.broadcast to one of: null, echo, redis.
```

**3. Unknown driver *type*** — you called `extend()` (or otherwise resolved) with a type outside the five:

```
Unknown chatom driver type [sms]. Available: broadcast, storage, push, search, presence.
```

All three throw `InvalidArgumentException`. Separately, the **`null` storage driver throws** `Chatom\Storage\Exceptions\StorageDriverUnavailableException` on `store()` — storing an attachment with no real storage backend is a data-integrity error, not a no-op, so it surfaces as a clear failure rather than a phantom URL:

```
Cannot store attachment: chatom storage driver is [null].
Configure a real driver (e.g. flysystem) via chatom.drivers.storage.
```

::: tip Why fail-fast matters
A silent fallback would let a misconfigured production deployment *look* healthy while dropping every realtime event or losing every uploaded file. By raising at resolution time with the list of valid names, chatom turns a configuration typo into an immediate, actionable error.
:::

## See also

- [Spaces (embeddable modules)](/concepts/spaces) — per-space overrides, table/model/feature isolation
- [Realtime broadcasting](/packages/core/broadcasting) — channel naming, authorization, the broadcast pipeline
- [Attachments API](/packages/attachments/attachments) — storage and search drivers in context
- [Read receipts, typing & presence](/packages/core/presence) — the presence store in context
- [Extending chatom](/advanced/extending) — operation stages, spaces and channel-type extension points
- [Configuration](/reference/configuration) — every config key
