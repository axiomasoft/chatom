---
title: Extending chatom
---

# Extending chatom

chatom is built to be extended without ever patching the package: writes use compiled
operation pipelines, infrastructure sits behind driver interfaces, spaces override
behaviour per embedding, and the agent/bot layer is a backend-agnostic seam. This page
walks the extension points — custom stages, custom drivers, per-space overrides, the
agent seam, id strategies and how to test against the package — and ends with the
scaling levers and the SaaS boundary that stay out of core.

[[toc]]

## Custom operation stages

Register a stage with `StageDefinition`, using an operation, phase and core anchors. Core authorization, locking and persistence remain mandatory. A Validate stage can reject a send before any database write; contributed database writes belong in Project or Record.

```php
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;

final class RejectSpam implements Stage
{
    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);
        if (str_contains(mb_strtolower($data->body()), 'buy now')) {
            throw new MessageRejectedException(reason: 'spam');
        }
    }
}

$space->stage(StageDefinition::make('app.reject-spam')
    ->for('message.send')->in(Phase::Validate)->handledBy(RejectSpam::class));
```

Inspect the compiled order with `php artisan chatom:pipelines message.send`. Stage contexts are distinct per operation and are never installed on the container. The public `Messages\Pipeline\SentMessage` fact is available from Persist onward; Project stages can hydrate their contributed relations on its public model. See [Operation pipelines](/advanced/pipelines) and [ADR-0005](/adr/ADR-0005-operation-facts-at-package-seams).

## Custom drivers

chatom's infrastructure is swappable behind five driver contracts, resolved through the
`ChatManager` registry (the Laravel Manager pattern). Built-ins cover the
zero-dependency defaults (Null transports, Array/Cache presence) and the real drivers
(Echo/Redis broadcast, Flysystem storage, Database search, Redis presence). See the
[drivers reference](/reference/drivers) for the full contracts.

| Type | Contract | Built-ins (names) |
| --- | --- | --- |
| Broadcast | `Contracts\Drivers\BroadcastDriver` | `echo`, `redis`, `null` |
| Storage | `Contracts\Drivers\StorageDriver` | `flysystem`, `null` |
| Search | `Contracts\Drivers\SearchDriver` | `database`, `null` |
| Push | `Contracts\Drivers\PushDriver` | `null` |
| Presence | `Contracts\Presence\PresenceStore` | `cache`, `array`, `redis` |

### Implement a contract

A custom driver is just a class that implements the contract. For example, a
Meilisearch-backed search driver:

```php
namespace App\Chat\Search;

use Chatom\Messages\Contracts\SearchDriver;
use Illuminate\Support\Collection;
use Meilisearch\Client;

final readonly class MeilisearchSearchDriver implements SearchDriver
{
    public function __construct(
        private Client $client,
    ) {}

    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void
    {
        $this->client->index("chatom_{$channelId}")->addDocuments([
            ['id' => $messageId, 'body' => $body, ...$meta],
        ]);
    }

    public function deleteMessage(string $messageId): void
    {
        // delete by id across the relevant index
    }

    public function search(string $channelId, string $query, int $limit = 20): Collection
    {
        $hits = $this->client->index("chatom_{$channelId}")->search($query, ['limit' => $limit]);

        return collect($hits->getHits())->pluck('id');
    }
}
```

### Register it with the ChatManager

Register the driver under its type and name from a service provider's `boot()`, then
point config (or a space override) at the name:

```php
use Chatom\ChatManager;
use Illuminate\Contracts\Container\Container;

public function boot(): void
{
    $this->app->make(ChatManager::class)->extend(
        type: 'search',
        name: 'meilisearch',
        factory: static fn (Container $app): SearchDriver => $app->make(\App\Chat\Search\MeilisearchSearchDriver::class),
    );
}
```

```php
// config/chatom.php
'drivers' => [
    'search' => env('CHATOM_SEARCH', 'meilisearch'),
],
```

`extend()` accepts the types `broadcast | storage | push | search | presence`. It
overrides any built-in of the same name and clears the cached instance so the next
resolution rebuilds it.

::: warning Config means what it says
Resolving an unknown or unregistered driver name **fails fast** with a clear
`InvalidArgumentException` (it names the available drivers) rather than silently falling
back. If you set `chatom.drivers.search = 'meilisearch'` but never called `extend()`,
the first search throws — register the driver first.
:::

## Per-space overrides (recap)

A space can declare operation stages with `stage(StageDefinition)`, as well as policy, driver and typed setting overrides. Contributions extend the fixed core chain and cannot remove its mandatory stages.

## The agent / bot seam

chatom never owns the "brains" of a bot. The core exposes a **backend-agnostic seam**;
the actual agent implementations live in an adapter package (the
[botkit bridge is a separate package](#roadmap), not part of core).

Two contracts make up the seam:

```php
namespace Chatom\Contracts;

// Marks a Actor member as an agent (bot). The handler key routes the
// agent to its AgentHandler; the "brains" live in an adapter, never in core.
interface Agent extends Actor
{
    public function handlerKey(): string;
}

// Backend-agnostic seam that produces an agent's reply to an incoming message.
// Returns the reply body, or null to stay silent.
interface AgentHandler
{
    public function handle(SendMessageInput $incoming, string $channelId): ?string;
}
```

Because `Agent` extends [`Actor`](#id-strategies-and-the-actor-seam), a bot is
a first-class member — it appears as a member, can send and receive, and obeys the
same grants as any other actor. `handlerKey()` routes the agent to its `AgentHandler`,
whose `handle()` returns the reply body (or `null` to stay silent). The handler receives
the incoming `SendMessageInput` and the channel id, so it can reply through the normal
`MessageService::send()` path.

::: tip Where the bridge lives
chatom keeps only the contracts. A bridge such as **chatom-botkit** registers botkit
bot-agents as `Actor` members and supplies the `AgentHandler` implementations —
it depends on both chatom and botkit, while the core never depends on botkit. This
preserves the dependency direction: domain core stays free of any specific agent
framework.
:::

## Id strategies and the Actor seam

### Actor

chatom never owns the identity layer. Any member — a user, a bot, a guest —
implements `Actor` on the consumer's own model (the `InteractsWithChatom` trait gives
a default implementation):

```php
namespace Chatom\Contracts;

interface Actor
{
    public function getChatomId(): string|int;
    public function getChatomName(): string;
    public function getChatomAvatar(): ?string;
}
```

For headless setups where chatom does not own authentication, the acting `Actor` is
produced by an `ActorProvider`. The default `EloquentUserProvider` owns the stable
`user` type, reads the guard's authenticated user and resolves ids via
`chatom.actors.user_model`. Add providers for bots or other actor tables:

```php
namespace App\Chat;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final readonly class ApiTokenActorProvider implements ActorProvider
{
    public function type(): string { return 'user'; }

    public function kind(): ActorKind { return ActorKind::Human; }

    public function resolveMany(array $ids): array { /* id => Actor */ }

    public function recognizes(Actor $actor): bool { return $actor instanceof \App\Models\User; }

    public function fromRequest(Request $request): ?Actor
    {
        return $request->user() instanceof Actor ? $request->user() : null;
    }
}
```

```php
// config/chatom.php
'actors' => [
    'providers' => [\App\Chat\ApiTokenActorProvider::class],
    'user_model' => \App\Models\User::class,
    'default_type' => 'user',
],
```

The `chatom.user` middleware runs the resolver per request; on a protected route, an
unresolved actor is a hard `401`.

### Id strategies

Primary keys are pluggable per the `IdStrategy` contract, so "uuid7 vs ulid vs bigint"
is decided by config (`chatom.ids.default`, env `CHATOM_ID_STRATEGY`) — or per space via
`Space::idStrategy()` — rather than hardcoded in migrations:

```php
namespace Chatom\Contracts;

use Illuminate\Database\Schema\Blueprint;

interface IdStrategy
{
    public function key(Blueprint $table, string $column = 'id'): void;
    public function reference(Blueprint $table, string $column, bool $nullable = false): void;
    public function actor(Blueprint $table, string $column, bool $nullable = false): void;
    public function cast(): string;

    /** @return class-string|null  Model concern (trait), or null for bigint. */
    public function modelConcern(): ?string;
}
```

Three strategies ship out of the box:

| Key | Class | Column shape | Model concern |
| --- | --- | --- | --- |
| `uuid7` (default) | `Schema\Uuid7Ids` | `uuid` primary, time-sortable | `HasUuids` (generates UUIDv7 on Laravel 12/13) |
| `ulid` | `Schema\UlidIds` | `ulid` primary (26-char Crockford base32) | `HasUlids` |
| `bigint` | `Schema\AutoIncrementIds` | `id()` auto-increment; `foreignId()` references | none |

Migrations never hardcode column types — they call the static `ChatomSchema` helpers
(`key()`, `reference()`, `actor()`, `space()`, `extraData()`), which delegate to the
resolved strategy. `actor()` columns carry **no DB-level foreign key**, because the
consuming application owns the users table.

To add a strategy (e.g. Snowflake ids), implement `IdStrategy` and register it in the
config map:

```php
// config/chatom.php
'ids' => [
    'default' => env('CHATOM_ID_STRATEGY', 'uuid7'),
    'strategies' => [
        'uuid7' => \Chatom\Schema\Internal\Uuid7Ids::class,
        'ulid' => \Chatom\Schema\Internal\UlidIds::class,
        'bigint' => \Chatom\Schema\Internal\AutoIncrementIds::class,
        'snowflake' => \App\Chat\Schema\SnowflakeIds::class, // ← your strategy
    ],
],
```

Strategies are resolved from the container by their config key, so they may declare
their own dependencies. An unknown key fails fast with an `InvalidArgumentException`
listing the available strategies.

::: warning Strategy compatibility cuts across the codebase
Any stage, repository or service you add must work under **all** configured id
strategies. A deterministic-DM id, for instance, is uuid-only by design. When in doubt,
run your tests against each strategy (see below).
:::

## Testing the package

chatom is a Laravel **package**, not an app, so tests run through **Orchestra
Testbench** with **Pest 4** — no `php artisan`. The defaults are deliberately
zero-dependency: **SQLite in-memory** for the database, **Null drivers** for the
swappable infrastructure (no real Redis/S3/broadcast).

### The test case and connection

The base `TestCase` registers `ChatomServiceProvider` and wires a `testing` connection
that is **env-driven**: SQLite in-memory by default, and a real Postgres connection when
`DB_CONNECTION=pgsql` is present (the CI Postgres job). The Postgres path is guarded —
it refuses to run the `RefreshDatabase` suite unless the database name ends with
`_test`:

```php
private function databaseConnection(): array
{
    if (env('DB_CONNECTION') !== 'pgsql') {
        return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    }

    $database = (string) env('DB_DATABASE', 'chatom_test');

    if (! str_ends_with($database, '_test')) {
        throw new RuntimeException(
            "Refusing to run tests against Postgres database [{$database}]: its name must end with _test.",
        );
    }

    return [
        'driver' => 'pgsql',
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => (int) env('DB_PORT', 5432),
        'database' => $database,
        // username/password/charset from DB_* env ...
    ];
}
```

The suite is split into three Pest testsuites — `Unit`, `Feature` and `Arch` — and
runs with `executionOrder="random"`, `failOnWarning` and `failOnRisky` on. The
`Arch` suite guards the layer boundaries; do not weaken those invariants.

### Running the suite

::: code-group

```bash [Default (SQLite, Null drivers)]
composer test                 # vendor/bin/pest — all suites
composer test:unit            # --testsuite=Unit
composer test:feature         # --testsuite=Feature
composer test:arch            # --testsuite=Arch
composer test:types           # type coverage (--min=98)
```

```bash [Against Postgres]
# Point the env at a *_test database; the TestCase switches to pgsql.
DB_CONNECTION=pgsql \
DB_DATABASE=chatom_test \
DB_HOST=127.0.0.1 DB_PORT=5432 \
DB_USERNAME=postgres DB_PASSWORD=secret \
  vendor/bin/pest
```

```bash [Quality gates]
composer lint:check           # Pint
composer analyse              # PHPStan / Larastan (level 6)
composer refactor:check       # Rector (dry-run)
```

:::

### Testing your nodes

For your own stages, drivers, resolvers and id strategies, mirror the package's layering:

- **Stages** — unit-test the `OperationContext` and declared phase/effects; verify that a rejection rolls back the expected rows and never publishes an external effect.
- **Drivers** — unit-test the contract methods directly; in feature tests keep the
  defaults on **Null drivers** so no real transport is hit. Register a fake via
  `ChatManager::extend()` when you need to assert fan-out.
- **Id strategies** — feature-test under each configured strategy; type mismatches
  (e.g. writing a string id into a bigint column) are exactly the class of bug a
  single-strategy test misses.

::: tip Workarounds are a smell
If a test has to force `broadcast = 'null'`, stamp a timestamp before paginating, or
sidestep a `final` class with a sibling, treat the workaround as a red flag for a real
defect rather than test plumbing — that is where this package's hardest bugs hid.
:::

## Scaling levers and the SaaS boundary

The core stays **self-hostable on PostgreSQL**. Heavier scale is an opt-in lever or a
swapped implementation — never a core patch:

- **Opt-in scale levers** (core enhancements, later): PostgreSQL declarative
  partitioning of `messages`; broadcast / announcement channels without per-member rows.
- **A real push driver** (FCM / APNs) — today the bundled `PushDriver` is Null.
- **Per-space isolation** already lets a high-traffic embedding scale independently with
  its own tables and drivers.

### The ChatomIo SaaS boundary

The hosted SaaS (**ChatomIo**) swaps implementations **without patching core** — it is
the clearest demonstration of the seams on this page. Out of core scope, it layers in a
ScyllaDB message repository, Manticore search, a RoadRunner WebSocket transport, a
hosted push gateway, a webhook-replay UI, AI moderation / summaries and a multi-tenant
control plane with billing. Each of those is a driver, a repository binding or a custom
stage — exactly the extension points documented above.

## Roadmap

For what is planned versus what ships today — the UI / View SDK, the **chatom-botkit**
bridge that registers botkit agents as `Actor` members, threads v2, polls and the
scale levers above — see the
[ROADMAP](https://github.com/axiomasoft/chatom/blob/main/ROADMAP.md).

## See also

- [Spaces (embeddable modules)](/concepts/spaces) — the full per-space override surface
- [Drivers reference](/reference/drivers) — every driver contract and built-in
- [Webhooks & the outbox](/realtime/webhooks) — at-least-once delivery internals
- [REST API reference](/reference/rest-api) — DTOs, endpoints and error contract
- [Events & console commands](/reference/events-and-commands) — domain events and CLI
