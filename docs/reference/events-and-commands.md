---
title: Events & console commands
---

# Events & console commands

chatom emits a typed PHP **domain event** for every meaningful mutation and ships five **artisan commands** for installation, space scaffolding and the webhook outbox. This page is the exhaustive reference for both: every event with its payload and firing semantics, how to listen, the webhook event enum, and every command signature and option — all grounded in the package source.

## Domain events

Domain events are plain, `final`, immutable value objects in `Chatom\Events\*`. They use Laravel's event dispatcher but **do not** implement `ShouldBroadcast` — chatom never couples its facts to a transport. Instead, the [`BroadcastDomainEvents`](#realtime-fan-out) subscriber translates a subset of them into realtime payloads, and the send pipeline owns the `message.created` broadcast directly. See [Realtime broadcasting](/realtime/broadcasting).

There are two kinds of event:

- **Cancellable** — fired *before* the work, via `Event::until`. A listener returning `false` vetoes the operation. There is exactly one: [`MessageSending`](#messagesending-cancellable).
- **Fact** — fired *after* the work, announcing something that already happened. Facts are never cancellable; returning a value from a fact listener does nothing.

::: tip After-commit semantics
Service-level facts are dispatched **after** the service's database transaction has committed (the mutation row work runs inside `DB::transaction(...)`, and the `dispatch(...)` call happens afterwards). The realtime [`BroadcastDomainEvents`](#realtime-fan-out) subscriber additionally wraps its fan-out in `DB::afterCommit` for safety, so it never broadcasts a mutation that a surrounding (consumer) transaction later rolls back. With the `null` broadcast driver the fan-out is silent.
:::

### Idempotent / change-only firing

Several facts fire **only when state actually changed**, so listeners never see spurious events:

| Event | Fires only when |
| --- | --- |
| `MessagesRead` | the read cursor actually advanced (re-reading the same position stays silent) |
| `ReactionAdded` | a new reaction row was created (re-adding the same emoji returns the existing row, no event) |
| `ReactionRemoved` | a reaction row was actually deleted |
| `MessagePinned` | a new pin row was created (re-pinning returns the existing pin, no event) |
| `MessageUnpinned` | a pin row was actually deleted |
| `PresenceChanged` | online state transitioned (offline→online on heartbeat, online→offline on mark-offline) |

### Message events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `MessageSending` | **Cancellable** | `SendMessageData $data` | Before the send pipeline runs. No `Message` exists yet. A listener returning `false` aborts the send. |
| `MessageSent` | Fact | `Message $message`, `SendMessageData $data` | After the message was persisted and the full pipeline ran. The canonical hook for side-effect listeners (agents, integrations). |
| `MessageEdited` | Fact | `Message $message` | After an edit persisted (`edited_at` stamped). Original body is **not** retained in core — only `edited_at` marks the change. |
| `MessageDeleted` | Fact | `Message $message`, `Chatable $actor`, `DeleteScope $scope` | After a soft-delete. `$scope` (`Self` vs `Everyone`) lets listeners fan the removal out to the right audience. |

Full namespace: `Chatom\Events\Messages\*`.

#### `MessageSending` (cancellable)

This is the package's only veto point. `MessageService::send()` runs it through `Event::until`, which halts on the first non-`null` listener response; a `false` cancels the send and surfaces a `MessageRejectedException` (`422`, code `message_rejected`):

```php
use Chatom\Messages\Events\MessageSending;
use Illuminate\Support\Facades\Event;

Event::listen(function (MessageSending $event): ?bool {
    // $event->data is the immutable SendMessageData command — no Message yet.
    if (str_contains($event->data->body, 'forbidden phrase')) {
        return false; // veto: send() throws MessageRejectedException(reason: 'cancelled')
    }

    return null; // returning null (or nothing) lets the send proceed
});
```

::: warning Veto vs pipeline
`MessageSending` is a lightweight escape hatch to reject a message **without** writing a custom pipe. For richer rules (rate limits, content filters, attachment validation) prefer a [message pipe](/reference/rest-api) — the pipeline's `AuthorizeSender`, `ApplyContentFilters`, `EnforceRateLimit` and `ValidateAttachments` pipes already cover the common cases and can throw their own typed exceptions.
:::

#### `MessageSent` (fact)

```php
use Chatom\Messages\Events\MessageSent;
use Illuminate\Support\Facades\Event;

Event::listen(function (MessageSent $event): void {
    $message = $event->message;  // persisted Chatom\Messages\Models\Message
    $command = $event->data;     // the originating SendMessageData
    // notify an external system, kick off an AI reply, etc.
});
```

### Channel events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `ChannelCreated` | Fact | `Channel $channel` | After a channel and its initial members were created (including the deterministic 1:1 `direct()` path). |
| `ChannelUpdated` | Fact | `Channel $channel` | After mutable attributes (name, settings, …) changed. |
| `ChannelArchived` | Fact | `Channel $channel`, `bool $archived = true` | After a soft archive/unarchive (`archived_at`). `$archived` distinguishes the two directions, so one listener handles both. |

Full namespace: `Chatom\Events\Channels\*`.

### Member events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `MemberAdded` | Fact | `Channel $channel`, `ChannelMember $member` | After an actor became (or rejoined as) an active member. Also fired once per initial member during channel creation. |
| `MemberRemoved` | Fact | `Channel $channel`, `string\|int $userId` | After an actor left or was removed (soft, via `left_at`). Carries the actor **id**, not the now-inactive membership row. |
| `MemberRoleChanged` | Fact | `Channel $channel`, `ChannelMember $member`, `MemberRole $previousRole` | After a role change. Carries the previous role so listeners can react to the transition. |
| `MessagesRead` | Fact | `Channel $channel`, `Chatable $reader`, `string $lastReadMessageId` | When a reader's cursor **advanced** to a message. Read-state is a pointer (`last_read_message_id`), so this carries the message read up to — not a row per message. Silent when the cursor didn't move. |

Full namespace: `Chatom\Events\Members\*`.

### Reaction events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `ReactionAdded` | Fact | `Message $message`, `Reaction $reaction` | Only when a **new** reaction row was created (idempotent re-add is silent). The `$message` carries its refreshed denormalised `reaction_summary`. |
| `ReactionRemoved` | Fact | `Message $message`, `string\|int $userId`, `string $emoji` | Only when a reaction was actually deleted. The reaction row is gone, so this carries the message (refreshed `reaction_summary`), the actor id and the removed emoji. |

Full namespace: `Chatom\Events\Reactions\*`.

### Pin events

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `MessagePinned` | Fact | `Channel $channel`, `Message $message`, `Pin $pin` | Only when a **new** pin row committed (idempotent re-pin is silent). |
| `MessageUnpinned` | Fact | `Channel $channel`, `Message $message`, `string\|int $userId` | Only when a pin row was actually deleted. The pin row is gone, so this carries the channel, the message and the actor id. |

Full namespace: `Chatom\Events\Pins\*`.

### Presence events

Presence is **ephemeral**: it lives in the `PresenceStore` (TTL-backed cache/redis/array), never the database. These events are broadcast-only and never persisted.

| Event | Kind | Constructor payload | When it fires |
| --- | --- | --- | --- |
| `PresenceChanged` | Fact | `Chatable $actor`, `bool $online` | Only on an online-state **transition** — offline→online on first heartbeat, online→offline on `markOffline()`. `$online` distinguishes the direction. |
| `TypingStarted` | Fact | `Channel $channel`, `Chatable $actor` | When an actor starts typing. Derived from the typing key in the `PresenceStore`. |
| `TypingStopped` | Fact | `Channel $channel`, `Chatable $actor` | When an actor stops typing (explicitly, or when the typing key expires). |

Full namespace: `Chatom\Events\Presence\*`. See [Read receipts, typing & presence](/features/presence).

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

::: tip Cancellable listeners must be synchronous
A `MessageSending` veto listener must return `false` synchronously — it cannot be queued, because `send()` consults the return value immediately via `Event::until`.
:::

### Realtime fan-out

`Chatom\Broadcasting\Internal\Services\BroadcastDomainEvents` is a Laravel event **subscriber** that bridges a subset of domain facts to the space's broadcast driver. It subscribes to:

| Domain event | Broadcast event name | Notes |
| --- | --- | --- |
| `MessageEdited` | `message.updated` | |
| `MessageDeleted` | `message.deleted` | carries the `scope` |
| `ReactionAdded` | `reaction.added` | |
| `ReactionRemoved` | `reaction.removed` | |
| `ExtensionUpdated` | `extension.updated` | carries the shared instance `data` (e.g. a poll tally); fires only on a real instance transition |
| `MemberAdded` | `member.added` | carries the `role` |
| `MemberRemoved` | `member.removed` | |
| `MessagesRead` | `message.read` | only when the channel type opts into read events (`ChannelTypeDefinition::readEvents`) |

Two of these additionally fan a **viewer-scoped** event out to a single viewer's private user channel (`toUser`), carrying state only meaningful for that viewer:

| Domain event | Viewer event | Fanned to | Notes |
| --- | --- | --- | --- |
| `MessagesRead` | `viewer.read` | the reader | adds the reader's freshly-computed `unread_count`; same `readEvents` + real-advance gate as `message.read` |
| `ExtensionUpdated` | `viewer.extension_state` | the actor | carries the actor's own [per-viewer projection](/features/per-viewer-projection) (e.g. a poll's `voted`); **only** when the kind's handler implements `ProvidesViewerProjection`, else an honest skip |

`message.created` is **not** in this list — the send pipeline's `BroadcastMessage` pipe owns it. The space is resolved from each model's `space` discriminator (a missing discriminator names the default space; an unknown name fails closed) and stamped onto the payload as `space`. That space's broadcast override (`space-override ?? configured`) selects the driver. See [Realtime broadcasting](/realtime/broadcasting).

## Webhook event enum

Webhooks are a separate, reliable delivery channel from realtime broadcasting: domain facts are staged in a transactional outbox and delivered to subscribed HTTP endpoints with retries. The wire identity of each deliverable event is the `Chatom\Outbox\Enums\OutboxEvent` string-backed enum — its **value** is the name carried in the delivery payload and matched against an endpoint's subscriptions.

| Case | Wire value |
| --- | --- |
| `WebhookEvent::MessageCreated` | `message.created` |
| `WebhookEvent::MessageUpdated` | `message.updated` |
| `WebhookEvent::MessageDeleted` | `message.deleted` |
| `WebhookEvent::ChannelCreated` | `channel.created` |
| `WebhookEvent::ChannelUpdated` | `channel.updated` |
| `WebhookEvent::MemberAdded` | `member.added` |
| `WebhookEvent::MemberRemoved` | `member.removed` |
| `WebhookEvent::ReactionAdded` | `reaction.added` |
| `WebhookEvent::MessageRead` | `message.read` |

::: warning Enum surface vs what core stages today
The enum defines the full webhook vocabulary. Out of the box, only **`message.created`** is staged by a built-in pipe (`TriggerWebhooks`, after the persist boundary, idempotent by `event_id`). The remaining cases are part of the public contract for you to stage from your own listeners via `WebhookDispatcher`. There are **no** presence webhook events (presence is ephemeral and broadcast-only).
:::

Stage a webhook from a listener with the (non-faceted, container-resolved) `WebhookDispatcher`:

```php
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Illuminate\Support\Facades\Event;

Event::listen(function (ChannelCreated $event, WebhookDispatcher $webhooks): void {
    $webhooks->dispatch(
        event: WebhookEvent::ChannelCreated,
        payload: [
            'event_id'   => "channel.created:{$event->channel->getKey()}", // idempotency key
            'channel_id' => (string) $event->channel->getKey(),
        ],
        space: $event->channel->getAttribute('space'),
    );
});
```

`WebhookDispatcher::dispatch()` is idempotent by the payload's `event_id` and merely stages an outbox row in the same transaction as your write. Actual HTTP delivery is performed by the [`chatom:relay`](#chatom-relay) tick. Payloads are signed with HMAC-SHA256 (`WebhookDispatcher::sign($payload, $secret)`) into the `X-Chatom-Signature` header. See [Webhooks & the outbox](/realtime/webhooks).

## Console commands

chatom registers five artisan commands. `chatom:install` and `chatom:make-space`/`chatom:space:migrations` are one-time setup; `chatom:relay` and `chatom:prune` are operational and meant for the scheduler.

### `chatom:install`

```bash
php artisan chatom:install [--force]
```

First-run installer. It:

1. Publishes the config (`chatom-config` tag) and the base default-space migrations (`chatom-migrations` tag).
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
  [--no-participants] \
  [--id=uuid7|ulid|bigint] \
  [--force]
```

Scaffolds a [space](/concepts/spaces): a consumer-owned `ChatSpaceProvider` subclass in `app/Chatom/Spaces/{Studly}ChatSpace.php` plus the **concrete per-space models** its tables need in `app/Chatom/Models/`. `channels`, `messages` and `mentions` models are always generated; `reactions`, `attachments` and `pins` follow the space feature defaults (on); the `members` model is dropped with `--no-participants`.

It deliberately does **not** touch the published config or generate migrations — registering the provider FQCN in `config('chatom.spaces')` and running [`chatom:space:migrations`](#chatom-space-migrations) are the next steps it prints.

| Argument / Option | Effect |
| --- | --- |
| `name` (required) | Space id in snake/kebab case, e.g. `crm_tasks` (normalised to snake_case). |
| `--host=` | The host model FQCN this chat embeds into (written into the provider's `->host(...)`). |
| `--prefix=` | Table-name prefix. Defaults to `<name>_chat`. |
| `--no-participants` | Generate a participant-less space — no members model, provider gets `->withoutParticipants()`. |
| `--id=` | Primary-key strategy for this space (`uuid7` \| `ulid` \| `bigint`). Falls back to `config('chatom.ids.default')`. |
| `--force` | Overwrite existing model/provider files (otherwise the command errors and aborts on a collision). |

### `chatom:space:migrations` {#chatom-space-migrations}

```bash
php artisan chatom:space:migrations <name> [--force]
```

Generates the per-space chat table migration for a **registered** space. It resolves the space from the `SpaceRegistry` and delegates file generation to `SpaceMigrationGenerator`.

| Argument / Option | Effect |
| --- | --- |
| `name` (required) | The registered space id. |
| `--force` | Overwrite an existing generated migration. |

Failure modes (both exit with a friendly error, no file written):

- **Unknown space** — the provider FQCN isn't registered in `config('chatom.spaces')` yet.
- **Prefix-less / default-style space** — a space without its own tables (it would collide with the shared `chatom_*` tables).

After generation, run `php artisan migrate` to create the tables, then add your custom domain columns in a follow-up migration.

### `chatom:relay` {#chatom-relay}

```bash
php artisan chatom:relay [--limit=N]
```

The tick of the reliable webhook channel. Each run:

1. **Re-arms due retries first** — re-dispatches every non-terminal delivery (`pending`/`failed`) whose `next_retry_at <= now`. This sweep is the **single owner of retries**; `DeliverWebhook` never self-releases, so retries flow only through this tick.
2. **Drains the outbox** — `OutboxRelay::process()` fans pending outbox rows out into per-endpoint deliveries and jobs.

It is **idempotent**, so overlapping ticks never double-deliver. Realtime broadcast is a separate, pipe-driven path and is **not** this command's concern.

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

### `chatom:prune`

```bash
php artisan chatom:prune [--days=N]
```

Reclaims settled webhook plumbing past the retention window:

- **Outbox rows** with status `dispatched` older than the cutoff.
- **Webhook deliveries** in a terminal status (`delivered` or `dead`) older than the cutoff.

Pending/failed work and active rows are always kept — only fully settled history is removed.

Operation receipts are a separate path. `chatom:prune` does not delete them. There is no measured client-retry horizon, so in-flight, rolled-back, and committed receipts stay, including rows whose resource was deleted or purged. `idempotency.ttl` is not that horizon. Webhook `--days` does not apply to receipts.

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

The [`axiomasoft/chatom-forum`](/features/forum) package registers one additional command.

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

See [Forum → Ranking](/features/forum#ranking--the-feed) for the scoring formulas.

## See also

- [Realtime broadcasting](/realtime/broadcasting) — how facts reach the UI in realtime.
- [Webhooks & the outbox](/realtime/webhooks) — the reliable delivery channel and the relay/prune lifecycle.
- [REST API reference](/reference/rest-api) — the HTTP surface that triggers these events.
- [Drivers reference](/reference/drivers) — broadcast, storage, search, push and presence drivers.
