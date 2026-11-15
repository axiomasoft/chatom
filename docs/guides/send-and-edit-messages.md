---
title: Send and edit messages
description: Send, edit and delete a message with the PHP facade and the REST API, including client keys and revisions.
---

# Send and edit messages

<!-- source: packages/core/src/Messages/Contracts/Messages.php, packages/core/src/Messages/Data/SendMessage.php, packages/core/src/Messages/Data/EditMessage.php, packages/core/src/Messages/Data/DeleteMessage.php, packages/core/src/Messages/Internal/Http/Controllers/MessageController.php -->

This page is the task list for the three message writes. The first message is in the [quick start](/getting-started/quick-start); the model is in [Channels and messages](/concepts/channels-and-messages).

## Send

::: code-group

```php [PHP]
use Chatom\Facades\Chatom;
use Chatom\Messages\Data\SendMessage;

$result = Chatom::messages()->send(SendMessage::text(
    channel: $channel->id,
    sender: $aliceRef,
    body: 'Deploy is green.',
));

$message = $result->message;
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "body": "Deploy is green.", "client_message_id": "c-1001" }'
```

:::

To send a structured document, a reply or extra data, build `SendMessage` directly with a `MessageDocument` as `content`, `replyTo`, `extraData` and `silent`. See [Documents and nodes](/concepts/documents-and-nodes).

Pass a `clientMessageId` (`client_message_id` over REST) on every send you may retry. The same key with the same content returns the committed message instead of storing a second one; the same key with different content is rejected as a conflict. Use one key per user intent. See [Operations and idempotency](/concepts/operations-and-idempotency).

## Edit

An edit needs the revision you last saw. A write against a stale revision is refused, so two editors cannot silently overwrite each other.

::: code-group

```php [PHP]
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;

$edited = Chatom::messages()->edit(new EditMessage(
    message: MessageId::from($messageId),
    actor: $aliceRef,
    content: MessageDocument::fromPlainText('Deploy is green (v2).'),
    expectedRevision: $message->revision,
));
```

```bash [REST]
curl -X PATCH https://app.test/api/v1/chatom/messages/{message} \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "body": "Deploy is green (v2).", "revision": 1 }'
```

:::

The returned message has `edited_at` set and a higher `revision`. On a stale revision, refetch with `GET /messages/{message}`, show the user the current text and retry with its revision.

Editing is allowed for the author when the channel type grants `edit_own_message`.

## Delete

Deletion is a soft delete that leaves a content-free tombstone. `DeleteScope::SelfOnly` hides it for the actor, `DeleteScope::Everyone` for all members. Deleting your own message needs `delete_own_message`; deleting someone else's needs `delete_any_message`.

::: code-group

```php [PHP]
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Enums\DeleteScope;

Chatom::messages()->delete(new DeleteMessage(
    message: MessageId::from($messageId),
    actor: $aliceRef,
    scope: DeleteScope::Everyone,
    expectedRevision: $message->revision,
));
```

```bash [REST]
curl -X DELETE 'https://app.test/api/v1/chatom/messages/{message}?scope=everyone&revision=1' \
  -H 'Authorization: Bearer <token>'
```

:::

## Errors you should handle

| Situation | REST | Meaning |
| --- | --- | --- |
| Not a member of the channel | `404 channel_not_found` | Same body as a missing channel. Show it as unavailable. |
| Role lacks the grant | `403 action_not_allowed` | Hide or disable the action. |
| Message not found | `404 message_not_found` | It was purged or never existed. |
| Stale revision | `412 stale_revision` | Refetch and retry. |
| Content rejected | `422 message_rejected` | Read `detail`; the content or a limit is invalid. |
| Bad reply or thread reference | `422 message_rejected`, reason `reply_to_invalid` or `parent_invalid` | `reply_to_id` or `parent_id` is not a message of this channel. |
| Rate limit | `429 rate_limit_exceeded` | Back off. |

The complete mapping is in the [REST API reference](/reference/rest-api#exception-status-table).
