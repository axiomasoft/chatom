---
title: Reactions, pins and mentions
description: Emoji reactions with a stored summary, message pins and mentions, through the PHP API and REST.
---

# Reactions, pins and mentions

<!-- source: packages/core/src/Reactions/Contracts/Reactions.php, packages/core/src/Pins/Contracts/Pins.php, packages/core/src/Mentions/Contracts/Mentions.php, packages/core/src/Documents/Data/MessageDocument.php, packages/core/routes/api.php -->

Three message-level features share one rule: **a write is idempotent, and its event fires only on a real change.**
Adding a reaction you already have, pinning a message twice or unpinning a message without a pin all
succeed, but no second `ReactionAdded`, `MessagePinned` or `MessageUnpinned` fires. Clients can retry, and
broadcast and webhook consumers see one event per change.

| Feature | PHP | REST |
| --- | --- | --- |
| Reactions | `Chatom::reactions()`: `add`, `remove`, `summary` | `POST`/`DELETE messages/{message}/reactions` |
| Pins | `Chatom::pins()`: `pin`, `unpin`, `list` | `POST`/`DELETE messages/{message}/pin`, `GET channels/{channel}/pins` |
| Mentions | `Chatom::mentions()`: `list` | `GET mentions` |

REST routes sit under the route prefix (`api/v1/chatom` by default) and need an acting actor; without one the
answer is `401`.

## Reactions

A reaction is unique per message, actor and emoji. Every add and remove refreshes the stored `reaction_summary`
of the message in the same transaction, so list views never aggregate rows.

Reacting needs the channel type's `reactions` flag and the role's `add_reaction` grant. Otherwise the call fails
with `ReactionNotAllowedException` (`403 reaction_not_allowed`). The `support` preset has reactions off.

```php
use Chatom\Facades\Chatom;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\RemoveReaction;
use Chatom\Reactions\Data\ReactionSummary;

Chatom::reactions()->add(new AddReaction($messageId, $actorRef, '👍'));
Chatom::reactions()->remove(new RemoveReaction($messageId, $actorRef, '👍'));

// list<ReactionView>: emoji, count, reactedByViewer
$summary = Chatom::reactions()->summary(new ReactionSummary($messageId, viewer: $actorRef));
```

Over REST, both calls take `{ "emoji": "👍" }` (at most 64 characters). `POST` answers `201` with the reaction,
also when it already existed:

```json
{
  "data": {
    "id": "01a12263-da3d-70d9-a13c-ad918d376a0d",
    "message_id": "01a12263-da1f-7185-aac8-28cb46e783a8",
    "reactor": { "type": "user", "id": "1" },
    "emoji": "👍",
    "created_at": "2026-10-09T20:38:51+00:00"
  }
}
```

`DELETE` answers `204`. Events: `ReactionAdded` and `ReactionRemoved`, each with the space, channel, message,
actor and emoji.

## Pins

A pin is unique per channel and message. Pinning needs the `pin_message` grant. Over REST a non-member gets
`404 message_not_found` or `404 channel_not_found`; a member without the grant gets `403 action_not_allowed`.
`Chatom::pins()` still throws `NotAMemberException` for a non-member. Listing pins only needs access to the
channel.

```php
use Chatom\Pins\Data\ListPins;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\UnpinMessage;

$pin = Chatom::pins()->pin(new PinMessage($messageId, $actorRef));   // PinView
Chatom::pins()->unpin(new UnpinMessage($messageId, $actorRef));

$page = Chatom::pins()->list(new ListPins($channelId, limit: 20));    // newest first
```

Over REST, `POST messages/{message}/pin` answers `201`, `DELETE` answers `204`, and `GET channels/{channel}/pins`
returns a cursor page whose items also embed the pinned `message`:

```json
{
  "data": {
    "id": "01a12263-ba72-702d-9ddc-844a04b40e9c",
    "channel_id": "01a12263-b9ea-73b5-a4ed-29e628d6a709",
    "message_id": "01a12263-ba36-73d3-8f43-f6611d29ee4e",
    "pinned_by": { "type": "user", "id": "1" },
    "pinned_at": "2026-10-09T20:38:43+00:00"
  }
}
```

Events: `MessagePinned` (the space and the `PinView`) and `MessageUnpinned` (space, channel, message, actor).

## Mentions

A mention is a `mention` node in the message [document](/concepts/documents-and-nodes). There is no separate
call: when a message is sent, the `core.parse-mentions` stage collects the actor (`attrs.actorType` and `attrs.actorId`) of every `mention` node,
and `core.persist-mentions` writes one row per mentioned actor in the same transaction as the message. Each
mentioned actor reads them from their own mention list.

```php
use Chatom\Documents\Data\MessageDocument;
use Chatom\Facades\Chatom;
use Chatom\Messages\Data\SendMessage;

$content = MessageDocument::fromArray([
    'type' => 'doc',
    'content' => [[
        'type' => 'paragraph',
        'content' => [
            ['type' => 'text', 'text' => 'Please check, '],
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => (string) $editor->getKey(), 'label' => 'editor']],
        ],
    ]],
]);

Chatom::messages()->send(new SendMessage(channel: $channel->id, sender: $adminRef, content: $content));
```

Rules:

- Plain text such as `@42` or `@editor` is **not** parsed. Your editor turns a picked person into a `mention` node.
- A mention names an actor by `actorType` and `actorId` (an `ActorRef`): the same id of two actor types is two mentions. Rows are recorded for `user` actors; a mention of another type (a bot) still triggers an agent through `MentionTrigger`.
- A node stored with `userId` alone (before `actorType`/`actorId`) is read as a mention of a `user`, whatever default type a host configures, and is never rewritten. A client passes the same `ActorRef` to its mention callback (`(actor: ActorRef) => void`).
- Rows are unique per message and actor, so an idempotent resend does not duplicate them.

### Reading mentions

Each actor reads only their own mentions, newest first. Scoping to the actor is the authorization; there is no
grant.

```php
use Chatom\Mentions\Data\ListMentions;

$page = Chatom::mentions()->list(new ListMentions($editorRef, limit: 20));
```

Over REST, `GET /mentions` (route `chatom.mentions.index`) returns the acting actor's mentions, cursor-paginated.
Each item carries `id`, `message_id`, the `message` and `created_at`. There is no `POST /mentions`.

---

## At a glance

| | Reactions | Pins | Mentions |
| --- | --- | --- | --- |
| **Grant** | `add_reaction` and the `reactions` flag | `pin_message` | none (own list) |
| **Unique per** | message, actor, emoji | channel, message | message, actor |
| **Created how** | `add()` / `POST .../reactions` | `pin()` / `POST .../pin` | `mention` node in a sent message |
| **Event on create** | `ReactionAdded` | `MessagePinned` | none |
| **Event on delete** | `ReactionRemoved` | `MessageUnpinned` | — |
| **Read** | `reaction_summary` on the message | `GET .../pins` | `GET /mentions` |

## See also

- [Members, roles and grants](/concepts/members-and-grants) — where `add_reaction` and `pin_message` come from.
- [Documents and nodes](/concepts/documents-and-nodes) — the `mention` node.
- [REST API reference](/reference/rest-api) — routes and error codes.
- [Events and commands](/reference/events-and-commands) — every domain event and its payload.
