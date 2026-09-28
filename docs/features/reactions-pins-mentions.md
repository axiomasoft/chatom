---
title: Reactions, pins & mentions
description: Emoji reactions with a denormalised summary, message pins, and an @-mention inbox — REST and service usage, grounded in the chatom domain core.
---

# Reactions, pins & mentions

Three small, message-level features that share one discipline: **an event is a state transition, not a request.** Reactions add an emoji with a denormalised per-message summary; pins surface important messages per channel; mentions are parsed from the message body and persisted as durable inbox rows inside the same send transaction. Every operation is idempotent, and the corresponding domain event fires only when the underlying state actually changed.

[[toc]]

## The "event = state transition" rule

This is the contract that ties the three features together, so it is worth stating once up front.

Each write is **idempotent** on a natural unique key, and the domain event is dispatched **only when the row was actually created or deleted** — never on a no-op repeat. Re-adding a reaction you already have, re-pinning a pinned message, or unpinning something that was never pinned all **succeed**, but they do **not** re-fire `ReactionAdded` / `MessagePinned` / `MessageUnpinned`. Subscribers (broadcast, webhooks, push) therefore see one event per real change, not one per request.

::: tip Why this matters
Clients can retry safely, double-tap without consequence, and your realtime/webhook fan-out never floods downstream consumers with spurious duplicates. The decision lives in one place: the service checks `wasRecentlyCreated` (Eloquent's `firstOrCreate` flag) on create, and a `bool` "rows deleted" result on delete, before dispatching.
:::

```php
// ReactionService::add — event fires only on a real transition
$reaction = DB::transaction(/* repository firstOrCreate + refresh summary */);

if ($reaction->wasRecentlyCreated) {
    $this->events->dispatch(new ReactionAdded(message: $message, reaction: $reaction));
}

return $reaction;
```

## Where these live

| Feature   | Service                                   | Facade accessor        | Controller          |
| --------- | ----------------------------------------- | ---------------------- | ------------------- |
| Reactions | `Chatom\Reactions\Internal\Services\ReactionService` | `Chatom::reactions()`  | `ReactionController` |
| Pins      | `Chatom\Pins\Internal\Services\PinService`           | `Chatom::pins()`       | `PinController`      |
| Mentions  | `Chatom\Mentions\Internal\Services\MentionService`   | (via controller DI)    | `MentionController`  |

All three services are space-aware: the space a message or channel lives on is read from its `space` discriminator attribute (`null` for the default space), so the right table/model map is used automatically. See [Spaces](/concepts/spaces) for the multi-module model.

All REST routes below sit under the configured prefix (`api/v1/chatom` by default, `CHATOM_ROUTE_PREFIX`) and run the base middleware plus `chatom.user`, which resolves the acting `Chatable` and returns **401** if none can be resolved. See the [REST API reference](/reference/rest-api).

---

## Reactions

An emoji reaction is one row keyed by `(message_id, user_id, emoji)`. Adding or removing a reaction recomputes a **denormalised `reaction_summary`** (`emoji => count`) on the message itself, so reads never aggregate the rows.

### Authorization — `add_reaction` grant

Reaction authorization is **not** re-implemented in the service or controller. It delegates to `SenderAuthorization::canReact`, which enforces **both**:

1. the channel-type `reactions` feature flag, and
2. the role's `ChannelAction::AddReaction` grant.

A non-member or a member without the grant gets a `ReactionNotAllowedException` (**403** `reaction_not_allowed`). See [Members, roles & grants](/concepts/members-and-grants).

### Service usage

::: code-group

```php [Add a reaction]
use Chatom\Chatom;

// Idempotent on (message, user, emoji). Fires ReactionAdded ONLY on create.
$reaction = Chatom::reactions()->add(
    message: $message,
    actor: $user,        // any Chatable
    emoji: '👍',
);

// Re-running the same call returns the existing row, no second ReactionAdded.
```

```php [Remove a reaction]
// Idempotent: removing an absent reaction is a no-op (no ReactionRemoved fired).
Chatom::reactions()->remove(
    message: $message,
    actor: $user,
    emoji: '👍',
);
```

```php [Summary]
use Illuminate\Support\Collection;

// emoji => ['count' => int, 'me' => bool]
// Pass $for to annotate which emojis the given actor reacted with.
$summary = Chatom::reactions()->summary(message: $message, for: $user);

// Collection {
//   '👍' => ['count' => 3, 'me' => true],
//   '🎉' => ['count' => 1, 'me' => false],
// }
```

:::

### Service API

| Method | Signature | Notes |
| ------ | --------- | ----- |
| `add` | `add(Message $message, Chatable $actor, string $emoji): Reaction` | Idempotent; refreshes `reaction_summary`; fires `ReactionAdded` only on create. Throws `ReactionNotAllowedException`. |
| `remove` | `remove(Message $message, Chatable $actor, string $emoji): void` | Idempotent; refreshes `reaction_summary`; fires `ReactionRemoved` only on a real delete. |
| `summary` | `summary(Message $message, ?Chatable $for = null): Collection<string, array{count:int, me:bool}>` | Reads the denormalised counts; `$for` adds the per-actor `me` flag. |

::: warning Read the summary off the message, not by aggregating
The summary is denormalised onto `message.reaction_summary` (`emoji => count`, or `null` when empty) and refreshed inside the same transaction as every add/remove. List/feed reads should expose that column directly; call `summary()` only when you also need the per-actor `me` flag.
:::

### REST

| Method | Path | Route name | Body |
| ------ | ---- | ---------- | ---- |
| `POST` | `messages/{message}/reactions` | `chatom.reactions.store` | `{ "emoji": "👍" }` |
| `DELETE` | `messages/{message}/reactions` | `chatom.reactions.destroy` | `{ "emoji": "👍" }` |

The only validated body field is `emoji` (`required|string|max:64`); the actor comes from `chatom.user`, the message from the route.

::: code-group

```http [Add — request]
POST /api/v1/chatom/messages/01J.../reactions
Content-Type: application/json

{ "emoji": "👍" }
```

```json [Add — 201 Created]
{
  "data": {
    "id": "01J...",
    "message_id": "01J...",
    "user_id": "42",
    "emoji": "👍",
    "created_at": "2026-06-30T09:15:00+00:00"
  }
}
```

```http [Remove — 204 No Content]
DELETE /api/v1/chatom/messages/01J.../reactions
Content-Type: application/json

{ "emoji": "👍" }
```

:::

A missing message yields **404** `message_not_found`; a disallowed reaction yields **403** `reaction_not_allowed`. Note that `POST` returns **201** even when the reaction already existed (idempotent) — the response carries the existing row.

### Events

| Event | When | Carries |
| ----- | ---- | ------- |
| `ReactionAdded` | only on a real create | `Message $message`, `Reaction $reaction` |
| `ReactionRemoved` | only on a real delete | `Message $message`, `string $userId`, `string $emoji` |

---

## Pins

A pin marks a message as important within its channel. Pinning is idempotent on the `(channel_id, message_id)` unique key; the pinned/unpinned fact is dispatched only **after** the write commits and only on a real transition.

### Authorization — `pin_message` grant

Like reactions, pin authorization lives in `SenderAuthorization`, here via `allows(..., ChannelAction::PinMessage, ...)`. Two distinct failures, both **403** but with different error codes:

- the actor is **not a member** → `NotAMemberException` (`not_a_member`);
- the member **lacks the grant** → `ActionNotAllowedException` (`action_not_allowed`).

Listing pins is a lighter check: the controller only requires the actor to be able to **view** the channel (space policy `view`), not to hold the pin grant.

### Service usage

::: code-group

```php [Pin]
use Chatom\Chatom;

// Idempotent on (channel, message). Fires MessagePinned ONLY on create.
$pin = Chatom::pins()->pin(message: $message, actor: $user);
```

```php [Unpin]
// Idempotent: unpinning a non-pinned message is a no-op (no MessageUnpinned).
Chatom::pins()->unpin(message: $message, actor: $user);
```

```php [List pins (newest first)]
use Illuminate\Contracts\Pagination\CursorPaginator;

// Cursor-paginated, newest pin first, each Pin's message eager-loaded.
$pins = Chatom::pins()->pinsFor(
    channel: $channel,
    cursor: $cursor,   // ?string
    limit: 50,         // ?int — defaults to the configured page size
);
```

:::

### Service API

| Method | Signature | Notes |
| ------ | --------- | ----- |
| `pin` | `pin(Message $message, Chatable $actor): Pin` | Idempotent; fires `MessagePinned` only on create. Throws `NotAMemberException` / `ActionNotAllowedException`. |
| `unpin` | `unpin(Message $message, Chatable $actor): void` | Idempotent; fires `MessageUnpinned` only on a real delete. Same authorization. |
| `pinsFor` | `pinsFor(Channel $channel, ?string $cursor = null, ?int $limit = null): CursorPaginator<Pin>` | Newest-first, message eager-loaded. View authorization is the caller's precondition. |

### REST

| Method | Path | Route name | Notes |
| ------ | ---- | ---------- | ----- |
| `POST` | `messages/{message}/pin` | `chatom.pins.store` | No body. **201** with the pin. |
| `DELETE` | `messages/{message}/pin` | `chatom.pins.destroy` | No body. **204**. |
| `GET` | `channels/{channel}/pins` | `chatom.channels.pins` | Cursor-paginated; requires channel `view`. |

::: code-group

```http [Pin — 201 Created]
POST /api/v1/chatom/messages/01J.../pin
```

```json [Pin — body]
{
  "data": {
    "id": "01J...",
    "channel_id": "01J...",
    "message_id": "01J...",
    "pinned_by": "42",
    "pinned_at": "2026-06-30T09:20:00+00:00"
  }
}
```

```http [List — request]
GET /api/v1/chatom/channels/01J.../pins?limit=20&cursor=...
```

```json [List — item shape]
{
  "data": [
    {
      "id": "01J...",
      "channel_id": "01J...",
      "message_id": "01J...",
      "message": { "id": "01J...", "body": "Ship it 🚀", "...": "..." },
      "pinned_by": "42",
      "pinned_at": "2026-06-30T09:20:00+00:00"
    }
  ],
  "links": { "...": "cursor links" }
}
```

:::

::: tip Nested message only when loaded
`PinResource` embeds the pinned `message` **only when it was eager-loaded** — the list read (`GET .../pins`) loads it, while the bare `POST .../pin` write response omits it to stay cheap.
:::

A disallowed pin returns **403**; the codes distinguish the two cases (`not_a_member` vs `action_not_allowed`).

### Events

| Event | When | Carries |
| ----- | ---- | ------- |
| `MessagePinned` | only on a real create | `Channel $channel`, `Message $message`, `Pin $pin` |
| `MessageUnpinned` | only on a real delete | `Channel $channel`, `Message $message`, `string $userId` |

---

## Mentions

Mentions are **not** a separate API call. They are parsed from the message body during the send pipeline and **persisted as `Mention` rows inside the same send transaction**, so they commit atomically with their message. Each mentioned actor then reads them from a per-actor inbox.

### The flow: parse → persist (in-transaction) → inbox

```
SendMessageData ─▶ … ─▶ ParseMentions (pipe 2) ──┐  fills $data->mentions
                                                  │  from @-tokens + caller-supplied ids
                                                  ▼
                  PersistMessage (boundary) ─▶ PersistMentions (pipe 7b)
                                                  │  writes Mention rows
                                                  │  SYNCHRONOUSLY, same transaction
                                                  ▼
                        ── side-effect pipes (broadcast, webhooks, push) ──
```

See [Channels & messages](/concepts/channels-and-messages) for the full [send pipeline](/reference/rest-api).

#### 1. `ParseMentions` — extract `@`-tokens (pipe 2, before persist)

`ParseMentions` runs a regex over the body and merges the matched tokens with any mentions the caller already supplied on `SendMessageData::$mentions`, de-duplicating:

```php
// Matches @handle / @user_id tokens (letter/underscore/digit start, then
// word chars, dots or hyphens). Excludes a leading word char or '@'.
private const MENTION_PATTERN = '/(?<![\w@])@([a-zA-Z0-9_][\w.\-]*)/';

$mentions = array_values(array_unique([...$data->mentions, ...$parsed]));

return $next($data->with(mentions: $mentions));
```

::: warning Headless mentions — a token IS the id
chatom is identity-headless: the parsed token **is** the mentioned target id, with **no directory lookup**. The mentions written are exactly `$data->mentions`. If your `@handle`s are not equal to chatom ids, resolve them to ids in a custom pipe (or pass resolved ids on `SendMessageData::$mentions` directly) before `PersistMentions` runs.
:::

#### 2. `PersistMentions` — write durable rows (pipe 7b, after the persist boundary)

`PersistMentions` runs **after** `PersistMessage` but **before** the side-effect pipes — i.e. still **inside** the send transaction. It writes one row per mentioned user via `MentionRepository::storeForMessage`, which is **idempotent on `unique(message_id, user_id)`**:

```php
if ($this->context->hasMessage() && $data->mentions !== []) {
    $this->mentions->storeForMessage(
        messageId: (string) $this->context->message()->getKey(),
        userIds: $data->mentions,
        space: $data->space,
    );
}
```

::: tip Idempotent resend
On an idempotent resend (same `clientMessageId`, where `PersistMessage` returned the **existing** message), `storeForMessage` re-writes the same rows without duplicating them — the unique key absorbs the repeat. The mention rows therefore never drift from their message, and never double up.
:::

### Reading the inbox

Each actor reads their **own** mentions, newest first. Scoping to `user_id = the actor` **is** the authorization — there is no separate grant, because the inbox is the actor's own data. `MentionService` is a thin, read-only delegator over `MentionRepository` (no persistence, no `Request`).

```php
use Chatom\Mentions\Internal\Services\MentionService;
use Illuminate\Contracts\Pagination\CursorPaginator;

$inbox = app(MentionService::class)->forActor(
    actor: $user,
    cursor: $cursor,   // ?string
    limit: 50,         // ?int — clamped to the configured max by the repository
    space: null,       // ?string
);
// CursorPaginator<Mention>, each with its message eager-loaded.
```

| Method | Signature | Notes |
| ------ | --------- | ----- |
| `forActor` | `forActor(Chatable $actor, ?string $cursor = null, ?int $limit = null, ?string $space = null): CursorPaginator<Mention>` | Newest-first; scoped to the actor; message eager-loaded; limit clamped by the repository. |

### REST

| Method | Path | Route name | Notes |
| ------ | ---- | ---------- | ----- |
| `GET` | `mentions` | `chatom.mentions.index` | The acting Chatable's own inbox, cursor-paginated. |

The inbox is implicitly scoped to whoever `chatom.user` resolved — there is nothing else to authorize.

::: code-group

```http [Request]
GET /api/v1/chatom/mentions?limit=20&cursor=...
```

```json [Response — item shape]
{
  "data": [
    {
      "id": "01J...",
      "message_id": "01J...",
      "message": { "id": "01J...", "body": "ping @42 take a look", "...": "..." },
      "created_at": "2026-06-30T09:25:00+00:00"
    }
  ],
  "links": { "...": "cursor links" }
}
```

:::

`MentionResource` exposes only `id`, `message_id`, the eager-loaded `message`, and `created_at` — internal columns are not leaked.

::: tip No standalone "create mention" endpoint
Mentions are a side effect of sending a message. To mention someone, include `@id` in the message body (or pass ids on `SendMessageData::$mentions`); there is no `POST /mentions`.
:::

---

## At a glance

| | Reactions | Pins | Mentions |
| --- | --- | --- | --- |
| **Grant** | `add_reaction` (flag + grant) | `pin_message` | none (own inbox) |
| **Idempotency key** | `(message, user, emoji)` | `(channel, message)` | `(message_id, user_id)` |
| **Created how** | `add()` / `POST .../reactions` | `pin()` / `POST .../pin` | parsed in send pipeline |
| **Event on create** | `ReactionAdded` | `MessagePinned` | — (no per-mention event) |
| **Event on delete** | `ReactionRemoved` | `MessageUnpinned` | — |
| **Denormalised read** | `message.reaction_summary` | `GET .../pins` | `GET /mentions` |

## See also

- [Members, roles & grants](/concepts/members-and-grants) — where `add_reaction` and `pin_message` come from.
- [Channels & messages](/concepts/channels-and-messages) — the send pipeline that parses and persists mentions.
- [REST API reference](/reference/rest-api) — full route list, error codes and the `chatom.user` middleware.
- [Events & console commands](/reference/events-and-commands) — every domain event and its payload.
