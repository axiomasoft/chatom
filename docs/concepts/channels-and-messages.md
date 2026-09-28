---
title: Channels & messages
---

# Channels & messages

Channels are the conversation containers and messages are what flows through them. This page describes both entities exactly as they exist in the schema and models, the ten-step pipeline every message passes through on its way in, how cursor-only history is read back, and how edits, deletes and deterministic 1:1 direct channels work.

[[toc]]

## The two core entities

Everything in chatom hangs off two tables: `chatom_channels` and `chatom_messages` (names are configurable — see [Configuration](/guide/configuration)). Both are space-aware: a `space` discriminator column on each row keeps the default space and any custom [spaces](/concepts/spaces) cohabiting in one schema without bleeding into each other. Both are soft-deleted, so a delete is a reversible tombstone rather than a destructive wipe.

You never touch these models directly through Eloquent in application code. The public surface is the `Chatom` facade, which hands you the two services:

```php
use Chatom\Chatom;

$channels = Chatom::channels(); // Chatom\Channels\Internal\Services\ChannelService
$messages = Chatom::messages(); // Chatom\Messages\Internal\Services\MessageService
```

The services orchestrate; the repositories own the queries; the models own only their shape, casts and relations. No `where`-chains live in the services.

## The Channel entity

`Chatom\Channels\Models\Channel` is a conversation container. It is `SoftDeletes`, carries the optional `extra_data` JSONB escape hatch (via `HasExtraData`), and resolves its table name through the space-aware config layer (`Config::table('channels')`).

### Columns

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid7 / ulid / bigint | Primary key; strategy is per-space (`chatom.ids.default`, default `uuid7`). |
| `space` | string | Space discriminator. `null`/default space rows live alongside custom-space rows. |
| `type` | string | **The channel-type key** — `direct`, `messaging`, or any registered type. Indexed. |
| `name` | string, nullable | Display name. Direct channels leave it null. |
| `description` | text, nullable | |
| `avatar_url` | string, nullable | |
| `created_by` | actor id | The creator's `Chatable` id (seated as `Owner`). |
| `settings` | JSON, nullable | Per-channel overrides on top of the channel-type definition. Cast to `array`. |
| `extra_data` | JSONB, nullable | Consumer escape hatch. Cast to a mutable `ArrayObject`. |
| `frozen` | boolean, default `false` | When true the membership roster is locked. Direct channels are always frozen. |
| `last_message_id` | reference, nullable | Denormalised pointer to the latest message. |
| `last_message_at` | timestamp, nullable | Denormalised activity timestamp, **indexed** — this is what list ordering sorts on. |
| `member_count` | unsigned int, default `0` | Denormalised member tally, kept current on membership changes. |
| `archived_at` | timestamp, nullable | Set by `archive()`, cleared by `unarchive()`. Archived channels are excluded from listings unless explicitly included. |
| `deleted_at` | timestamp, nullable | Soft-delete tombstone. |
| `created_at` / `updated_at` | timestamps | |

::: tip Why `last_message_at` and `member_count` are denormalised
Channel lists sort by most-recent-activity and show a member badge on every row. Re-aggregating that from the messages and members tables on every list page would be expensive, so both are columns kept current on write. The composite index `(space, last_message_at)` makes the per-space "newest first" cursor scan cheap.
:::

### The `type` discriminator

`type` is **not** a fixed enum — it is a key into the channel-type registry. The default space ships `messaging` (and the internal `direct`). A channel type defines the role→action grant matrix, slow-mode window and any extra pipeline steps. See [Members, roles & grants](/concepts/members-and-grants) for how `type` drives authorization, and [Spaces](/concepts/spaces) for restricting which types a space may create.

### Relations

```php
$channel->members();  // HasMany<ChannelMember>
$channel->messages(); // HasMany<Message>
$channel->pins();     // HasMany<Pin>
```

Each relation resolves its related class through the space's model map, so a custom-space subclass stays inside its own schema.

### Creating and listing channels

```php
use Chatom\Chatom;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Data\QueryChannelsData;

$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $user->getChatomId(),
    name: 'Project Aurora',
    memberIds: [$alice->getChatomId(), $bob->getChatomId()],
));

// Cursor-paginated, newest-activity first, scoped to the actor's channels.
$page = Chatom::channels()->query($user, new QueryChannelsData(
    type: 'messaging',
    includeArchived: false,
    limit: 50,
));
```

`create()` runs one transaction — it inserts the channel, seats the creator as `Owner` and each `memberId` as `Member` — then, **after the transaction commits**, fires `ChannelCreated` followed by one `MemberAdded` per seated member. Deferring the events past commit means a failing listener can never roll the channel back.

The other lifecycle calls are thin wrappers that mutate via the repository and fire a fact event: `update()` → `ChannelUpdated`, `archive()` / `unarchive()` → `ChannelArchived(archived: bool)`, plus `addMember` / `removeMember` / `updateRole` / `mute` / `unmute` and a soft-delete `delete()`.

::: warning Channel-type scope is enforced before the transaction opens
If a space restricts the channel types it accepts (`allowedChannelTypes()` returns a non-null list), `create()` of any other type fails fast with `InvalidChannelTypeException` (HTTP 422) before any rows are written. An unset scope allows every registered type. `direct()` bypasses this check — the internal `direct` type has its own dedicated API.
:::

## Direct (1:1) channels

A direct channel is the one canonical conversation between exactly two participants. `direct()` is an **idempotent get-or-create**: call it any number of times, from any number of processes, with the pair in any order, and you converge on the same single frozen channel.

```php
$dm = Chatom::channels()->direct($alice, $bob);
// $dm === Chatom::channels()->direct($bob, $alice) — same id, same row
```

### How the determinism works

The channel id is a **UUIDv5 hash** of the sorted participant pair under a fixed namespace:

```
id = uuidv5(DIRECT_NAMESPACE, sort([aliceId, bobId]) joined by ':')
```

Sorting the pair makes the id order-independent; the fixed namespace makes it stable across processes and deployments. The hashed id maps the unordered pair to one canonical channel, so:

- A first call inserts the channel (`type: 'direct'`, `frozen: true`), seats both actors as `Member`, then fires `ChannelCreated` + two `MemberAdded` after commit.
- A repeated call finds the existing row and returns it without re-firing creation events.
- A genuine concurrent race is handled inside the transaction: the loser re-reads the winner's row and returns it, never re-firing events.

::: warning Direct channels are uuid-only
Because the id is a UUIDv5 hash, the target space **must** use a uuid id strategy. A `bigint` key cannot hold the hash and a `ulid` key would fail format validation, so on those spaces `direct()` fails fast with `DirectChannelsUnsupportedException` (HTTP 422) before touching the database. The default space is `uuid7`, so `direct()` works there out of the box.
:::

## The Message entity

`Chatom\Messages\Models\Message` is a single message posted to a channel. It is `SoftDeletes`, carries `extra_data`, and resolves its table through `Config::table('messages')`.

### Columns

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid7 / ulid / bigint | Primary key (per-space strategy). |
| `space` | string | Space discriminator. |
| `channel_id` | reference | Owning channel. Cascade-deletes with the channel. Indexed with `created_at`. |
| `sender_id` | actor id | The author's `Chatable` id. |
| `type` | string → `MessageType` | Cast enum. `regular`, `system`, `ephemeral`, `error`, `deleted`. The genus of the message, **not** its media. |
| `body` | text, nullable | Message text. Nullable so an attachment-only message is valid. |
| `status` | string → `MessageStatus` | Cast enum. `sending`, `sent`, `delivered`, `read`. Server-acceptance status; per-recipient read state is derived from member cursors, not this column. |
| `silent` | boolean, default `false` | A silent message is persisted but **not** broadcast, not pushed, and excluded from unread counts. |
| `reply_to_id` | reference, nullable | The message this one is a direct reply to. |
| `parent_id` | reference, nullable | The parent message (threading). |
| `thread_root_id` | reference, nullable | The root of the thread this message belongs to. |
| `reply_count` | unsigned int, default `0` | Denormalised count of replies, cast to integer. |
| `quoted_message_id` | reference, nullable | A quoted/forwarded message. |
| `client_message_id` | string, nullable | Client key for send idempotency. Unique per `(channel_id, sender_id, client_message_id)`. The receipt key also includes the space and actor. |
| `reaction_summary` | JSON, nullable | Denormalised emoji→count map, refreshed on reaction writes. Cast to `array`. |
| `extra_data` | JSONB, nullable | Consumer escape hatch (mutable `ArrayObject`). |
| `edited_at` | timestamp, nullable | Stamped by `edit()`; null means never edited. |
| `deleted_at` | timestamp, nullable | Soft-delete tombstone. |
| `created_at` / `updated_at` | timestamps | |

### Reply, parent and thread columns

Three nullable self-references model conversation structure independently:

- **`reply_to_id`** — a flat reply pointer ("in reply to that message").
- **`parent_id`** — the immediate parent in a threaded view.
- **`thread_root_id`** — the top of the thread, so an entire thread can be fetched without walking parents.

The `reply_count` column denormalises how many replies a message has accrued, so a thread badge needs no aggregation query.

### Relations

```php
$message->channel();     // BelongsTo<Channel>
$message->replyTo();     // BelongsTo<Message> via reply_to_id
$message->reactions();   // HasMany<Reaction>
$message->attachments(); // HasMany<Attachment>
```

### `client_message_id` idempotency

When the client supplies a `client_message_id`, the send is one space receipt. The receipt key is the space, the actor, `message.send`, the channel target, and that client key. The fingerprint is version 1 of the normalized intent and is not part of the key. The same key and fingerprint return the committed message. A different fingerprint or fingerprint version conflicts and writes nothing. Another actor using the same client key is a different receipt.

A retry checks current membership before it returns a body. A removed member gets the same membership denial as a new send, and the message stays. A soft-deleted message is returned as a content-free frame: the id remains, the body does not, and the retry does not restore the text. After a purge the receipt stays and the retry is not found; it does not create another message. There is no receipt TTL. `idempotency.ttl` does not free the key.

The messages table also has a unique `(channel_id, sender_id, client_message_id)` index. That index is not the receipt.

## The send pipeline

`MessageService::send()` is the *only* way a message enters the system. It is deliberately thin:

```php
public function send(SendMessageData $data): Message
{
    if ($this->vetoed(new MessageSending(data: $data))) {
        throw new MessageRejectedException(reason: 'cancelled');
    }

    $message = $this->pipeline->send($data);

    $this->events->dispatch(new MessageSent(message: $message, data: $data));

    return $message;
}
```

1. It fires the **cancellable** `MessageSending` event. A listener returning `false` vetoes the send, which surfaces as `MessageRejectedException` (HTTP 422).
2. It drives the `SendMessageData` command through the configured pipeline, which returns the persisted `Message`.
3. It fires the `MessageSent` fact with the stored message.

No business rules live in the service — they all live in the pipes and the channel-type definition.

### The command: `SendMessageData`

```php
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Enums\MessageType;

$data = new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $user,                       // a Chatable object, not an id
    body: 'Hello @bob',
    type: MessageType::Regular,          // default
    space: null,                         // default space
    replyToId: null,
    parentId: null,
    attachments: [],                     // array<AttachmentData>
    extraData: [],
    clientMessageId: 'b1f3…',            // optional idempotency key
    mentions: [],                        // durable mention targets (Chatable ids)
    silent: false,
);

$message = Chatom::messages()->send($data);
```

The DTO is immutable. Pipes that enrich it (normalising the body, parsing mentions) return a fresh copy via `$data->with(...)`, which the pipeline carries forward — the readonly original is never mutated.

### The ten pipes

The pipe list is composed per send: the **base pipeline** (a space's full pipeline override, or the global `chatom.pipeline.send_message`), then the channel type's extra pipes, then the space's extra pipes. The list below is the shipped default, in order. **`PersistMessage` is the boundary**: every pipe before it is synchronous and may reject the send; every pipe after it is a side-effect on an already-stored message.

```
                 SendMessageData (immutable command)
                            │
   ── PRE-PERSIST ── (synchronous; any pipe may throw → nothing is written) ──
                            │
   ① NormalizeContent      trim/collapse whitespace; reject empty (no body, no
                            attachments) or over-length → MessageRejectedException
                            │
   ② ParseMentions         extract @-tokens from body → data.mentions (merged)
                            │
   ③ AuthorizeSender       must be an active member (else NotAMemberException);
                            not muted; role granted SendMessage by the channel type
                            │
   ④ ValidateAttachments   per-space type allow-list + size ceilings
                            (oversized → AttachmentTooLargeException)
                            │
   ⑤ ApplyContentFilters   case-insensitive substring blocklist (config)
                            │
   ⑥ EnforceRateLimit      channel-type slow mode (idempotent retry is exempt)
                            │
  ═══════════════════ THE BOUNDARY ═══════════════════
                            │
   ⑦ PersistMessage        INSERT row, status = Sent; idempotent on
                            (channel_id, client_message_id); publishes the
                            Message to SendContext
                            │
   ── POST-PERSIST ── (side-effects on the stored message) ──
                            │
   ⑧ PersistMentions       write mention rows SYNCHRONOUSLY in the same txn
                            │
   ⑨ BroadcastMessage      realtime fan-out (deferred to afterCommit)
                            │
   ⑩ TriggerWebhooks       stage outbox row (commits WITH the message)
                            │
   ⑪ NotifyOfflineMembers  push to offline members (deferred to afterCommit)
                            │
                            ▼
                     persisted Message
```

::: tip Why "ten-step" but eleven classes
Conceptually there are ten gates: six pre-persist checks, the persist boundary, and three fan-outs. `PersistMentions` is an extra synchronous write that rides *inside* the persist transaction next to `PersistMessage` (so mention rows commit with their message), which is why the config list has eleven entries.
:::

Each pipe, precisely:

| # | Pipe | When | What it does |
| --- | --- | --- | --- |
| 1 | `NormalizeContent` | pre-persist | Trims and collapses runs of spaces/tabs in the body. Rejects an empty message (no body **and** no attachments) → `MessageRejectedException(empty_message)`. Rejects a body over the per-space `messages.max_length` (default 4000, `0` = unlimited) → `MessageRejectedException(message_too_long)`. Returns the normalised body in a fresh DTO. |
| 2 | `ParseMentions` | pre-persist | Regex-extracts `@token` mentions from the body and merges them with any caller-supplied mentions into `data.mentions`, de-duplicated. Headless: a token *is* the mentioned id — there is no directory lookup. |
| 3 | `AuthorizeSender` | pre-persist | The send gate. Not an active member → `NotAMemberException` (403). Member muted → `MessageRejectedException(muted)`. Role not granted `SendMessage` by the channel type → `MessageRejectedException(not_allowed)`. Rules are evaluated by `SenderAuthorization`, shared with the reaction path. |
| 4 | `ValidateAttachments` | pre-persist | For each attachment, checks the per-space `attachments.allowed_types` allow-list (empty = all) and the per-type `attachments.max_size` ceiling (falling back to `default`; `0` = unbounded). Unsupported type → `MessageRejectedException(attachment_type_not_allowed)`; oversized → `AttachmentTooLargeException` (413). No-op with no attachments. |
| 5 | `ApplyContentFilters` | pre-persist | Case-insensitive substring match of the body against `chatom.content_filters.blocklist`. Any hit → `MessageRejectedException(blocked_content)`. No-op when the list is empty. Heavier automod is a driver concern, not a config flag. |
| 6 | `EnforceRateLimit` | pre-persist | Per-sender, per-channel slow mode from the space setting `slow_mode` or the channel type's `slowModeSeconds` (`0` = off). Over the limit → `RateLimitExceededException` (429, with a `Retry-After`). An idempotent retry of an already-persisted `client_message_id` is exempt so a safe resend is never throttled. Backed by Laravel's `RateLimiter` so the cooldown survives across requests and workers. |
| 7 | `PersistMessage` | **boundary** | Inserts the row with `status = Sent` ("accepted by server") via the space-aware repository, and records the `Message` on the per-send `SendContext`. Idempotent on `(channel_id, client_message_id)`: a pre-insert `SELECT` short-circuits the common retry; a lost insert race catches the unique-violation and re-reads the winner's row. |
| 8 | `PersistMentions` | post-persist, in-txn | Writes the durable mention rows for the stored message **synchronously inside the send transaction**, so mentions commit together with their message — never as a deferred side-effect. Idempotent on `unique(message_id, user_id)`. |
| 9 | `BroadcastMessage` | post-persist, deferred | Fans the stored message out over the configured `BroadcastDriver` to the channel (event `message.created`). Deferred via `DB::afterCommit`, so nothing is broadcast for a send that rolls back, and no transport runs while the transaction is open. A `silent` message is not broadcast. |
| 10 | `TriggerWebhooks` | post-persist, in-txn | Stages a `MessageCreated` event in the transactional outbox via `WebhookDispatcher` (the `chatom:relay` command delivers it). Idempotent by `event_id` (`message.created:{id}`), so the outbox row commits **with** the message and a retried send never doubles it. |
| 11 | `NotifyOfflineMembers` | post-persist, deferred | Pushes to channel members who are offline (per the `PresenceStore`) and have notifications on, via the configured `PushDriver`, excluding the sender. Deferred via `DB::afterCommit`. A `silent` message notifies no one. |

### Atomicity (F10)

The whole pipeline runs inside a single `DB::transaction`:

- A **pre-persist rejection** (auth, rate limit, oversized attachment, blocked content) throws before anything is written and rolls back the empty transaction.
- The **message row** (`PersistMessage`), its **mention rows** (`PersistMentions`) and the **webhook outbox row** (`TriggerWebhooks`) all commit together or not at all.
- The **realtime and push fan-outs** (`BroadcastMessage`, `NotifyOfflineMembers`) defer their slow transport work to `DB::afterCommit`, so nothing is fanned out for a send that ultimately rolls back, and no external call runs while the transaction is held open.

### The `SendContext` seam

The pipeline payload stays the immutable `SendMessageData` command, so every pipe's `handle()` keeps typing the same DTO. The persisted `Message` is published through a per-send `SendContext` (bound fresh by the runner, never a singleton) so the post-boundary pipes — and `MessageService` itself — can read the stored message without changing the pipe signature.

### Customising the pipeline

You do not patch the package to extend the pipeline. A **channel type** can append extra pipes after the core steps, a **space** can append its own extra pipes, and a space can *replace* the whole base list via `pipeline(...)` while extra pipes still append. See [Extending chatom](/advanced/extending) and [Spaces](/concepts/spaces).

## Reading history — cursor only

`MessageService::history()` returns a `CursorPaginator`, **newest message first**. There is no offset pagination anywhere in chatom (ADR-003): offset paging degrades on large, fast-moving channels and double-counts when new messages arrive mid-scroll. Cursor paging is stable under writes.

```php
$page = Chatom::messages()->history($channel);          // first page, newest first
$next = Chatom::messages()->history($channel, cursor: $page->nextCursor()?->encode());

// Tune the page size (clamped to chatom.pagination.max_limit, default 100).
$page = Chatom::messages()->history($channel, limit: 30);
```

Under the hood the query orders by `created_at DESC` then the key descending (a stable tie-break), clamps the requested limit to the configured maximum, and stays space-aware by reading the channel's `space` discriminator. The default page size is `chatom.pagination.default_limit` (50).

Over REST:

```http
GET /api/v1/chatom/channels/{channel}/messages?cursor={cursor}&limit=30
```

returns a `MessageResource` collection with the cursor links. The caller must be authorized to *view* the channel.

::: tip Newest-first is deliberate
A chat UI opens at the bottom — the newest message. Returning newest-first means the first page is exactly what the user sees on open, and "load older" walks backwards via the next cursor.
:::

## Editing a message

```php
use Chatom\Chatom;
use Chatom\Messages\Data\EditMessageData;

$updated = Chatom::messages()->edit(
    $message,
    new EditMessageData(body: 'fixed typo'),       // extraData omitted = left untouched
);
```

`edit()` rewrites the `body`, stamps `edited_at = now()` (so a UI can show an "edited" marker), optionally replaces `extra_data` when the DTO carries a non-null value, and fires `MessageEdited`. Over REST it is `PATCH /messages/{message}`, authorized as update (own message **and** the channel-type grant), failing with `ActionNotAllowedException` (403) otherwise.

## Deleting a message

Deletion is always a **soft delete** — the row gets a `deleted_at` tombstone, never a hard wipe — carrying a scope:

```php
use Chatom\Chatom;
use Chatom\Messages\Enums\DeleteScope;

Chatom::messages()->delete($message, $actor, DeleteScope::SelfOnly);  // hide for me
Chatom::messages()->delete($message, $actor, DeleteScope::Everyone);  // remove for all
```

| Scope | Value | Meaning |
| --- | --- | --- |
| `DeleteScope::SelfOnly` | `self` | Hide the message only for the acting reader. |
| `DeleteScope::Everyone` | `everyone` | Remove the message for every member of the channel. |

`delete()` soft-deletes the row and fires `MessageDeleted` carrying the actor and the scope, so listeners can fan out the deletion correctly (a self-delete and an everyone-delete broadcast differently). Over REST it is `DELETE /messages/{message}` with a `scope` field (defaulting to `self`), authorized as delete — own vs any — by the channel-type grant. A successful delete returns `204 No Content`.

Because messages are soft-deleted, the tombstone keeps thread structure (`reply_to_id`, `parent_id`, `thread_root_id`) and reply counts coherent rather than leaving dangling references.

## Where to go next

- [Members, roles & grants](/concepts/members-and-grants) — how `created_by`, roles and the channel-type grant matrix decide who may send, edit, delete and pin.
- [Spaces (embeddable modules)](/concepts/spaces) — per-space id strategy, table map, feature flags, channel-type scope and pipeline overrides.
- [Reactions, pins & mentions](/features/reactions-pins-mentions) — what `reaction_summary`, the pins table and the mention rows feed.
- [Realtime broadcasting](/realtime/broadcasting) and [Webhooks & the outbox](/realtime/webhooks) — where `BroadcastMessage` and `TriggerWebhooks` deliver to.
- [REST API reference](/reference/rest-api) — the full HTTP surface and the domain-exception → status mapping.
