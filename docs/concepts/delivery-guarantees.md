---
title: Delivery guarantees
description: What chatom guarantees for stored data, for webhooks and for realtime broadcasts, and what a client does to recover from a missed event.
---

# Delivery guarantees

<!-- source: packages/core/src/Operations/Internal/Pipeline/OperationRunner.php, packages/core/src/Outbox/Internal/OutboxRelay.php, packages/core/src/Outbox/OutboxWriter.php, packages/core/src/Outbox/Contracts/OutboxConsumer.php, packages/core/src/Broadcasting/Internal/Services/RealtimePublisher.php, packages/core/config/chatom.php -->

chatom gives different guarantees to different consumers of a write. Knowing which one you rely on tells you what to build around it.

| Consumer | Guarantee | Recovery |
| --- | --- | --- |
| The database, local projections and dirty marks | A write and its local rows commit atomically, or not at all. | A failed run leaves nothing; retry with the same client key. The rerank worker reads the saved dirty mark. |
| Configured broadcast | At least once. The immutable envelope and delivery row commit with the mutation. | `chatom:relay` retries. Deduplicate by event id and reconcile revision. No configured destination means no delivery. |
| Configured new-message push | At least once for one `core.push.fanout` parent. | Relay expands bounded pages and rechecks membership, notifications, visibility and offline state at delivery. `legacy_after_commit` is migration-only and has no recovery. |
| Configured durable agents, external search and enabled audit | At least once local intent. | Relay retries the stable id. A cross-database audit or search row is eventual, not an atomic write into the other database. |
| Webhook receivers | At least once, on the webhooks ledger only. | Deduplicate by event id; redrive dead attempts. Core does not copy these rows. |
| Presence, typing, host listeners, telemetry | Best effort. | TTL or a current read. A lost hint is not replayed. A required host effect must be registered as a durable handler. |

## Writes are atomic

Inside the operation transaction, the message, the rows contributed by plugins and the **outbox intents** are written together. If any stage fails, none of it is stored. Events and broadcasts are never emitted for a write that did not commit, because they run only after the outermost commit. See [Operations and idempotency](/concepts/operations-and-idempotency).

## Webhooks: at least once

When `axiomasoft/chatom-webhooks` is installed, `WebhookFanout` inserts `webhook_deliveries` inside the same space transaction as the outbox event. The after-commit callback only queues those stored ids. A later consumer failure rolls the webhook rows back with the event. `chatom:webhooks:retry` re-dispatches due rows, including expired leases. Core delivery handlers do not write a second row for a webhook destination, and the core relay does not transport that ledger.

The result is **at-least-once** delivery. A receiver can see the same event more than once and must deduplicate on the envelope id. Ordering across events is not promised. Without the webhooks package, core records no delivery work and stages the events as settled outbox rows. Operate the relay as described in [Run workers](/guides/run-workers) and [Webhooks and the outbox](/packages/webhooks/outbox-and-relay).

## Realtime: durable intent, at-least-once transport

When a broadcast destination is configured, Record stores the immutable envelope and a `core.broadcast` delivery row in the same transaction as the mutation. The after-commit publish stages only wake `chatom:relay`. A broker outage or a lost wake does not undo the write and does not drop the row: the relay retries it. Clients deduplicate by event id and reconcile revision. The `null` driver configures no destination, so it creates no obligation and never fails the domain write. Historical outbox hints are not reconstructed as deliveries. Presence and typing stay outside this path.

To make a gap harmless, clients keep a position per channel and treat a skip as a signal to refetch. The SDK marks a channel as gapped when it receives a position that skips ahead, and `GET /channels/{channel}/recovery` returns a bounded authoritative snapshot to replace the local state with. See [Retry and reconnect](/guides/retry-and-reconnect).

### Partial payloads

Hosted brokers reject large frames, so the publisher measures every envelope against `chatom.broadcasting.max_payload_bytes` (default `8192`). When a `message.created` or `message.updated` envelope is too large, it drops the optional `content`, then `body`, and sets `partial: true`. Identifying fields are never dropped. A client that sees `partial: true`, or no document, completes the message with one read of `GET /messages/{message}`. Details: [Broadcasting](/packages/core/broadcasting#payload-budget-and-partial-delivery).

## Outbox consumers

An outbox consumer (`Chatom\Outbox\Contracts\OutboxConsumer`) records durable work for an event inside the space transaction; the side effects run after commit.

- `consume()` runs inside the transaction of the space that holds the event, on the connection of the `Space` it is handed.
- It may write rows of its own tables on that connection and nothing else. No network call, no queue push, no file system access and no other connection: the transaction can still roll back, and a retry runs `consume()` again.
- Work that must leave the database (a queue job, a broadcast) is represented by the rows the consumer wrote, and is started from `SpaceTransactions::afterCommit()`.
- Return `true` when durable work was recorded for the event; the event is then `fanned`. Return `false` when the event is not for this consumer.

## After-commit stages

Work that must not be lost is done in the transaction of the operation (the Project and Record phases, `Effects::Db`) or by an outbox consumer that returns true only after a durable row exists. A first-party stage in the AfterCommit phase is a wake or an explicit best-effort exception: a failure there is reported and the committed write stays. Every such stage is listed in `tests/Arch/after-commit-allowlist.php`. The owner, guarantee, durable producer, recovery, dedup and privacy of each effect, including consumers, handlers, observers and hooks, are checked in `tests/Fixtures/Architecture/effects.json`. A reason string alone is not recovery. Push continuation, the schema and rollout fence, and notification-preference timing are part of the push row there and in [Upgrading](/upgrade#durable-offline-push).

## Silent messages

A message sent with `silent: true` is stored but not broadcast and does not bump unread counters.

## Choosing a channel

- Updating a UI for the person who is looking at it: realtime, with recovery on gaps.
- Updating another system: webhooks, with idempotent handling.
- Neither is a substitute for reading the database when exact state matters.

The two transports are compared side by side in [Realtime vs webhooks](/concepts/realtime-vs-webhooks).
