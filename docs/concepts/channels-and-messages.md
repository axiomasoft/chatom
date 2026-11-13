---
title: Channels & messages
---

# Channels & messages

Channels are the channel containers and messages are what flows through them. This page describes both entities, the `message.send` operation pipeline, cursor-only history, edits, deletes and deterministic 1:1 direct channels.

[[toc]]

## The two core entities

Everything in chatom hangs off two tables: `chatom_channels` and `chatom_messages` (names are configurable — see [Configuration](/reference/configuration)). Both are space-aware: a `space` discriminator column on each row keeps the default space and any custom [spaces](/concepts/spaces) cohabiting in one schema without bleeding into each other. Both are soft-deleted, so a delete is a reversible tombstone rather than a destructive wipe.

You never touch these models directly through Eloquent in application code. The public facade returns transport-agnostic module interfaces:

```php
use Chatom\Facades\Chatom;

$channels = Chatom::channels(); // Chatom\Channels\Contracts\Channels
$messages = Chatom::messages(); // Chatom\Messages\Contracts\Messages
```

The services orchestrate; the repositories own the queries; the models own only their shape, casts and relations. No `where`-chains live in the services.

## The Channel entity

`Chatom\Channels\Models\Channel` is a channel container. It is `SoftDeletes`, carries the optional `extra_data` JSONB escape hatch (via `HasExtraData`), and resolves its table name through the space-aware config layer (`Config::table('channels')`).

### Columns

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid7 / ulid / bigint | Primary key; strategy is per-space (`chatom.ids.default`, default `uuid7`). |
| `space` | string | Space discriminator. `null`/default space rows live alongside custom-space rows. |
| `type` | string | **The channel-type key** — `direct`, `messaging`, or any registered type. Indexed. |
| `name` | string, nullable | Display name. Direct channels leave it null. |
| `description` | text, nullable | |
| `avatar_url` | string, nullable | |
| `created_by` | actor identifier | The creator's `Actor` id (seated as `Owner`). |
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
use Chatom\Facades\Chatom;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\QueryChannels;

$channel = Chatom::channels()->create(new CreateChannel(
    type: 'messaging',
    createdBy: $userRef,
    name: 'Project Aurora',
    members: [$aliceRef, $bobRef],
));

// Cursor-paginated, newest-activity first, scoped to the actor's channels.
$page = Chatom::channels()->query(new QueryChannels(
    viewer: $userRef,
    type: 'messaging',
    includeArchived: false,
    limit: 50,
));
```

`create()` runs one transaction — it inserts the channel, seats the creator as `Owner` and each actor in `members` as `Member` — then fires the domain events after commit.

The other lifecycle calls are thin wrappers that mutate via the repository and fire a fact event: `update()` → `ChannelUpdated`, `archive()` / `unarchive()` → `ChannelArchived(archived: bool)`, plus `addMember` / `removeMember` / `updateRole` / `mute` / `unmute` and a soft-delete `delete()`.

::: warning Channel-type scope is enforced before the transaction opens
If a space restricts the channel types it accepts (`allowedChannelTypes()` returns a non-null list), `create()` of any other type fails fast with `InvalidChannelTypeException` (HTTP 422) before any rows are written. An unset scope allows every registered type. `direct()` bypasses this check — the internal `direct` type has its own dedicated API.
:::

## Direct (1:1) channels

A direct channel is the one canonical channel between exactly two members. `direct()` is an **idempotent get-or-create**: call it any number of times, from any number of processes, with the pair in any order, and you converge on the same single frozen channel.

```php
$dm = Chatom::channels()->openDirect(new OpenDirectChannel($aliceRef, $bobRef));
// Reversing the two refs returns the same id and row.
```

### How the determinism works

The channel id is a **UUIDv5 hash** of the sorted member pair under a fixed namespace:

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
| `sender_id` | actor identifier | The author's `Actor` id. |
| `type` | string → `MessageType` | Cast enum. `regular`, `system`, `ephemeral`, `error`, `deleted`. The genus of the message, **not** its media. |
| `body` | text, nullable | Message text. Nullable so an attachment-only message is valid. |
| `status` | string → `MessageStatus` | Cast enum. `sending`, `sent`, `delivered`, `read`. Server-acceptance status; per-recipient read state is derived from member cursors, not this column. |
| `silent` | boolean, default `false` | A silent message is persisted but **not** broadcast, not pushed, and excluded from unread counts. |
| `reply_to_id` | reference, nullable | The message this one is a direct reply to. |
| `parent_id` | reference, nullable | The parent message (threading). |
| `thread_root_id` | reference, nullable | The root of the thread this message belongs to. |
| `quoted_message_id` | reference, nullable | A quoted/forwarded message. |
| `client_message_id` | string, nullable | Client key for send idempotency. Unique per `(channel_id, sender_id, client_message_id)`. The receipt key also includes the space and actor. |
| `reaction_summary` | JSON, nullable | Denormalised emoji→count map, refreshed on reaction writes. Cast to `array`. |
| `extra_data` | JSONB, nullable | Consumer escape hatch (mutable `ArrayObject`). |
| `edited_at` | timestamp, nullable | Stamped by `edit()`; null means never edited. |
| `deleted_at` | timestamp, nullable | Soft-delete tombstone. |
| `created_at` / `updated_at` | timestamps | |

### Reply, parent and thread columns

Three nullable self-references model channel structure independently:

- **`reply_to_id`** — a flat reply pointer ("in reply to that message").
- **`parent_id`** — the immediate parent in a threaded view.
- **`thread_root_id`** — the top of the thread, so an entire thread can be fetched without walking parents.

Replies are linked through `reply_to_id`, `parent_id` and `thread_root_id`. These columns are structure, not content: a visible reply keeps them when the message it points at is deleted, pending or hidden, so a thread stays reconstructable. Resolving the target gives the `404 message_not_found` of a missing id, and a client renders a "message removed" placeholder; the id alone discloses neither body nor author. Message responses do not include a reply count; applications that need a thread badge must compute their own aggregate.

This is deliberate and not viewer-dependent. Inside a channel the reader may view, a message's identity and place in the stream (its id, position and revision, and the reply, parent and root links) are structure: recovery returns a withheld or deleted row as a content-free tombstone for the same reason, so a client cache converges. Masking the links per viewer would orphan visible replies, give moderators and members different thread trees, and hide nothing recovery already returns. A new link is different: a send may reply to, or open a thread under, only a message the sender is shown (`MessageVisibility` for the sender in that channel). A deleted target is refused for everyone and a pending or hidden one for everyone but a moderator of the channel, with `422 message_rejected` (`reply_to_invalid`, `parent_invalid`) exactly like a missing id, so a send never tells whether a guessed id names a withheld message. Ancestors above the parent may be deleted or withheld; the thread root is derived through them. What is never shown is content: body, document, extra data, reactions, pins, mentions, search hits, votes and anything counted from them.

### Relations

```php
$message->channel();     // BelongsTo<Channel>
$message->replyTo();     // BelongsTo<Message> via reply_to_id
$message->reactions();   // HasMany<Reaction>
$message->attachments(); // HasMany<Attachment>
```

### `client_message_id` idempotency

When the client supplies a `client_message_id`, the send is one space receipt. The receipt key is the space, the actor, `message.send`, the channel target, and that client key. The fingerprint is version 1 of the normalized intent and is not part of the key. The same key and fingerprint return the committed message. A different fingerprint or fingerprint version conflicts and writes nothing. Another actor using the same client key is a different receipt.

A retry checks current membership before it returns a body. A removed member gets the same membership denial as a new send, and the message stays. A soft-deleted message is returned as a content-free frame: the id remains, the body does not, and the retry does not restore the text. After a purge the receipt stays and the retry is not found; it does not create another message. There is no receipt TTL.

The messages table also has a unique `(channel_id, sender_id, client_message_id)` index. That index is not the receipt.

## The send pipeline

Send runs through `message.send` in the operation runner. Prepare resolves the document; Authorize checks the sender before content validation; Validate normalizes content and runs contributed gates before the terminal rate limit. Lock acquires the channel lock, Reauthorize repeats sender authorization, and Persist/Project/Record write the message, contributed rows and outbox atomically. Broadcast, push and the `MessageSent` fact run after commit. Keyed replay returns the committed result without repeating effects.

### The command: `SendMessage`

```php
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\MessageType;

$data = new SendMessage(
    channel: $channel->id,
    sender: $userRef,
    content: MessageDocument::fromPlainText('Hello @bob'),
    type: MessageType::Regular,          // default
    replyTo: null,
    parent: null,
    extraData: [],
    clientMessageId: 'b1f3…',            // optional idempotency key
    silent: false,
);

$message = Chatom::messages()->send($data)->message;
```

The public DTO is immutable. The adapter converts it to the internal pipeline input before applying the existing send behavior.

### Atomicity and extension stages

Failures in Persist, Project or Record roll back message, contributed rows and outbox together. The receipt records a rolled-back attempt and permits the same intent to retry. `OperationContext` holds write-once facts and never becomes a container binding. `SentMessage` exposes the stored public model to Project stages. Contributions use `StageDefinition`; inspect the graph with `chatom:pipelines message.send`.

## Reading history — cursor only

`Messages::history()` returns `Page<MessageView>`, **newest message first**. There is no offset pagination anywhere in chatom.

```php
$page = Chatom::messages()->history(new MessageHistory($channel->id));
$next = Chatom::messages()->history(new MessageHistory($channel->id, cursor: $page->nextCursor));

// Tune the page size. MessageHistory throws InvalidCommandException outside 1..100.
$page = Chatom::messages()->history(new MessageHistory($channel->id, limit: 30));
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

## Who sees a message

One rule decides which messages a reader is shown, inside a channel the channel policy lets that reader view: `Chatom\Messages\MessageVisibility`. A message is shown when it is not deleted and not withheld from the stream (`MessageStatus::isHiddenFromStream()`: `pending`, `hidden`). A moderator of its channel, an active member whose role is granted `ChannelAction::DeleteAnyMessage`, is shown the withheld ones too where a surface is about moderation (the forum topic post list, its flag queue, flag, hide and restore). A deleted message is shown to nobody, and the author has no exception: their own pending or hidden message answers like a missing one.

Every read that reaches a reader narrows through it: history, a message, pins, mentions, search, unread counts, recovery's pins and bodies, and in the forum the topic posts, post numbers, scores, the accepted-answer pointer and search. A reader who is not shown a message gets the answer they would get if it had never existed; `tests/Integration/Security/VisibilityMatrixTest.php` checks that for every route, status and reader, and `tests/Arch/MessageVisibilityTest.php` fails on a read of a messages table that bypasses the rule.

```php
use Chatom\Messages\MessageVisibility;

// What every member is shown: the scope of a counter, a rank, a listing across channels or a fan-out.
MessageVisibility::stream()->constrain($query);

// What one reader is shown in one channel: the stream, plus withheld messages for its moderator.
MessageVisibility::forViewer($actor, $channel)->shows($message);
```

A withheld message is no target of a content operation either: an edit, a reaction, a pin or unpin and a node action are refused, also through the PHP API and when a hide commits while the request is in flight, so nothing about it fans out to the channel or the outbox. Deleting it remains possible; its `message.deleted` fan-out carries the id only.

## Editing a message

```php
use Chatom\Documents\Data\MessageDocument;
use Chatom\Facades\Chatom;
use Chatom\Messages\Data\EditMessage;

$updated = Chatom::messages()->edit(new EditMessage(
    message: $message->id,
    actor: $actorRef,
    content: MessageDocument::fromPlainText('fixed typo'),
));
```

`edit()` rewrites the `body`, stamps `edited_at = now()` (so a UI can show an "edited" marker), optionally replaces `extra_data` when the DTO carries a non-null value, and fires `MessageEdited`. Over REST it is `PATCH /messages/{message}`, authorized as update (own message **and** the channel-type grant), failing with `ActionNotAllowedException` (403) otherwise.

## Deleting a message

Deletion is always a **soft delete** — the row gets a `deleted_at` tombstone, never a hard wipe — carrying a scope:

```php
use Chatom\Facades\Chatom;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Enums\DeleteScope;

Chatom::messages()->delete(new DeleteMessage($message->id, $actorRef, DeleteScope::SelfOnly, $message->revision));
Chatom::messages()->delete(new DeleteMessage($message->id, $actorRef, DeleteScope::Everyone, $message->revision));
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
- [Reactions, pins & mentions](/concepts/reactions-pins-mentions) — what `reaction_summary`, the pins table and the mention rows feed.
- [Realtime broadcasting](/packages/core/broadcasting) and [Webhooks & the outbox](/packages/webhooks/outbox-and-relay) — the optional delivery paths after the core operation commits.
- [REST API reference](/reference/rest-api) — the full HTTP surface and the domain-exception → status mapping.
