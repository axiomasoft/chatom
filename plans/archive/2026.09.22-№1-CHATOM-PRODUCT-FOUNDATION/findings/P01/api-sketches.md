# P01.5 API sketches

Non-final shapes for the families that need a picture. Every example is illustrative. P07 owns the schema, the status table, and the generator. Do not copy these blocks into controllers or into OpenAPI.

The census and the surface gaps live in `findings/P01/surface-contract-matrix.md`. Outcomes live in `findings/P01/operation-contract.md`.

## Sketch rules

| ID | Rule |
|:--|:--|
| `SK-RULE-01` | One meaning per family. A surface marked `none` in the matrix has no sketch |
| `SK-RULE-02` | JSON ids are strings (`SURF-ID-ENTITY`) |
| `SK-RULE-03` | Operation key, entity id, revision, event id, schema version, seek cursor, read mark, and recovery checkpoint are different fields |
| `SK-RULE-04` | Examples use the existing `{data, meta}` and event envelopes. They are not RFC 9457 and not CloudEvents |
| `SK-RULE-05` | At most one PHP fragment and one JSON fragment per family below |

## `message.send` — `SK-SEND`

Caller: `Chatom::messages()->send(...)`. Implementer: a pipeline anchor sees the normalized document. It does not replace `send`. HTTP: `POST` `chatom.messages.store`. Event: `message.created` only on `created`. TS: `messages.send`.

The client key is `client_message_id`. The message id is assigned by the server. They are not equal.

```php
// NON-FINAL. Illustrates the caller shape only.
Chatom::messages()->send(new SendMessageData(
    channelId: $channelId,
    body: 'hello',
    clientMessageId: 'retry-1',
));
```

```json
{
  "data": {
    "id": "01MSG",
    "channel_id": "01CH",
    "sender_id": "01ACTOR",
    "body": "hello",
    "client_message_id": "retry-1",
    "revision": "3"
  },
  "meta": {}
}
```

`revision` in this picture is `SURF-ID-REV` for a later edit. It is not the history cursor. A replay returns the current Viewer projection for `01MSG`, not a second row. The outcome tag (`created` or `replayed`) is a product code. This JSON does not invent the HTTP field that will carry that tag. P07.3 names it.

Omitted versus null stays as in the operation contract: an omitted attachment list is not an empty list, and a null body is not an omitted body.

## `message.edit` — `SK-EDIT`

Same precondition on the domain and on HTTP `If-Match`. The picture shows the domain field. The header mapping is P07.3 (D14).

```php
// NON-FINAL. The revision is the one the caller read, not a timestamp.
Chatom::messages()->edit($message, new EditMessageData(
    body: 'hello edited',
    expectedRevision: '3',
));
```

```json
{
  "data": {
    "id": "01MSG",
    "body": "hello edited",
    "revision": "4"
  },
  "meta": {}
}
```

A missing `expectedRevision` is `invalid_intent`. A stale one is `conflict` / `stale_revision`. Neither writes. The current `EditMessageInput` has no revision field (`SURF-DELTA-04`). This sketch is the target shape, not the current type.

## History, read, recovery — `SK-CURSORS`

Three reads. Three cursors. No JSON is shared across them.

| Call | Field | Role |
|:--|:--|:--|
| `GET .../messages?cursor=` | `meta.cursor` | `SURF-ID-SEEK`. Opaque. Echo only. End of page is `null` |
| `POST .../read` | `up_to` message id | `SURF-ID-READ`. Forward only for this Viewer |
| Reconnect | snapshot generation the recovery response names | `SURF-ID-RECOVERY`. Replaces local state for that scope |

```json
{
  "data": [],
  "meta": { "cursor": null, "prev_cursor": "opaque", "per_page": 50 }
}
```

That `cursor` does not mark messages read and does not resume a socket. A client that lost events loads a snapshot. It may then seek history. It must not pass the seek cursor as the recovery checkpoint.

## Errors — `SK-ERR`

Product code, existing envelope. The class name is not on the wire.

```json
{
  "error": "stale_revision",
  "message": "The message changed.",
  "reason": null
}
```

`stale_revision` is the product code from P01.3. P07.3 may keep a documented registry literal instead, mapped one-to-one onto that code. It may not derive the string from `class_basename`. `message` is human text. `reason` is an open refinement, not a second code list the client must exhaust. This body is not `application/problem+json`.

## Shared event versus viewer projection — `SK-EVENT`

One committed edit. Two audiences. `version` is the event schema version. `revision` inside `data` is the entity revision. They are not the same number.

```json
{
  "event": "message.updated",
  "event_id": "01EVT",
  "version": 1,
  "occurred_at": "2026-09-23T07:20:00Z",
  "panel": "support",
  "actor_id": "01ACTOR",
  "origin": "human",
  "data": {
    "message_id": "01MSG",
    "channel_id": "01CH",
    "body": "hello edited",
    "revision": "4"
  }
}
```

A viewer-only field such as "I voted" or a private unread count is not added to this `data`. It travels on `viewer.extension_state` or `viewer.read`. A webhook gets the shared fact only. Bytes already sent are not recalled if membership ends later (D12).

`extension.updated.data.version` in today's event table is the instance state generation named by that document. This sketch does not reuse it as `SURF-ID-EXT` or as `SURF-ID-REV`. P07.4 names the three fields so they cannot collapse (`SURF-D15`).

## Not sketched

OpenAPI, RFC 9457, CloudEvents, receipt tables, cursor encodings, lock order, and forum route bodies. Those owners are P04–P08. `channel.direct`, `membership.role`, `membership.mute`, and `read.by` have no HTTP sketch because the matrix marks HTTP `none`.
