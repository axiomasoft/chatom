---
title: Realtime vs webhooks
description: How the two outbound event channels of chatom differ in audience, authentication, payload, delivery and ordering, and which one to use.
---

# Realtime vs webhooks

<!-- source: packages/core/src/Broadcasting/Internal/Services/RealtimePublisher.php, packages/core/src/Broadcasting/Internal/Services/PayloadBudget.php, packages/core/config/chatom.php, packages/core/src/Outbox/Internal/OutboxRelay.php, packages/core/js/core/client.ts -->

chatom tells the outside world about a committed write in two ways. They solve different problems, and a product usually needs only one of them for a given consumer.

|  | Realtime broadcasts | Webhooks |
| --- | --- | --- |
| Package | `axiomasoft/chatom` (core adapter) | `axiomasoft/chatom-webhooks` |
| Audience | Connected end users: browsers and apps. | Your own or third-party servers. |
| Transport | Your broadcasting stack (Reverb, Pusher, Ably, soketi, Redis) on logical channel names. | HTTPS `POST` to an endpoint you register. |
| Authentication | You authorize the private and presence channels in `routes/channels.php`. | A Standard Webhooks signature over the raw body, with a rotating secret. |
| Payload | A hybrid: identifying fields, plus the viewer-independent document `content` when it fits `max_payload_bytes`; `partial: true` when it does not. | Thin: the envelope and the event's identifying fields. Never the viewer state. |
| Viewer state | Separate viewer-scoped events go to the private user channel. | Never included. |
| Delivery | At least once when a destination is configured: the delivery row commits with the mutation, and transport runs after. No destination means no obligation. | At least once, on the webhooks ledger only. |
| Retry | The relay retries the stored row. The client still refetches on a gap and deduplicates by event id. | Automatic retries; dead attempts wait for an operator redrive. |
| Ordering | Per channel, with a position the client uses to detect gaps. | Not guaranteed across events. |
| Failure of the consumer | The client misses the event and recovers by reading. | The attempt is retried; the endpoint must be idempotent. |

Both are staged from the same operation, before commit, and neither can announce a write that rolled back. Transport runs after commit. Webhooks do not share the core delivery ledger. The guarantees behind the table are explained in [Delivery guarantees](/concepts/delivery-guarantees).

## Payloads and hydration

A webhook is a **fact**, not a document. It carries enough to identify what happened — the event id, the type, the ids involved — and the receiver reads the current state itself with `GET /messages/{message}` using its own credentials. That keeps secrets and per-viewer data out of third-party logs.

A broadcast optimizes for the opposite: a connected client should show a new message without an extra request. Where the viewer-independent document fits under `chatom.broadcasting.max_payload_bytes`, it travels with the event. When it does not, the publisher drops `content`, then `body`, and marks the event `partial: true`.

The client treats a missing or partial document as a prompt to hydrate:

```ts
const message = await client.messages.get(messageId);
```

The SDK does this for you. It also hydrates documents that contain extension nodes, because their renderers may need companion data that channel events omit. Concurrent events for one message share a single read, a `404` removes the placeholder, and a disconnect cancels pending reads. See [Broadcasting](/packages/core/broadcasting#payload-budget-and-partial-delivery).

## Which to use

| You want to | Use |
| --- | --- |
| Update a chat UI as messages arrive | Realtime, plus gap recovery in the client. |
| Mirror messages into a search index, CRM or data warehouse | Webhooks, with idempotent handling by event id. |
| Trigger a bot or an automation | An in-process [agent](/advanced/agents) when it runs inside the app; webhooks when it runs outside. |
| Send a push or email to offline members | The notification stages of the core pipeline, not a webhook. |
| Know exact state at a moment in time | Read the REST API; neither channel is a snapshot. |

You can run both. They do not share state, and disabling one does not affect the other.

## Related

- [Retry and reconnect](/guides/retry-and-reconnect) — client recovery after a gap.
- [Webhooks and the outbox](/packages/webhooks/outbox-and-relay)
- [Event wire contract](/reference/events-wire)
