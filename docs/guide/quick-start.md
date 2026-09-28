---
title: Quick start
description: A five-minute, end-to-end tour of chatom — make a model Chatable, create a channel, add members, send a message, read history, react and pin — via both the PHP API and the REST surface.
---

# Quick start

This is a five-minute, end-to-end tour of chatom: you make one of your models a chat participant, create a channel, add a member, send a message, page through history, then react and pin. Everything below is runnable and uses the real API — the [`Chatom`](/reference/rest-api) facade with its services and DTOs, and the equivalent [REST](/reference/rest-api) calls.

::: tip Before you start
This page assumes the package is installed and migrated. If not, run `php artisan chatom:install` first — see [Installation](./installation). The default panel uses the `uuid7` id strategy and the `chatom_*` tables, which is what every snippet here relies on.
:::

## 0. Make a model `Chatable`

chatom owns no users table — any model that can take part in a chat implements the [`Chatable`](/concepts/members-and-grants) contract. That is the only coupling between your identity layer and the chat domain.

```php
use Chatom\Actors\Contracts\Chatable;
use Illuminate\Database\Eloquent\Model;

final class User extends Model implements Chatable
{
    public function getChatomId(): string|int
    {
        return $this->getKey();
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return $this->avatar_url;
    }
}
```

That is the whole contract — three methods. From here on, every chatom call that needs an actor takes a `Chatable` object (not a bare id), so participants of any model resolve uniformly.

::: tip Channel types
`create()` takes a `type` string — a key into the channel-type registry. The examples below use `'messaging'`; use whatever types you have registered, or the built-in `direct` type via [`channels()->direct()`](#bonus-direct-1-1-channels). See [Channel types & grants](/concepts/channels-and-messages#the-type-discriminator). The built-in presets are `messaging`, `team`, and `support` — there is no `group` type.
:::

## 1. Create a channel

A channel is created from a [`CreateChannelData`](/reference/rest-api#create-channel) command. The creator is seated as `Owner`, any `memberIds` you pass are seated as `Member`, all in one transaction; `ChannelCreated` and one `MemberAdded` per seated member fire **after** the transaction commits.

::: code-group

```php [PHP]
use Chatom\Facades\Chatom;
use Chatom\Channels\Data\CreateChannelData;

$alice = User::find(1);

$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $alice->getChatomId(),
    name: 'Launch team',
    memberIds: [],            // extra initial members, beyond the creator
    settings: [],             // overrides on top of the channel-type definition
    extraData: [],            // free-form JSON escape hatch
));

$channel->getKey(); // the channel id (a uuid7 on the default panel)
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{
    "type": "messaging",
    "name": "Launch team",
    "member_ids": []
  }'
```

```json [201 Created]
{
  "data": {
    "id": "0190f0c2-1a2b-7c3d-9e4f-aa11bb22cc33",
    "type": "messaging",
    "name": "Launch team",
    "frozen": false,
    "member_count": 1,
    "settings": null,
    "extra_data": null,
    "last_message_at": null,
    "archived_at": null,
    "created_at": "2026-06-30T07:00:00+00:00",
    "updated_at": "2026-06-30T07:00:00+00:00"
  }
}
```

:::

::: tip Who is the actor over REST?
Every REST route runs the configured base middleware (`api` by default) plus `chatom.user`, which resolves the acting `Chatable` from your configured resolver — by default the authenticated guard user — and returns `401` when it cannot. The `created_by` of a channel is always the resolved actor, never a body field, so it cannot be spoofed. The route prefix is `api/v1/chatom` by default (`CHATOM_ROUTE_PREFIX`).
:::

## 2. Add a member

Adding (or reactivating) a member is a single call; it fires `MemberAdded` after the row is written. The default role is `Member`.

::: code-group

```php [PHP]
use Chatom\Members\Enums\MemberRole;

$bob = User::find(2);

$member = Chatom::channels()->addMember(
    channel: $channel,
    actor: $bob,
    role: MemberRole::Member,   // Owner | Moderator | Member | Guest
);
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/members \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "user_id": "2", "role": "member" }'
```

:::

::: warning Authorization
Over REST, `addMember` is authorized by the panel's channel policy (`addMember` grant) — a member without the grant gets `403 action_not_allowed`. The PHP service call itself does **not** run that policy check; it is the responsibility of the caller (the controller does it for you). See [Members & grants](/concepts/members-and-grants).
:::

## 3. Send a message

`send()` is the **only** way a message enters the system. You build a [`SendMessageData`](/reference/rest-api#send-message) command and hand it to the service, which fires the cancellable `MessageSending`, drives the command through the [send pipeline](/advanced/extending#custom-send-pipeline-pipes) (normalize → parse mentions → authorize → validate attachments → content filters → rate limit → **persist** → mentions → broadcast → webhooks → push), then fires `MessageSent`.

::: code-group

```php [PHP]
use Chatom\Messages\Data\SendMessageData;

$message = Chatom::messages()->send(new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $alice,
    body: 'Hello team 👋',
));

$message->getKey();        // the new message id
$message->getAttribute('body'); // 'Hello team 👋'
```

```php [PHP — with options]
use Chatom\Messages\Data\SendMessageData;

$reply = Chatom::messages()->send(new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $bob,
    body: 'Welcome aboard, @alice!',
    replyToId: (string) $message->getKey(), // quote/reply
    mentions: [$alice->getChatomId()],      // durable mention targets
    silent: false,                          // true = no unread bump / no push
    extraData: ['source' => 'web'],         // free-form JSON
));
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "body": "Hello team 👋" }'
```

```json [201 Created]
{
  "data": {
    "id": "0190f0c3-44d5-7a6b-8c9d-ee55ff6600aa",
    "channel_id": "0190f0c2-1a2b-7c3d-9e4f-aa11bb22cc33",
    "sender_id": "1",
    "type": "regular",
    "status": "sent",
    "body": "Hello team 👋",
    "silent": false,
    "reply_to_id": null,
    "parent_id": null,
    "reply_count": 0,
    "reaction_summary": null,
    "client_message_id": null,
    "extra_data": null,
    "edited_at": null,
    "created_at": "2026-06-30T07:01:00+00:00",
    "updated_at": "2026-06-30T07:01:00+00:00",
    "extra": null
  }
}
```

:::

::: tip The DTO is immutable
`SendMessageData` is a `readonly` command — the single input shape for the pipeline. Pipes that enrich the message (e.g. mention parsing rewriting the body) produce a fresh copy via `->with(...)` rather than mutating it. Over REST, `body` is `required_without:attachments`, so an attachments-only message is allowed.
:::

If a listener vetoes `MessageSending` (returns `false`), `send()` throws `MessageRejectedException` (`422 message_rejected` over REST). That is the one place you can reject a send before it persists.

## 4. Read history (cursor)

History is **cursor-paginated, newest first** (no offset paging). `history()` returns a Laravel `CursorPaginator`; pass its `nextCursor()` back to walk older messages. The limit is clamped to the configured maximum.

::: code-group

```php [PHP]
$page = Chatom::messages()->history(
    channel: $channel,
    cursor: null,   // null = first (newest) page
    limit: 50,      // clamped to pagination.max_limit (default 100)
);

foreach ($page as $message) {
    echo $message->getAttribute('body'), PHP_EOL;
}

// Next (older) page:
$next = $page->nextCursor()?->encode();

if ($next !== null) {
    $older = Chatom::messages()->history(channel: $channel, cursor: $next);
}
```

```bash [REST]
# first page
curl https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>'

# next (older) page — pass the cursor from the previous response's meta
curl 'https://app.test/api/v1/chatom/channels/{channel}/messages?cursor=eyJpZCI6...' \
  -H 'Authorization: Bearer <token>'
```

```json [200 OK]
{
  "data": [
    { "id": "0190f0c3-44d5-...", "body": "Hello team 👋", "...": "..." }
  ],
  "links": { "first": null, "last": null, "prev": null, "next": "...?cursor=eyJpZCI6..." },
  "meta": { "path": "https://app.test/api/v1/chatom/channels/{channel}/messages" }
}
```

:::

::: tip Mark as read
Reading history does not move the unread cursor. Advance a reader's read pointer explicitly with `Chatom::readReceipts()->markRead(channel: $channel, reader: $alice)` (defaults to the channel's latest message). Unread state is a single cursor per member — not a row per message — so `unreadCount($channel, $actor)` and `totalUnread($actor)` are cheap. See [Read receipts](/features/presence#read-receipts-a-cursor-not-a-fan-out).
:::

## 5. React and pin

### React

Reactions are idempotent on `message + user + emoji`. Adding refreshes the message's denormalized `reaction_summary` (so reads never aggregate) and fires `ReactionAdded` **only** when the row is actually created — re-adding the same emoji is a silent no-op.

::: code-group

```php [PHP]
$reaction = Chatom::reactions()->add(
    message: $message,
    actor: $bob,
    emoji: '👍',
);

// emoji => { count, me } for the viewer
$summary = Chatom::reactions()->summary(message: $message, for: $bob);
// e.g. ['👍' => ['count' => 1, 'me' => true]]

// idempotent remove (fires ReactionRemoved only if a row was deleted)
Chatom::reactions()->remove(message: $message, actor: $bob, emoji: '👍');
```

```bash [REST]
# add
curl -X POST https://app.test/api/v1/chatom/messages/{message}/reactions \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "emoji": "👍" }'

# remove
curl -X DELETE https://app.test/api/v1/chatom/messages/{message}/reactions \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "emoji": "👍" }'
```

```json [201 Created]
{
  "data": {
    "id": "0190f0c4-77e8-7b9c-...",
    "message_id": "0190f0c3-44d5-...",
    "user_id": "2",
    "emoji": "👍",
    "created_at": "2026-06-30T07:02:00+00:00"
  }
}
```

:::

::: warning Reaction authorization
`add()` enforces both the channel-type `reactions` flag and the role's `AddReaction` grant. A non-member or a member without the grant throws `ReactionNotAllowedException` (`403 reaction_not_allowed`).
:::

### Pin

Pinning is idempotent on `channel + message` and requires the actor to be a member granted `ChannelAction::PinMessage`. `MessagePinned` fires only on a real transition.

::: code-group

```php [PHP]
$pin = Chatom::pins()->pin(message: $message, actor: $alice);

// cursor-paginated pins, newest first, each with its message eager-loaded
$pins = Chatom::pins()->pinsFor(channel: $channel);

// idempotent unpin
Chatom::pins()->unpin(message: $message, actor: $alice);
```

```bash [REST]
# pin
curl -X POST https://app.test/api/v1/chatom/messages/{message}/pin \
  -H 'Authorization: Bearer <token>'

# list a channel's pins
curl https://app.test/api/v1/chatom/channels/{channel}/pins \
  -H 'Authorization: Bearer <token>'

# unpin
curl -X DELETE https://app.test/api/v1/chatom/messages/{message}/pin \
  -H 'Authorization: Bearer <token>'
```

:::

::: warning Pin authorization
A non-member throws `NotAMemberException` (`403 not_a_member`); a member without the `PinMessage` grant throws `ActionNotAllowedException` (`403 action_not_allowed`).
:::

## Bonus: direct (1:1) channels {#bonus-direct-1-1-channels}

For a one-to-one conversation, skip `create()` entirely. `direct()` is a deterministic, idempotent get-or-create: the channel id is a stable `UUIDv5` hash of the sorted participant pair, so concurrent or repeated calls converge on exactly one frozen channel.

```php
$dm = Chatom::channels()->direct($alice, $bob);
// calling it again with the same pair returns the same channel — no duplicate
```

::: warning uuid-only
Deterministic direct ids require a uuid id strategy. The default panel is `uuid7`, so this works out of the box. On a `bigint`- or `ulid`-keyed panel, `direct()` throws `DirectChannelsUnsupportedException` (`422 direct_channels_unsupported`).
:::

## Putting it together

```php
use Chatom\Facades\Chatom;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Members\Enums\MemberRole;

$alice = User::find(1);
$bob   = User::find(2);

// 1. create
$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $alice->getChatomId(),
    name: 'Launch team',
));

// 2. add a member
Chatom::channels()->addMember(channel: $channel, actor: $bob, role: MemberRole::Member);

// 3. send
$message = Chatom::messages()->send(new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $alice,
    body: 'Hello team 👋',
));

// 4. read history (newest first)
$history = Chatom::messages()->history(channel: $channel);

// 5. react + pin
Chatom::reactions()->add(message: $message, actor: $bob, emoji: '👍');
Chatom::pins()->pin(message: $message, actor: $alice);

// mark Bob caught up
Chatom::readReceipts()->markRead(channel: $channel, reader: $bob);
```

## What's next

- [Configuration](./configuration) — id strategy, drivers, tables, feature flags.
- [Panels](/concepts/panels) — embed several isolated chats in one app.
- [Send pipeline](/advanced/extending#custom-send-pipeline-pipes) — the eleven stages every message passes through, and how to extend them.
- [REST API reference](/reference/rest-api) — every endpoint, request shape and the domain-exception → HTTP status mapping.
- [Realtime broadcasting](/realtime/broadcasting) — after-commit, panel-aware fan-out over a swappable driver.

::: tip Error responses
Every domain exception maps to a stable JSON error: `{ "error": "<error_code>", "message": "<human-readable>" }` with the matching HTTP status (404 `channel_not_found`, 403 `not_a_member`, 422 `message_rejected`, 429 `rate_limit_exceeded`, …). See the [REST API reference](/reference/rest-api#error-contract).
:::
