---
title: Operations and idempotency
description: How every chatom write runs as an operation through a compiled pipeline, and how client keys make a retried write safe.
---

# Operations and idempotency

<!-- source: packages/core/src/Operations/Internal/Pipeline/OperationRunner.php, packages/core/src/Operations/Contracts/Operations.php, packages/core/src/Operations/Contracts/ReceiptPolicy.php, packages/core/src/Operations/Enums/ReceiptCode.php, packages/core/src/Messages/Internal/Services/MessageService.php -->

Every write in chatom — sending a message, adding a member, archiving a channel, a plugin's own command — is an **operation**. An operation has an id such as `message.send` or `channel.archive`, and it runs through one compiled pipeline. The PHP facade and the REST controllers are thin adapters over the same runner, so a write behaves the same from either entry point.

## One run, three zones

```text
Prepare → Authorize → Validate          no transaction; a failure writes nothing
[transaction] Lock → Reauthorize → Persist → Project → Record
AfterCommit                             after the outermost commit
```

| Zone | What happens | If it fails |
| --- | --- | --- |
| Before the transaction | The command is resolved, the actor is authorized and the input is validated. | The caller gets the error. Nothing was written. |
| Transaction | Locks are taken, authorization is repeated against locked state, then the row, contributed rows and outbox intents are written together. | Everything rolls back as one. |
| After commit | Domain events, broadcasts, push and other side effects. | The failure is reported; later stages still run. The write stays committed. |

Authorization runs twice on purpose: once cheaply before locking, and again under the lock so a role change that lands between the two cannot be missed. Project and Record are skipped when Persist reports the operation as unchanged, and after-commit stages are skipped for an unchanged or replayed run, so a repeated call has no second side effect.

The phases and the stages in each one are listed in [Operation pipelines](/advanced/pipelines). Inspect the compiled graph of your installation with:

```sh
php artisan chatom:pipelines message.send
```

## Plugin operations

A plugin registers its own operations and runs them through the same runner with `Chatom\Operations\Contracts\Operations::run($operation, $space, $actor, $command)`. A plugin operation gets the same transaction, the same authorization phases and the same outbox. See [Writing a plugin](/advanced/plugins#plugin-operations).

## Idempotency with client keys

Networks drop responses. A client that sends the same write twice must not create two messages. Two mechanisms cooperate:

- A **client key** on the command. For `message.send` it is `client_message_id`; a plugin operation chooses its own key.
- A **receipt**, stored in the space transaction, that remembers the committed result under that key.

| Attempt | Result |
| --- | --- |
| First send with a key | The write commits and a receipt is recorded with it (`created`). |
| Same key, same intent | The committed result is returned and no side effect repeats (`replayed`). |
| Same key, different intent | Rejected as a conflict (`fingerprint_mismatch`); nothing is written. |
| Same key from another actor | A different receipt: the key is scoped to the space, actor, operation and target. |
| First attempt rolled back | The receipt records the rollback and the same intent may be retried (`rolled_back`). |

The **intent** is the normalized command content, hashed in a versioned canonical form. A retry whose hash was produced by a different fingerprint version conflicts as `fingerprint_version`. Receipts have no expiry.

A replay is not a blind echo. It re-checks that the actor is still a member before it returns anything, and it returns a deleted message as a frame without content. The details for messages are in [Channels and messages](/concepts/channels-and-messages#client-message-id-idempotency).

### Which keys a plugin can offer

A plugin whose command may carry a client key implements `Chatom\Operations\Contracts\ReceiptPolicy`: `intent()` returns the key and the intent (a `Chatom\Operations\Data\ReceiptRequest`, or null when the command has no key), `completion()` names the resource the run produced, and `replay()` puts the earlier facts back on the context. Core stores the receipt; the plugin only describes it.

## Choosing a key on the client

Generate one key per user intent, not per HTTP attempt, and reuse it on every retry of that intent. The TypeScript client does this for optimistic sends: the message keeps its client id while it is retried. See [Retry and reconnect](/how-to/retry-and-reconnect).

## Related

- [Delivery guarantees](/concepts/delivery-guarantees) — what happens to the events of a committed operation.
- [Operation pipelines](/advanced/pipelines)
