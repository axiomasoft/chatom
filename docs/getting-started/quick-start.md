---
title: Quick start
description: A five-minute, end-to-end tour of chatom — make a model Actor, create a channel, add members, send a message, read history, react and pin — via both the PHP API and the REST surface.
---

# Quick start

This is a five-minute, end-to-end tour of chatom: you make one of your models a chat member, create a channel, add a member, send a message, page through history, then react and pin. Everything below is runnable and uses the real API — the [`Chatom`](/reference/rest-api) facade with its services and DTOs, and the equivalent [REST](/reference/rest-api) calls.

::: tip Before you start
This page assumes the package is installed and migrated. If not, run `php artisan chatom:install` first — see [Installation](/getting-started/installation). The default space uses the `uuid7` id strategy and the `chatom_*` tables, which is what every snippet here relies on.
:::

## 0. Make a model `Actor`

chatom owns no users table — any model that can take part in a chat implements the [`Actor`](/concepts/members-and-grants) contract. That is the only coupling between your identity layer and the chat domain.

```php
use Chatom\Actors\Contracts\Actor;
use Illuminate\Database\Eloquent\Model;

final class User extends Model implements Actor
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

That is the whole contract — three methods. Application API calls identify actors with `ActorRef`, which combines a provider type and id. For the built-in user provider, use `ActorRef::of('user', $user->getChatomId())`.

::: tip Channel types
`create()` takes a `type` string — a key into the channel-type registry. The examples below use `'messaging'`; use whatever types you have registered, or open a direct channel with `channels()->openDirect()`. See [Channel types & grants](/concepts/channels-and-messages#the-type-discriminator).
:::

## 1. Create a channel

A channel is created from a [`CreateChannel`](/reference/rest-api#create-channel) command. The creator is seated as `Owner`, and each actor in `members` is seated as `Member`, all in one transaction.

::: code-group

```php [PHP]
use Chatom\Facades\Chatom;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\CreateChannel;

$alice = User::find(1);

$aliceRef = ActorRef::of('user', $alice->getChatomId());
$channel = Chatom::channels()->create(new CreateChannel(
    type: 'messaging',
    createdBy: $aliceRef,
    name: 'Launch team',
    members: [],              // extra initial members, beyond the creator
    settings: [],             // overrides on top of the channel-type definition
    extraData: [],            // free-form JSON escape hatch
));

$channel->id->value; // the channel id (a uuid7 on the default space)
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
    "title": null,
    "frozen": false,
    "revision": 1,
    "member_count": 0,
    "settings": null,
    "extra_data": null,
    "last_message_at": "2026-06-30T07:00:00+00:00",
    "archived_at": null,
    "locked_at": null,
    "created_at": "2026-06-30T07:00:00+00:00",
    "updated_at": "2026-06-30T07:00:00+00:00"
  }
}
```

:::

::: warning Known issue in 1.0.0-rc.1
The create response reports `member_count: 0` even though the creator is already a member. Read the channel again (`GET /channels/{channel}`) when you need the count.
:::

::: tip Who is the actor over REST?
Every REST route runs the configured base middleware (`api` by default) plus `chatom.user`, which resolves the acting `Actor` from your configured resolver — by default the authenticated guard user — and returns `401` when it cannot. The `created_by` of a channel is always the resolved actor, never a body field, so it cannot be spoofed. The route prefix is `api/v1/chatom` by default (`CHATOM_ROUTE_PREFIX`).
:::

## 2. Add a member

Adding (or reactivating) a member is a single call; it fires `MemberAdded` after the row is written. The default role is `Member`.

::: code-group

```php [PHP]
use Chatom\Members\Data\AddMember;
use Chatom\Members\Enums\MemberRole;

$bob = User::find(2);
$bobRef = ActorRef::of('user', $bob->getChatomId());

$member = Chatom::members()->add(new AddMember(
    channel: $channel->id,
    member: $bobRef,
    role: MemberRole::Member,   // Owner | Moderator | Member | Guest
    actor: $aliceRef,
));
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/members \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "user_id": "2", "role": "member" }'
```

:::

::: danger Known issue in 1.0.0-rc.1
With the default `EloquentUserProvider`, `POST /channels/{channel}/members` and `DELETE /channels/{channel}/members/{member}` return `422 unknown_actor_type`: the endpoint builds an actor reference that no registered provider recognizes. Add and remove members through the PHP API until this is fixed.
:::

::: warning Authorization
`member.add` authorizes the `actor` you pass against the channel type's `add_members` grant, both before and again under the channel lock. A caller without the grant gets `403 action_not_allowed`. Pass the real acting actor. See [Members & grants](/concepts/members-and-grants).
:::

## 3. Send a message

`send()` is the **only** way a message enters the system. Build a public [`SendMessage`](/reference/rest-api#send-message) command and hand it to the Application API.

::: code-group

```php [PHP]
use Chatom\Messages\Data\SendMessage;

$result = Chatom::messages()->send(SendMessage::text(
    channel: $channel->id,
    sender: $aliceRef,
    body: 'Hello team 👋',
));
$message = $result->message;

$message->id->value;
$message->body; // 'Hello team 👋'
```

```php [PHP — with options]
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\SendMessage;

$reply = Chatom::messages()->send(new SendMessage(
    channel: $channel->id,
    sender: $bobRef,
    content: MessageDocument::fromPlainText('Welcome aboard, @alice!'),
    replyTo: $message->id,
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
    "sender": { "type": "user", "id": "1" },
    "sender_kind": "human",
    "type": "regular",
    "status": "sent",
    "content": { "schemaVersion": 1, "type": "doc", "content": [{ "type": "paragraph", "content": [{ "type": "text", "text": "Hello team 👋" }] }] },
    "nodes": [],
    "position": 1,
    "revision": 1,
    "body": "Hello team 👋",
    "silent": false,
    "reply_to_id": null,
    "parent_id": null,
    "reaction_summary": null,
    "client_message_id": null,
    "extra_data": null,
    "edited_at": null,
    "created_at": "2026-06-30T07:01:00+00:00",
    "updated_at": "2026-06-30T07:01:00+00:00",
    "viewer_state": null,
    "extra": null
  }
}
```

:::

With `axiomasoft/chatom-attachments` installed, every message also carries an `attachments` array. In history responses, `viewer_state` holds the viewer's capabilities (`{"capabilities": {"can_edit": true, "can_delete": true}}`).

::: tip The DTO is immutable
`SendMessage` is a `final readonly` command. Its `content` is a structured `MessageDocument`; `SendMessage::text()` is the convenience constructor for plain text.
:::


## 4. Read history (cursor)

History is **cursor-paginated, newest first** (no offset paging). `history()` returns `Page<MessageView>`; pass its `nextCursor` into the next query.

::: code-group

```php [PHP]
use Chatom\Messages\Data\MessageHistory;

$page = Chatom::messages()->history(new MessageHistory(
    channel: $channel->id,
    cursor: null,   // null = first (newest) page
    limit: 50,      // clamped to pagination.max_limit (default 100)
));

foreach ($page->items as $message) {
    echo $message->body, PHP_EOL;
}

// Next (older) page:
$next = $page->nextCursor;

if ($next !== null) {
    $older = Chatom::messages()->history(new MessageHistory(channel: $channel->id, cursor: $next));
}
```

```bash [REST]
# first page
curl https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>'

# next (older) page — pass meta.next_cursor from the previous response
curl 'https://app.test/api/v1/chatom/channels/{channel}/messages?cursor=MjEzNmNi...' \
  -H 'Authorization: Bearer <token>'
```

```json [200 OK]
{
  "data": [
    { "id": "0190f0c3-44d5-...", "body": "Hello team 👋", "...": "..." }
  ],
  "links": { "first": null, "last": null, "prev": null, "next": "..." },
  "meta": {
    "path": "https://app.test/api/v1/chatom/channels/{channel}/messages",
    "per_page": 50,
    "next_cursor": "MjEzNmNi...",
    "prev_cursor": null,
    "cursor": null
  }
}
```

:::

::: tip Mark as read
Reading history does not move the unread cursor. Advance it explicitly with `Chatom::readState()->markRead(new MarkRead($channel->id, $aliceRef))`. Unread state is one cursor per member. See [Read receipts](/packages/presence/#read-receipts-a-cursor-not-a-fan-out).
:::

## 5. React and pin

### React

Reactions are idempotent on `message + user + emoji`. Adding refreshes the message's denormalized `reaction_summary` (so reads never aggregate) and fires `ReactionAdded` **only** when the row is actually created — re-adding the same emoji is a silent no-op.

::: code-group

```php [PHP]
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\ReactionSummary;
use Chatom\Reactions\Data\RemoveReaction;

Chatom::reactions()->add(new AddReaction($message->id, $bobRef, '👍'));

$summary = Chatom::reactions()->summary(new ReactionSummary($message->id, $bobRef));

// idempotent remove (fires ReactionRemoved only if a row was deleted)
Chatom::reactions()->remove(new RemoveReaction($message->id, $bobRef, '👍'));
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
    "reactor": { "type": "user", "id": "2" },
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
use Chatom\Pins\Data\ListPins;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\UnpinMessage;

$pin = Chatom::pins()->pin(new PinMessage($message->id, $aliceRef));

$pins = Chatom::pins()->list(new ListPins($channel->id));

// idempotent unpin
Chatom::pins()->unpin(new UnpinMessage($message->id, $aliceRef));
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

For a one-to-one channel, skip `create()` entirely. `openDirect()` is a deterministic, idempotent get-or-create: the channel id is a stable `UUIDv5` hash of the sorted member pair, so concurrent or repeated calls converge on exactly one frozen channel.

```php
use Chatom\Channels\Data\OpenDirectChannel;

$dm = Chatom::channels()->openDirect(new OpenDirectChannel($aliceRef, $bobRef));
// calling it again with the same pair returns the same channel — no duplicate
```

::: warning uuid-only
Deterministic direct ids require a uuid id strategy. The default space is `uuid7`, so this works out of the box. On a `bigint`- or `ulid`-keyed space, `openDirect()` throws `DirectChannelsUnsupportedException` (`422 direct_channels_unsupported`).
:::

## Putting it together

```php
use Chatom\Facades\Chatom;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Members\Data\AddMember;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\SendMessage;
use Chatom\Members\Enums\MemberRole;
use Chatom\Pins\Data\PinMessage;
use Chatom\Reactions\Data\AddReaction;
use Chatom\ReadState\Data\MarkRead;

$alice = User::find(1);
$bob   = User::find(2);
$aliceRef = ActorRef::of('user', $alice->getChatomId());
$bobRef = ActorRef::of('user', $bob->getChatomId());

// 1. create
$channel = Chatom::channels()->create(new CreateChannel(
    type: 'messaging',
    createdBy: $aliceRef,
    name: 'Launch team',
));

// 2. add a member
Chatom::members()->add(new AddMember($channel->id, $bobRef, MemberRole::Member, $aliceRef));

// 3. send
$message = Chatom::messages()->send(SendMessage::text($channel->id, $aliceRef, 'Hello team 👋'))->message;

// 4. read history (newest first)
$history = Chatom::messages()->history(new MessageHistory($channel->id));

// 5. react + pin
Chatom::reactions()->add(new AddReaction($message->id, $bobRef, '👍'));
Chatom::pins()->pin(new PinMessage($message->id, $aliceRef));

// mark Bob caught up
Chatom::readState()->markRead(new MarkRead($channel->id, $bobRef));
```

## What's next

- [Configuration](/reference/configuration) — id strategy, drivers, tables, feature flags.
- [Spaces](/concepts/spaces) — embed several isolated chats in one app.
- [Pipelines](/advanced/pipelines) — the stages every operation passes through, and how to extend them.
- [REST API reference](/reference/rest-api) — every endpoint, request shape and the domain-exception → HTTP status mapping.
- [Realtime broadcasting](/packages/broadcasting/) — after-commit, space-aware fan-out over a swappable driver.

::: tip Error responses
Registered Chatom routes return `application/problem+json` errors with `type`, `title`, `status`, `detail`, `code`, and `instance`. Branch on `code` and the HTTP status (404 `channel_not_found`, 403 `not_a_member`, 422 `message_rejected`, 429 `rate_limit_exceeded`). Validation adds pointer-based `errors`. See the [REST wire contract](/reference/rest-wire) and [REST API reference](/reference/rest-api#error-contract).
:::
