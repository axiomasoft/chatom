---
title: Events wire contract
description: The frozen JSON contract of chatom's broadcast and webhook events — envelope shape, per-event field lists, versioning rules, and the invariants a wire consumer can rely on.
outline: [2, 3]
---

# Events wire contract

This page documents chatom's **wire format** — the JSON that actually crosses the network to a broadcast subscriber (frontend, mobile client) or a webhook endpoint (external system). It is the contract for consumers who never see PHP: what event-name strings exist, what each payload envelope looks like, how the format versions, and which invariants hold across every event.

::: tip Not the same page as Events & console commands
[Events & console commands](/reference/events-and-commands) documents the PHP side — how to listen to `Chatom\Events\*` domain events inside a Laravel app, and how the realtime/webhook bridges are wired up. This page documents the *result* of that wiring: the frozen shape of the data once it is serialized onto a wire. Read that page first if you are writing Laravel listeners; read this page if you are writing a frontend or external-service consumer of chatom's realtime/webhook feed.
:::

## Envelope

Every broadcast and webhook delivery shares one envelope. Consumers should treat the envelope fields and the `data` object as two separate namespaces — a new field can be added to either without colliding with the other.

| Field | Type | Meaning |
| --- | --- | --- |
| `event` | `string` | The registry key, e.g. `message.created`. Stable identity of the event — see [Event names](#event-names). |
| `event_id` | `string` | UUIDv7. The idempotency key for the delivery. The same id is reused across the broadcast and webhook channels for the same underlying fact, so a consumer subscribed to both can deduplicate. |
| `version` | `int` | Schema version of `data` for this event key. Bumped on every additive change (see [Versioning & compatibility](#versioning-compatibility)). |
| `occurred_at` | `string` | ISO-8601 timestamp of the underlying fact. |
| `space` | `string` | The space the event belongs to. Delivery topic is chosen by space; the event-name vocabulary itself is not parameterised by space. |
| `actor_id` | `string \| null` | The actor who caused the fact, or `null` when there isn't one. |
| `origin` | `string` | `human` or `machine` — see [Anti-loop origin flag](#anti-loop-origin-flag). |
| `data` | `object` | Event-specific fields. See the per-event tables below. |

::: warning All identifiers are strings on the wire
Every id in `data` (message id, channel id, user id, …) is serialized as a **string**, regardless of the server's configured id strategy (`uuid7` / `ulid` / `bigint`). A numeric id in JSON risks silent precision loss in JavaScript; chatom avoids that class of bug by never emitting a bare numeric id.
:::

## Event names

Names on the wire follow a `<entity>.<past-tense-transition>` shape (matching the vocabulary used by Discord's `MESSAGE_CREATE`-style events and Slack): `message.created`, `member.added`, `reaction.added`, and so on. A wire event name is a stable identifier a consumer subscribes to — it is not required to match the PHP event class name.

## Per-event payload (`data`)

Field lists below are the frozen `data` object for each wire key. Fields not listed here are not guaranteed and must not be relied on.

### Channels

| Wire event | `data` fields |
| --- | --- |
| `channel.created` | `channel_id: string` · `type: string` · `name: string \| null` · `created_by: string` · `member_count: int` |
| `channel.updated` | `channel_id: string` · `name: string \| null` · `description: string \| null` · `avatar_url: string \| null` · `frozen: bool` |
| `channel.archived` | `channel_id: string` · `archived_at: string \| null` |
| `channel.unarchived` | `channel_id: string` · `archived_at: string \| null` |

### Members

| Wire event | `data` fields |
| --- | --- |
| `member.added` | `channel_id: string` · `user_id: string` · `role: string` · `member_count: int` |
| `member.removed` | `channel_id: string` · `user_id: string` · `member_count: int` |
| `member.role_changed` | `channel_id: string` · `user_id: string` · `role: string` · `previous_role: string` |
| `message.read` | `channel_id: string` · `reader_id: string` · `last_read_message_id: string` · `unread_count: int` |

`message.read` announces that a participant's read cursor **advanced** to a message — it is not "message was read" for a specific message. See [Delivery receipt vs. read receipt](#delivery-receipt-vs-read-receipt).

### Messages

| Wire event | `data` fields |
| --- | --- |
| `message.created` | `message_id: string` · `channel_id: string` · `sender_id: string` · `type: string` · `body: string` · `client_message_id: string \| null` · `reply_to_id: string \| null` · `parent_id: string \| null` |
| `message.updated` | `message_id: string` · `channel_id: string` · `type: string` · `body: string` · `edited_at: string` |
| `message.deleted` | `message_id: string` · `channel_id: string` · `scope: string` · `reason_visible: bool` |

`client_message_id` is the reconciliation key for an optimistically-sent message echoing back — a consumer matches it against the message it sent, rather than matching by content. A moderation-visible deletion's private reason is never placed in `data`; `reason_visible` only tells the consumer whether to render a reason banner.

### Extensions

| Wire event | `data` fields |
| --- | --- |
| `extension.updated` | `message_id: string` · `channel_id: string` · `instance_id: string` · `type: string` · `version: int` · `state: object` · `idempotency_key: string \| null` |

`state` is the shared instance state (e.g. a poll tally) common to every viewer. Per-viewer state (e.g. "did *I* vote") is never in this envelope — it travels on a separate viewer-scoped delivery (`viewer.extension_state`, see [Server-side viewer projections](#server-side-viewer-projections)) so that the shared fact and a private projection of it are never conflated on one wire key.

### Pins

| Wire event | `data` fields |
| --- | --- |
| `message.pinned` | `channel_id: string` · `message_id: string` · `pinned_by: string` · `pinned_at: string` |
| `message.unpinned` | `channel_id: string` · `message_id: string` · `unpinned_by: string` |

### Presence (ephemeral)

| Wire event | `data` fields |
| --- | --- |
| `presence.changed` | `actor_id: string` · `online: bool` · `last_seen_at: string \| null` |
| `typing.started` | `channel_id: string` · `user_id: string` · `ttl_seconds: int` |
| `typing.stopped` | `channel_id: string` · `user_id: string` |

`ttl_seconds` on `typing.started` is part of the contract, not an implementation detail: it is the server's declared lifetime for the typing indicator, so a consumer's client-side timeout can be derived from the wire payload instead of a hardcoded guess.

### Reactions

| Wire event | `data` fields |
| --- | --- |
| `reaction.added` | `message_id: string` · `channel_id: string` · `emoji: string` · `user_id: string` · `summary: object` |
| `reaction.removed` | `message_id: string` · `channel_id: string` · `emoji: string` · `user_id: string` · `summary: object` |

`summary` is always the message's reaction summary **recomputed from the database** after commit — never a client-side increment/decrement of a previous value. Two concurrent reactions must never produce diverging counters on different clients.

## Server-side viewer projections

Two wire keys are not domain facts — they are viewer-scoped projections computed at delivery time and fanned out only to a single viewer's private channel, never broadcast to the whole topic and never sent to webhooks (a webhook endpoint has no "viewer"):

| Wire event | `data` fields | Delivered to |
| --- | --- | --- |
| `viewer.read` | everything in `message.read`, plus the reader's freshly-computed `unread_count` | the reader's private channel |
| `viewer.extension_state` | the viewer's own per-viewer projection of an extension instance (e.g. a poll's `voted`) | the actor's private channel |

## Versioning & compatibility

- `data` changes **additively only**. A consumer must ignore fields and event keys it does not recognize; the server must never remove or rename an already-published field.
- Every additive change to a `data` shape bumps that event's `version` in the envelope, giving consumers feature-detection without diffing shapes.
- A breaking change to an existing key is never expressed as a version bump on that key — it ships as a **new wire key**, with both keys emitted in parallel for a deprecation window while the old one is marked deprecated.

| Change | Classification |
| --- | --- |
| New field added to `data` | Additive — `version` +1 |
| New event key added | Additive |
| New value added to a closed enum field (`origin`, `scope`) | **Breaking** — an exhaustive `match` on the consumer side fails at runtime |
| Field in `data` renamed or removed | **Breaking** |
| Event key renamed | **Breaking** |
| Field type changed (e.g. `member_count` `int` → `string`) | **Breaking** |
| Topic's recipient set narrowed | **Breaking** |
| A previously-delivered event stops being delivered after commit (see below) | **Breaking** |
| Event or key removed entirely | **Breaking** |

## Invariants a wire consumer can rely on

- **Post-commit delivery.** Every event is dispatched only after its underlying database transaction has committed. A consumer never observes a fact for a row that was subsequently rolled back.
- **Recomputed counters, not increments.** Any counter or summary in a payload (`unread_count`, `member_count`, `reaction.*`'s `summary`) is read back from the database when the payload is assembled — never advanced by a fixed delta on the sending side. Concurrent transitions converge on the same number.
- **Topic is a routing boundary, not an authorization boundary.** Subscribing to a topic does not itself grant read access — the fields present in `data` are always a subset of what the same actor is authorized to read via the REST API for the same resource; access is re-checked on every REST read regardless of what the wire has already delivered.
- **Webhook idempotency via the outbox.** The outbox row staged for a webhook delivery is written in the same transaction as the domain row and carries the same `event_id` as the corresponding broadcast envelope, so a consumer that receives an event on both channels can dedupe by `event_id`.
- **`message.created` reconciliation.** `client_message_id` is the only field designed for matching an echoed broadcast back to a locally-sent, not-yet-confirmed message — never match by message content.

## Anti-loop origin flag

The envelope's `origin` field is `human` or `machine`, computed server-side from the acting sender (an actor implementing the agent contract is `machine`; everything else is `human`). It is never accepted from a client and never part of a REST request body — a client cannot forge it.

A consumer building an automated responder (e.g. an AI reply bot) that reacts to `message.created` must gate on all three of:

1. `origin = human` — a reply carrying `origin = machine` must not re-trigger the same automation.
2. `type` in `data` is not a service type (`system`, `error`, `deleted`).
3. The wire key is `message.created` specifically — not `message.updated` or a viewer projection.

Skipping any one of these three checks in a consumer that auto-replies risks an infinite agent-to-agent loop.

## Delivery receipt vs. read receipt

These are two different facts on the wire and must not be conflated:

| | Read receipt | Delivery receipt |
| --- | --- | --- |
| Asserts | a participant's read cursor advanced to message X | the server delivered a message to a recipient/device |
| Wire event | `message.read` / `viewer.read` | reserved key `message.delivered` — **not emitted** |
| Loss tolerance | never — the cursor is monotonic | best-effort by design, once it exists |

`message.delivered` is a **reserved name only** — it does not exist in the current registry and carries no delivery guarantee today. Its future introduction would be an additive (new-key) change, not a modification of an existing one. A wire consumer must not assume delivery receipts exist.

## See also

- [Events & console commands](/reference/events-and-commands) — the PHP side: domain event classes, listener registration, the webhook enum from the Laravel perspective, and console commands.
- [REST wire contract](/reference/rest-wire) — the equivalent frozen contract for the REST response shapes.
- [Public API surface](/reference/public-surface) — what counts as chatom's public contract overall.
- [SemVer policy](/reference/semver-policy) — how changes to this wire contract are classified against SemVer.
- [Realtime broadcasting](/realtime/broadcasting) — how these payloads are produced and transported.
- [REST API reference](/reference/rest-api) — the HTTP surface backing the same resources.
