---
title: Events wire contract
description: CloudEvents envelopes, typed actors, delivery audiences and the generated event catalog.
outline: [2, 3]
---

# Events wire contract

Realtime broadcasts and webhook bodies use CloudEvents 1.0 structured JSON. The [generated AsyncAPI contract](./contracts/asyncapi.json) is the authoritative catalog of event types, payload schemas, audiences and webhook operations. PHP domain events are documented separately in [Events & console commands](/reference/events-and-commands).

## Envelope

| Attribute | Type | Meaning |
| --- | --- | --- |
| `specversion` | string | Always `1.0`. |
| `id` | string | Opaque event identity. A shared fact retains its identity across realtime, webhooks, retries and redrive. |
| `source` | string | `chatom://<app-id>/spaces/<encoded-space>`; configure a stable `chatom.wire.app_id`. |
| `type` | string | `chatom.<wire-key>` for v1; later major representations use `.v<N>`. |
| `time` | string | UTC RFC 3339 timestamp with millisecond precision. |
| `datacontenttype` | string | Always `application/json`. |
| `dataschema` | string | `urn:chatom:event:<type>:<major>`; identifies the data schema, independently of resource revision. |
| `subject` | string, optional | `channels/<id>` for channel-scoped publications. |
| `chatomspace` | string | Originating space. |
| `chatomactor` | string, optional | Acting identity in `type:id` form; omitted when no actor exists. |
| `chatomorigin` | string | Server-derived `human`, `agent` or `system`. |
| `chatomrevision` | integer, optional | Actual resource revision, when the producer has one. |
| `chatomposition` | integer, optional | Channel ordering position, when the producer has one. |
| `data` | object | Event-specific fields from the owned schema. |

For example, a message-created fact has a thin message projection in `data`:

```json
{
  "specversion": "1.0",
  "id": "message-created-example",
  "source": "chatom://support/spaces/default",
  "type": "chatom.message.created",
  "time": "2026-10-04T12:00:00.000Z",
  "datacontenttype": "application/json",
  "dataschema": "urn:chatom:event:chatom.message.created:1",
  "subject": "channels/c1",
  "chatomspace": "default",
  "chatomactor": "user:42",
  "chatomorigin": "human",
  "chatomrevision": 1,
  "chatomposition": 8,
  "data": {
    "id": "m1",
    "channel_id": "c1",
    "sender": { "type": "user", "id": "42" },
    "type": "regular",
    "body": "hello",
    "client_message_id": "optimistic-1"
  }
}
```

### Message delivery: `content` and `partial`

`message.created` and `message.updated` may also carry two optional fields, both additive:

- `content`: the canonical message document (the same JSON as the REST `content` field). It is viewer-independent: `viewer_state`, resolved node projections and other per-viewer data never appear in a channel broadcast.
- `partial`: `true` when the publisher dropped `content`, and then `body`, to stay under its [byte budget](/packages/core/broadcasting#payload-budget-and-partial-delivery). Required fields are never dropped.

A consumer renders `content` when present. When `partial` is `true`, or an event carries no document, it reads the full message with `GET /messages/{message}` (operation `chatom.messages.show`), which returns the same resource and `viewer_state` as a history element. Documents containing extension nodes also need a read for companion resources and viewer projection, even when `content` fits the budget. Coalesce reads per message id, keep the highest revision an event announced, discard an answer older than the stored revision, and do not resurrect a message deleted while the read was in flight. Webhook payloads are unchanged: they stay thin, and receivers use the same `GET`.

Event IDs are not guaranteed to be UUIDs. All entity and actor identifiers are strings, including with the bigint ID strategy. A node's `data.version` is its schema version; it does not imply `chatomrevision`.

## Actors and origin

Actor roles in event data use the shared `ActorRef` shape `{type, id}`. Roles include `sender`, `reactor`, `member`, `reader`, `actor`, `created_by` and `pinned_by`; the event's schema determines which is present. `type` identifies a registered provider, not an actor category. Both `user:1` and `bot:1` can exist independently.

The server computes `chatomorigin` from the acting actor through `ActorDirectory::kindOf()`. With no actor, origin is `system` and `chatomactor` is absent. Clients do not supply origin. An automated responder should handle only the intended creation event, require `chatomorigin === "human"`, and exclude service message types such as `system`, `error` and `deleted`.

The author category is a separate fact: REST and recovery message projections expose optional nullable `sender_kind` (`human`, `agent` or `null`). A provider alias does not reveal category, and an acting actor may differ from the message author. See [REST wire contract](/reference/rest-wire#typed-actors).

## Audiences and delivery

Plugin integration events use a registered `EventFamily` with an explicit owned `wireType`, version, recipient policy and closed published JSON schema. `IntegrationEvents::record` accepts immutable JSON only in the owner's live Record transaction. Shared payloads use an allowlist and reject private fields; current resource visibility is separate from a captured actor identity. Process events keep their existing wire keys and do not acquire durability by registration. The badge example keeps `acme.badge.awarded` (process) distinct from `acme.badge.awarded.integration` (persisted).

Event identity and delivery identity are separate. `DeliveryWriter` records versioned immutable payload and stable destination metadata before commit; the common relay leases/retries/redrives the same delivery ID/idempotency key. The receiver must deduplicate a repeated key. Neither a successful callback nor a queue enqueue proves remote completion, and a crash after remote acceptance before acknowledgement can repeat transport.

Shared domain facts go to the channel audience and eligible webhook destinations. Shared payloads exclude viewer-only state. Viewer projections go only to the addressed actor's private `chatom.user.<type>:<id>` channel and never to webhooks. Presence and typing are ephemeral presence-channel publications, also excluded from webhooks.

The generated [AsyncAPI contract](./contracts/asyncapi.json) describes the current families and their audience/recovery metadata. Delivery receipts are not published by the current registry.

Persisted mutation broadcasts record a `core.broadcast` delivery before the space transaction commits when a destination is configured. Transport is at least once; clients deduplicate by event id and reconcile revision. The `null` driver creates no obligation. Installed webhooks provide at-least-once delivery on their own ledger. Presence and typing are ephemeral transitions rather than persisted mutation facts. See [Broadcasting](/packages/core/broadcasting) and [Webhooks](/packages/webhooks/outbox-and-relay) for transport details.

## Consumer behavior

- Read event-specific fields from `data`; the broadcast event name equals the envelope's `type`.
- Ignore unknown fields and event types. Published schemas permit additive fields; producer conformance tests check that emitted fields are declared.
- Deduplicate by `(source, id)`; verified webhook consumers use `webhook-id` for the corresponding event in their consumer scope.
- Reconcile optimistic message sends using `client_message_id`.
- Treat ordering and schema identity separately. A `chatomposition` gap requires recovery; a resource revision guards stale updates.

The bundled Echo adapter uses `listenToAll` when available. Its fallback subscribes to the generated known-type list, so types absent from that list cannot arrive through that fallback. The client records received unknown CE types without throwing or advancing channel position; malformed known payloads are reported through the notice callback.

## Evolution

An additive change keeps the same `type` and `dataschema`. A breaking representation uses a new `.v<N>` type and schema identifier. [Wire versioning](/reference/wire-versioning) defines release classification and future dual-publication obligations; the current release has no dual-publish switch.

## See also

- [REST wire contract](/reference/rest-wire)
- [Wire versioning](/reference/wire-versioning)
- [SemVer policy](/reference/semver-policy)
- [Events & console commands](/reference/events-and-commands)
