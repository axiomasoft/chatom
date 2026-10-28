---
title: Events & console commands
---

# Events & console commands

Chatom emits typed PHP domain facts and provides Artisan commands for setup and operations. This page covers listeners, webhook subscription keys, and common commands. See [Event wire contract](/reference/events-wire) for CloudEvents and [Schema commands](/operations/schema) for schema administration.

## Domain events

Domain events are plain, `final`, immutable values dispatched for local observation. They do not implement `ShouldBroadcast`. Broadcasting is a core driver integration: configured persistent-change publications have durable delivery intents recorded before commit. See [Realtime broadcasting](/packages/core/broadcasting).

These events are facts: they announce completed work. Returning a value from a fact listener does not cancel the mutation. Payloads contain immutable views, typed ids, and `ActorRef` identities, rather than live Eloquent models.

::: tip After-commit semantics
Process/domain events are dispatched in `AfterCommit` after the outermost space transaction commits and may be lost at a crash. Required integrations consume persisted versioned events/delivery intents instead. AfterCommit may wake the relay; periodic `chatom:relay` polling recovers a lost wake. A null transport creates no obligation. Transport is at least once, never exactly once.
:::

### Idempotent / change-only firing

Several facts fire **only when state actually changed**, so listeners never see spurious events:

| Event | Fires only when |
| --- | --- |
| `MessagesRead` | the watermark actually advanced (re-reading the same position stays silent) |
| `ReactionAdded` | a new reaction row was created (re-adding the same emoji returns the existing row, no event) |
| `ReactionRemoved` | a reaction row was actually deleted |
| `MessagePinned` | a new pin row was created (re-pinning returns the existing pin, no event) |
| `MessageUnpinned` | a pin row was actually deleted |
| `PresenceChanged` | online state transitioned (offline→online on heartbeat, online→offline on mark-offline) |

### Message events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `MessageSent` | Fact | `SpaceId $space`, `MessageView $message`, `?string $clientMessageId` | After the message was persisted and the full pipeline ran. Best-effort local observation; required agents/integrations use durable intents. |
| `MessageEdited` | Fact | `SpaceId $space`, `MessageView $message` | After an edit persisted (`edited_at` stamped). Original body is **not** retained in core — only `edited_at` marks the change. |
| `MessageDeleted` | Fact | `SpaceId $space`, `MessageView $message`, `ActorRef $actor`, `DeleteScope $scope` | After a soft-delete. `$scope` (`Self` vs `Everyone`) lets listeners fan the removal out to the right audience. |

Full namespace: `Chatom\Messages\Events\*`.

#### `MessageSent` (fact)

```php
use Chatom\Messages\Events\MessageSent;
use Illuminate\Support\Facades\Event;

Event::listen(function (MessageSent $event): void {
    $message = $event->message;  // immutable Chatom\Messages\Data\MessageView
    $clientMessageId = $event->clientMessageId;
    // notify an external system, kick off an AI reply, etc.
});
```

### Channel events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `ChannelCreated` | Fact | `SpaceId $space`, `ChannelView $channel` | After a channel and its initial members were created (including the deterministic 1:1 `direct()` path). |
| `ChannelUpdated` | Fact | `SpaceId $space`, `ChannelView $channel` | After mutable attributes (name, settings, …) changed. |
| `ChannelArchived` | Fact | `SpaceId $space`, `ChannelView $channel`, `bool $archived = true` | After a soft archive/unarchive (`archived_at`). `$archived` distinguishes the two directions, so one listener handles both. |

Full namespace: `Chatom\Channels\Events\*`.

### Member events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `MemberAdded` | Fact | `SpaceId $space`, `ChannelId $channel`, `MemberView $member` | After an actor became (or rejoined as) an active member. Also fired once per initial member during channel creation. |
| `MemberRemoved` | Fact | `SpaceId $space`, `ChannelId $channel`, `ActorRef $member` | After an actor left or was removed (soft, via `left_at`). Carries the member's typed actor reference. |
| `MemberRoleChanged` | Fact | `SpaceId $space`, `ChannelId $channel`, `MemberView $member`, `MemberRole $previousRole` | After a role change. Carries the previous role so listeners can react to the transition. |
| `MessagesRead` | Fact | `SpaceId $space`, `ChannelId $channel`, `ActorRef $reader`, `MessageId $lastRead` | When a reader's cursor **advanced** to a message. Read-state is a pointer (`last_read_message_id`), so this carries the message read up to — not a row per message. Silent when the cursor didn't move. |

Member facts: `Chatom\Members\Events\*`. Read facts: `Chatom\ReadState\Events\MessagesRead`.

### Reaction events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `ReactionAdded` | Fact | `SpaceId $space`, `ChannelId $channel`, `MessageId $message`, `ActorRef $actor`, `string $emoji`, `string $reactionId` | Only when a **new** reaction row was created (idempotent re-add is silent). The payload identifies the message, actor, emoji, and new reaction. |
| `ReactionRemoved` | Fact | `SpaceId $space`, `ChannelId $channel`, `MessageId $message`, `ActorRef $actor`, `string $emoji` | Only when a reaction was actually deleted. The reaction row is gone, so this carries the message id, the typed actor reference and the removed emoji. |

Full namespace: `Chatom\Reactions\Events\*`.

### Pin events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `MessagePinned` | Fact | `SpaceId $space`, `PinView $pin` | Only when a **new** pin row committed (idempotent re-pin is silent). |
| `MessageUnpinned` | Fact | `SpaceId $space`, `ChannelId $channel`, `MessageId $message`, `ActorRef $actor` | Only when a pin row was actually deleted. The pin row is gone, so this carries the channel, the message and the actor identifier. |

Full namespace: `Chatom\Pins\Events\*`.

### Presence events

Presence is **ephemeral**: it lives in the `PresenceStore` (TTL-backed cache/redis/array), never the database. These events are broadcast-only and never persisted.

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `PresenceChanged` | Fact | `ActorRef $actor`, `bool $online` | Only on an online-state **transition** — offline→online on first heartbeat, online→offline on `markOffline()`. `$online` distinguishes the direction. |
| `TypingStarted` | Fact | `SpaceId $space`, `ChannelId $channel`, `ActorRef $actor` | When an actor starts typing. Derived from the typing key in the `PresenceStore`. |
| `TypingStopped` | Fact | `SpaceId $space`, `ChannelId $channel`, `ActorRef $actor` | When an actor explicitly stops typing. TTL expiry clears state without dispatching an event. |

Full namespace: `Chatom\Realtime\Events\*`. See [Read receipts, typing & presence](/packages/core/presence).

### How to listen

chatom events are ordinary Laravel events — register listeners with any of the usual mechanisms.

::: code-group

```php [Closure listener]
use Chatom\Messages\Events\MessageSent;
use Illuminate\Support\Facades\Event;

// e.g. in a service provider's boot()
Event::listen(function (MessageSent $event): void {
    // react to the persisted message
});
```

```php [Class listener]
// app/Providers/EventServiceProvider.php
protected $listen = [
    \Chatom\Messages\Events\MessageSent::class => [
        \App\Listeners\NotifyExternalSystem::class,
    ],
    \Chatom\Members\Events\MemberAdded::class => [
        \App\Listeners\SendWelcomeMessage::class,
    ],
];
```

```php [Queued listener]
use Chatom\Messages\Events\MessageSent;
use Illuminate\Contracts\Queue\ShouldQueue;

final class NotifyExternalSystem implements ShouldQueue
{
    public function handle(MessageSent $event): void
    {
        // runs on a queue worker, off the request cycle
    }
}
```

:::

### Realtime fan-out

The optional broadcasting package contributes `broadcasting.publish-*` stages to operation pipelines. They read committed operation facts and publish the corresponding wire events; they are not Laravel event subscribers. The mapping is:

| Domain event | Broadcast event name | Notes |
| --- | --- | --- |
| `MessageEdited` | `chatom.message.updated` | |
| `MessageDeleted` | `chatom.message.deleted` | carries the `scope` |
| `ReactionAdded` | `chatom.reaction.added` | |
| `ReactionRemoved` | `chatom.reaction.removed` | |
| `ExtensionUpdated` | `chatom.extension.updated` | carries the shared instance `data` (e.g. a poll tally); fires only on a real instance transition |
| `MemberAdded` | `chatom.member.added` | carries the `role` |
| `MemberRemoved` | `chatom.member.removed` | |
| `MessagesRead` | `chatom.message.read` | only when the channel type opts into read events (`ChannelTypeDefinition::readEvents`) |

Two of these additionally fan a **viewer-scoped** event out to a single viewer's private user channel (`toUser`), carrying state only meaningful for that viewer:

| Domain event | Viewer event | Fanned to | Notes |
| --- | --- | --- | --- |
| `MessagesRead` | `chatom.viewer.read` | the reader | adds the reader's freshly-computed `unread_count`; same `readEvents` + real-advance gate as `chatom.message.read` |
| `ExtensionUpdated` | `chatom.viewer.extension_state` | the actor | carries the actor's own [per-viewer projection](/concepts/per-viewer-projection) (e.g. a poll's `voted`); **only** when the kind's handler implements `ProvidesViewerProjection`, else an honest skip |

`chatom.message.created` is published by `broadcasting.publish-message-created` on `message.send`. Every payload is a CloudEvents envelope with resource fields inside `data`; the operation space is stamped as `chatomspace` and selects the space's broadcast override (`space-override ?? configured`). An unknown space fails closed. See [Realtime broadcasting](/packages/core/broadcasting).

## Webhook event enum

Webhooks use the transactional outbox and retry delivery to subscribed endpoints. `Chatom\Outbox\Enums\OutboxEvent` values are subscription **wire keys**, such as `message.created`. The delivered CloudEvents `type` is `chatom.message.created` for schema version 1; `dataschema` is `urn:chatom:event:chatom.message.created:1`.

| `OutboxEvent` case | Subscription wire key |
| --- | --- |
| `MessageCreated` | `message.created` |
| `MessageUpdated` | `message.updated` |
| `MessageDeleted` | `message.deleted` |
| `ChannelCreated` | `channel.created` |
| `ChannelUpdated` | `channel.updated` |
| `ChannelArchived` | `channel.archived` |
| `MemberAdded` | `member.added` |
| `MemberRemoved` | `member.removed` |
| `MemberRoleChanged` | `member.role_changed` |
| `ReactionAdded` | `reaction.added` |
| `ReactionRemoved` | `reaction.removed` |
| `MessageRead` | `message.read` |
| `MessagePinned` | `message.pinned` |
| `MessageUnpinned` | `message.unpinned` |
| `ExtensionUpdated` | `extension.updated` |
| `MessageHidden` | `message.hidden` |
| `MessageRestored` | `message.restored` |

`message.hidden` and `message.restored` are shared facts of a message leaving or rejoining the stream (a module's moderation, a held message approved): `id`, `channel_id` and `status`, with the revision and position in the envelope, never the content and never who moderated. Whether a family reaches webhook endpoints is decided by its schema: only an event family with audience `Shared` can be subscribed, a plugin family by its wire key.

Built-in operations stage supported intents in the space transaction; installed consumers expand those intents and dispatch delivery after commit. Use the declared [operation pipeline extension points](/advanced/pipelines) to extend that path. An after-commit Laravel listener is not a way to atomically stage an event with the original write. There is no public webhook-dispatcher facade.

Viewer projections, typing, and online presence are excluded from webhook delivery. See [Event wire contract](/reference/events-wire) for the full catalog and [Webhooks & the outbox](/packages/webhooks/outbox-and-relay) for signatures and delivery identities.

## Console commands

Core registers setup, schema, diagnosis, repair, relay, and prune commands. `axiomasoft/chatom-webhooks` adds `chatom:webhooks:retry` and `chatom:webhooks:redrive`. The commonly used commands follow.

### `chatom:install`

```bash
php artisan chatom:install [--force]
```

First-run installer. It:

1. Publishes the config (`chatom-config` tag) and writes the migration files of non-default spaces (`chatom:schema:sync`; default-space migrations ship in the packages).
2. Asks for the default primary-key strategy (`uuid7` / `ulid` / `bigint`) and writes `CHATOM_ID_STRATEGY` to `.env` **idempotently** — replacing an existing line in place, appending when absent, and skipping silently when there is no `.env` (the config default still applies).
3. Optionally runs `php artisan migrate` (confirmation prompt, default yes).
4. Prints next steps (scaffold a space, register it, generate its migrations).

| Option | Effect |
| --- | --- |
| `--force` | Overwrite already-published config/migration files. |

::: warning Interactive
`chatom:install` prompts for the id strategy and the migrate confirmation. In non-interactive contexts (CI), set the strategy via config/env beforehand and run `migrate` separately, or drive it with `--no-interaction`.
:::

### `chatom:make-space`

```bash
php artisan chatom:make-space <name> \
  [--host=App\Models\YourModel] \
  [--prefix=...] \
  [--no-members] \
  [--id=uuid7|ulid|bigint] \
  [--entities-only] \
  [--force]
```

Scaffolds a [space](/concepts/spaces): a consumer-owned `ChatSpaceProvider` subclass in `app/Chatom/Spaces/{Studly}ChatSpace.php` plus the **concrete per-space models** its tables need in `app/Chatom/Models/`. `channels`, `messages` and `mentions` models are always generated; `reactions`, `attachments` and `pins` follow the space feature defaults (on); the `members` model is dropped with `--no-members`.

It deliberately does **not** touch the published config or generate migrations — registering the provider FQCN in `config('chatom.spaces')` and running [`chatom:schema:sync`](#chatom-space-migrations) are the next steps it prints.

With `--entities-only` the command scaffolds nothing but the per-space models an **already registered** space does not bind yet (no provider, no tables): the entities whose compiled model is a global default, such as `attachment` for the forum space. A model file that already exists is kept; an unknown space is an error.

| Argument / Option | Effect |
| --- | --- |
| `name` (required) | Space id in snake/kebab case, e.g. `crm_tasks` (normalised to snake_case). |
| `--host=` | The host model FQCN this chat embeds into (written into the provider's `->host(...)`). |
| `--prefix=` | Table-name prefix. Defaults to `<name>_chat`. |
| `--no-members` | Generate a member-less space — no members model, provider gets `->withoutMembers()`. |
| `--id=` | Primary-key strategy for this space (`uuid7` \| `ulid` \| `bigint`). Falls back to `config('chatom.ids.default')`. |
| `--entities-only` | Scaffold only the missing per-space models of an existing space; existing files are kept, no provider is written. |
| `--force` | Overwrite existing model/provider files (otherwise the command errors and aborts on a collision). |

### `chatom:schema:sync`

```sh
php artisan chatom:schema:sync [--space=<id>] [--check]
php artisan migrate
```

Writes missing step migrations for non-default spaces. Default-space migrations ship with their packages; migration files are never published or overwritten. Use `chatom:schema:status [--space=<id>] [--json]` to inspect the migration journal and object presence. See [Schema commands](/operations/schema).

### `chatom:relay` {#chatom-relay}

```bash
php artisan chatom:relay [--limit=N]
```

The core outbox drain. Each run completes the open and pending intents of every registered `OutboxConsumer` (webhooks fan-out is one of them) inside the claim transaction. It works with no module active and knows nothing of webhooks.

It is **idempotent**, so overlapping ticks never double-deliver. Realtime broadcast is a separate operation-stage path and is **not** this command's concern.

| Option | Effect |
| --- | --- |
| `--limit=N` | Max outbox rows to drain this tick. Non-numeric/≤0 falls back to **100**. |

::: tip Scheduling
Run it on a short schedule (or as a long-running worker), and always `withoutOverlapping()` so two ticks can't re-arm the same due row at once.

```php
// routes/console.php or the schedule definition
Schedule::command('chatom:relay')->everyMinute()->withoutOverlapping();
```
:::

### `chatom:webhooks:retry` {#chatom-webhooks-retry}

```bash
php artisan chatom:webhooks:retry [--limit=N]
```

The retry tick of the reliable webhook channel (`axiomasoft/chatom-webhooks`). It re-dispatches every non-terminal delivery in `pending`/`retryable` (including legacy `failed`) whose `next_retry_at <= now`, plus `leased` attempts whose lease has expired. This sweep is the **single owner of retries**; `DeliverWebhook` never self-releases, so retries flow only through this tick.

| Option | Effect |
| --- | --- |
| `--limit=N` | Max deliveries to re-dispatch this tick. Non-numeric/≤0 falls back to **100**. |

Schedule it next to `chatom:relay`, with `withoutOverlapping()`.

### `chatom:outbox` {#chatom-outbox}

```bash
php artisan chatom:outbox status [--space=default] [--consumer=] [--status=] [--limit=100] [--json]
php artisan chatom:outbox redrive --id=<delivery-id> [--space=default] [--json]
php artisan chatom:outbox redrive --id=<delivery-id> --apply [--actor=operator] [--reason=OPERATOR_REDRIVE]
```

One command family for the delivery ledger. `status` is read-only and prints a safe action for each state (`wait`, `wait_lease`, `recover_lease`, `redrive`, `redrive_expired`, `restore_scope`, `none`). `redrive` without `--apply` is a dry-run and writes nothing. `--apply` requires explicit stable delivery ids, keeps that id, and records an operator audit. There is no `chatom:outbox:status` or `chatom:outbox:redrive` alias.

| Option | Effect |
| --- | --- |
| `--space=` | Space id. Defaults to `default`. |
| `--consumer=` | Delivery consumer key. |
| `--status=` | `pending`, `leased`, `succeeded`, `cancelled` or `dead`. |
| `--limit=` | Row cap. Defaults to 100 and never exceeds 500. |
| `--id=` | Stable delivery id. Repeatable. Required for `redrive`. |
| `--apply` | Perform the redrive. Omit for a dry-run. |
| `--json` | Print the report as JSON. Destination keys, payloads and lease tokens are omitted. |

### `chatom:prune`

```bash
php artisan chatom:prune [--days=N]
```

Reclaims settled webhook plumbing past the retention window:

- **Outbox rows** with status `settled`, `fanned`, or legacy `dispatched` older than the cutoff.
- **Webhook deliveries** in a terminal status (`delivered` or `dead`) older than the cutoff.

Pending/failed work and active rows are always kept — only fully settled history is removed.

Idempotency receipts are a separate path. `chatom:prune` does not delete them. There is no measured client-retry horizon, so in-flight, rolled-back, and committed receipts stay, including rows whose resource was deleted or purged. `idempotency.ttl` is not that horizon. Webhook `--days` does not apply to receipts.

| Option | Effect |
| --- | --- |
| `--days=N` | Override the retention window in days (`N >= 0`). Falls back to `config('chatom-webhooks.retention_days')`, default **30**. |

::: tip Scheduling
Run it daily.

```php
Schedule::command('chatom:prune')->daily();
```
:::

## Forum package commands

The [forum module](/packages/forum/) registers one additional command.

### `chatom:forum:rerank`

```bash
php artisan chatom:forum:rerank [--chunk=200]
```

The recompute driver for the topic-feed ranking — the **single source of truth** for `forum_topics.hot_score` / `top_score`. No request path ever writes those columns: a vote or a new post only flips `needs_rerank` (via the vote path and the `MarkTopicNeedsRerank` listener on `MessageSent`), and this command turns dirty (and activity-changed) topics into scores.

It is **idempotent** (`HotScore` is a pure function of `vote_score`, `reply_count`, accepted-answer and `created_at`), so re-running yields the same scores. Each chunk is claimed under `FOR UPDATE SKIP LOCKED` (PostgreSQL/MySQL) in its own transaction, so parallel rerankers never rescore the same topic, and the dirty set strictly shrinks each pass until the loop terminates.

| Option | Effect |
| --- | --- |
| `--chunk=N` | Topics rescored per locked transaction. Non-numeric / `< 1` falls back to **200**. |

::: tip Scheduling
It is schedulable and correctness never depends on a running queue (it sweeps every dirty *and* activity-changed topic). Run it on a short schedule.

```php
Schedule::command('chatom:forum:rerank')->everyFiveMinutes()->withoutOverlapping();
```
:::

See [Forum → Ranking](/packages/forum/#ranking--the-feed) for the scoring formulas.

## See also

- [Realtime broadcasting](/packages/core/broadcasting) — how facts reach the UI in realtime.
- [Webhooks & the outbox](/packages/webhooks/outbox-and-relay) — the reliable delivery channel and the relay/prune lifecycle.
- [REST API reference](/reference/rest-api) — the HTTP surface that triggers these events.
- [Drivers reference](/reference/drivers) — broadcast, storage, search, push and presence drivers.
