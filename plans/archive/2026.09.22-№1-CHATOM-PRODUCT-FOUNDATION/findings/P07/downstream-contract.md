# P07 downstream public-contract

What P08–P12 may rely on from P07, and what they must not infer.
Row detail stays in `findings/P07/evidence-index.md`.

Change control: a different product meaning needs a decision and a delta row here.
Mode stays `migration/deprecation`.

## Must not infer

| Row | False reading | Actual guarantee |
|:--|:--|:--|
| GEN-NOT-VALID | Generated `.d.ts` or a green schema snapshot validates JSON at runtime | `openapi-typescript` is compile-time drift. N08 is client apply logic, not Ajv |
| SNAPSHOT-NOT-BEHAVIOUR | Matching OpenAPI bytes proves authorization, concurrency, or recovery | Shape rows are `SCHEMA-*`. Behaviour is `HTTP-AUTHZ`, `CLIENT-N08`, `EVENT-AUDIENCE` |
| TIME-NOT-ORDER | `occurred_at` orders the entity or the channel | `resource_revision` and `channel_position` are the clocks. Event time is observability |
| VERSION-NOT-REVISION | Envelope `version` is the entity revision | `version` is the schema version of `data`. Revision is `resource_revision` |
| CURSOR-NOT-CHECKPOINT | `meta.cursor`, a read mark, or `channel_position` reconnects | Recovery checkpoint stays `chatom-recovery.v1.{panel}.{channel}.{unix}` on the snapshot |
| TOPIC-NOT-AUTHZ | A broadcast topic or event key authorizes the viewer | Authorization is the command that committed the fact. 403 codes stay on HTTP |
| DELIVERED-NOT-ENTITLED | Bytes already sent match the viewer's current rights | Later rights do not recall webhook or broadcast bytes (D12, P06) |
| FAMILY-NOT-WIRE | P06 labels `message.sent` / `message.edited` / `messages.read` are the public keys | Wire keys stay `message.created` / `message.updated` / `message.read` |
| DOC-NOT-LIVE | `events-wire.md` or a docs 422 for `unknown_panel` is the running API | Live owners are the schema files, `ErrorCode`, and the envelope |

## Identities

| Kind | Identity | Not the same as |
|:--|:--|:--|
| Entity id | JSON string | `Chatable::getChatomId()` int |
| Entity revision | Integer `resource_revision` / `If-Match` | Envelope `version`, document `schemaVersion`, extension schema version |
| Event | `event_id` plus `WebhookEvent` name | P06 family label, `occurred_at` |
| History cursor | Opaque HMAC `meta.cursor` | Read mark, recovery checkpoint, search page |
| Error | `ErrorCode` literal in `{error, message}` | Exception FQCN, HTTP status alone |
| Audience | Viewer HTTP, shared `data`, `viewer.*` notice, integration scope | One `MessageResource` for all four |

## P08 — companions

May rely on: shared event `data` already drops `unread_count` and `viewer_state`.
Forum and poll viewer fields stay off that object. Extension `kind` stays a
namespaced string. Document node `type` stays open at the unknown-node fallback.
`chatom.forum.*` routes are outside the P07 OpenAPI inventory.

Must not infer: P07 shipped forum schemas, a recovery HTTP route, or a second
shape owner for companion payloads. Companion writes do not join viewer fields
back onto webhook `data`.

## P09 — packages

May rely on: schema files live under `packages/core/resources/contracts/` until
a later move. `links` / `meta.path` stay until a deprecation window. Live
facade still proxies `typing()` and `presence()`. `capability_absent` is
compiled absence, not a missing package. `feature_unavailable` 501 is reserved
and unused.

Must not infer: P07 extracted an HTTP package, removed the class-basename
compatibility story from history, or dropped typing from the core facade.
Removing `links` is not already classified as done.

## P10 — operations

May rely on: `limit` abuse and cursor abuse are `validation_failed` 422.
`rate_limit_exceeded` is 429 with `Retry-After`. Package errors apply only to
`chatom.*` route names. Error `message` is human text; machine identity is
`error`.

Must not infer: P07 chose a retry budget, a cursor TTL, or a doctor command.
CH-306 countable delivery labels stay with P06. A 422 limit rejection is not a
capacity SLO.

## P11 — developer experience

May rely on: one fixture set across PHP (`opis/json-schema` 2.3.0), Node
(`ajv` 8.17.1), and OpenAPI 3.1.1. Handwritten `@chatom/client` behaviour is
`client-contract.md`. Tool pins are D22: also `openapi-typescript` 7.4.4.
Public spelling is the wire key, not the P06 family label.

Must not infer: generated types are the runtime parser, or that docs pages
override `http-contract.md` status numbers. Examples must not show
`class_basename` errors, flat webhook bodies as current, or `message.sent` as
the live key.

## P12 — release

May rely on: this index, the bans above, D12–D15/D22, and
`migration/deprecation`. Envelope fields around previous resource `data` are
additive. No route or event-key rename shipped in P07. Close notes: P07.2/P07.3
at `f28210d`; index worktree `3d42580`.

Must not infer: P07.1 target documents are the released webhook; package
analyse is green (P06 webhook analyse residue stays visible); a green schema
snapshot closes N08; RFC 9457 or CloudEvents became required.

## Coherence

PHP outcomes, HTTP status, event envelopes, and the TypeScript client describe
one contract:

- revision failure is `stale_revision` / HTTP 412 / `If-Match`;
- fingerprint and receipt conflicts are HTTP 409;
- shared events omit viewer fields;
- the client overlays thin notices and tombstones deletes.

A new product decision is not opened here.

## Rerun

| Proof | Rerun when |
|:--|:--|
| PHP parity and `ErrorRegistry` | Caller outcomes or machine codes change |
| HTTP schema and status tests | `packages/core/resources/contracts/` or D14 mapping changes |
| Event envelope tests | Registry, audience, or webhook wrap changes |
| `@chatom/client` test, typecheck, build | Apply, dedup, tombstone, or gap rules change |

Do not rerun unaffected P00–P06 suites to refresh this contract.
