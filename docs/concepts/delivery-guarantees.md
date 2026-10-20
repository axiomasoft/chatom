---
title: Delivery guarantees
description: What chatom guarantees for stored data, for webhooks and for realtime broadcasts, and what a client does to recover from a missed event.
---

# Delivery guarantees

<!-- source: packages/core/src/Operations/Internal/Pipeline/OperationRunner.php, packages/core/src/Outbox/Internal/OutboxRelay.php, packages/core/src/Outbox/OutboxWriter.php, packages/core/src/Outbox/Contracts/OutboxConsumer.php, packages/core/src/Broadcasting/Internal/Services/RealtimePublisher.php, packages/core/config/chatom.php -->

chatom gives different guarantees to different consumers of a write. Knowing which one you rely on tells you what to build around it.

| Consumer | Guarantee | Recovery |
| --- | --- | --- |
| The database | A write and its outbox intent commit atomically, or not at all. | A failed run leaves nothing; retry with the same client key. |
| Webhook receivers | At least once. | Deduplicate by event id; redrive dead attempts. |
| Realtime clients | Best effort, after commit. | Read the authoritative state again. |

## Writes are atomic

Inside the operation transaction, the message, the rows contributed by plugins and the **outbox intents** are written together. If any stage fails, none of it is stored. Events and broadcasts are never emitted for a write that did not commit, because they run only after the outermost commit. See [Operations and idempotency](/concepts/operations-and-idempotency).

## Webhooks: at least once

When `axiomasoft/chatom-webhooks` is installed, the committed outbox intent is fanned out into delivery rows for the matching endpoints, and queue jobs deliver them. A process that stops between commit and fan-out leaves the intent open; `chatom:relay` finishes it on a later run, and `chatom:webhooks:retry` re-dispatches retries that are due, including expired leases.

The result is **at-least-once** delivery. A receiver can see the same event more than once and must deduplicate on the envelope id. Ordering across events is not promised. Without the webhooks package, core records no delivery work and stages the events as settled outbox rows. Operate the relay as described in [Run workers](/guides/run-workers) and [Webhooks and the outbox](/packages/webhooks/outbox-and-relay).

## Realtime: best effort

The broadcasting adapter in `axiomasoft/chatom` publishes in the after-commit phase. The write is already durable at that point, so a publish that fails — a broker outage, a worker that stops before the job runs — does not undo it and is not replayed by chatom. A client can therefore miss an event. This is a design choice: the database is the source of truth and the broadcast is a hint.

To make a miss harmless, clients keep a position per channel and treat a gap as a signal to refetch. The SDK marks a channel as gapped when it receives a position that skips ahead, and `GET /channels/{channel}/recovery` returns a bounded authoritative snapshot to replace the local state with. See [Retry and reconnect](/guides/retry-and-reconnect).

### Partial payloads

Hosted brokers reject large frames, so the publisher measures every envelope against `chatom.broadcasting.max_payload_bytes` (default `8192`). When a `message.created` or `message.updated` envelope is too large, it drops the optional `content`, then `body`, and sets `partial: true`. Identifying fields are never dropped. A client that sees `partial: true`, or no document, completes the message with one read of `GET /messages/{message}`. Details: [Broadcasting](/packages/core/broadcasting#payload-budget-and-partial-delivery).

## Outbox consumers

An outbox consumer (`Chatom\Outbox\Contracts\OutboxConsumer`) records durable work for an event inside the space transaction; the side effects run after commit.

- `consume()` runs inside the transaction of the space that holds the event, on the connection of the `Space` it is handed.
- It may write rows of its own tables on that connection and nothing else. No network call, no queue push, no file system access and no other connection: the transaction can still roll back, and a retry runs `consume()` again.
- Work that must leave the database (a queue job, a broadcast) is represented by the rows the consumer wrote, and is started from `SpaceTransactions::afterCommit()`.
- Return `true` when durable work was recorded for the event; the event is then `fanned`. Return `false` when the event is not for this consumer.

## After-commit stages

Work that must not be lost is done in the transaction of the operation (the Project and Record phases, `Effects::Db`) or by an outbox consumer. A first-party stage in the AfterCommit phase is best effort: a failure there is reported and the committed write stays. Every such stage is listed in `tests/Arch/after-commit-allowlist.php` with the reason it runs after commit and the way the state is restored when it fails; a new one needs a row there.

## Silent messages

A message sent with `silent: true` is stored but not broadcast and does not bump unread counters.

## Choosing a channel

- Updating a UI for the person who is looking at it: realtime, with recovery on gaps.
- Updating another system: webhooks, with idempotent handling.
- Neither is a substitute for reading the database when exact state matters.

The two transports are compared side by side in [Realtime vs webhooks](/concepts/realtime-vs-webhooks).
