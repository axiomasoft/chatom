# P07 evidence index

Row-addressable index of P07.1–P07.5. Owners are linked. Schemas and traces
are not copied. A later phase may rely only on the status in this file.

Environment for PHP/HTTP rows is the package Pest suite at the item close
recorded in that item's journal note. This index does not rerun those suites.
Worktree HEAD at index time is `3d42580`. P07.2 and P07.3 notes name close
commit `f28210d`. P07.4 and P07.5 notes name Pest event/broadcast/poll and
client test/typecheck/build as green at their close. Compatibility mode stays
`migration/deprecation` (`findings/P00/compatibility-mode.md`).

Shape proof (JSON Schema / OpenAPI / generated types) is not behaviour,
authorization, concurrency, or recovery proof.

## Schema owner

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| SCHEMA-OWNER | green | `decisions/D22.md` | docs | JSON Schema 2020-12 owns resource and event-`data` shapes | OpenAPI is a second schema |
| SCHEMA-OAS | green | `findings/P07/http-contract.md` | `packages/core/resources/contracts/` | OpenAPI 3.1.1 `$ref`s those files and describes HTTP | An OAS file is the live serializer |
| SCHEMA-PHP | green | D22 | Pest / `opis/json-schema` 2.3.0 | PHP fixtures validate the same examples | Opis is the HTTP runtime parser |
| SCHEMA-NODE | green | D22 | `ajv` 8.17.1 `ajv/dist/2020` | Node fixtures validate the same examples | Ajv runs in the browser product |
| SCHEMA-TS | green | D22 | `openapi-typescript` 7.4.4 | CI `.d.ts` is a compile-time projection | Generated types validate JSON (N08) |

## PHP caller and implementer

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| PHP-CALLER | green | `findings/P07/php-contract.md` | PHP | Callers use `Chatom\Facades\Chatom` / `Chatom\Chatom` | A transport may skip pipeline or revision CAS |
| PHP-IMPLEMENTER | green | `findings/P07/php-contract.md` | PHP | Implementers use `Chatom\Contracts\**` | Facade proxies are the implementer seam |
| PHP-ERROR | green | `findings/P07/php-contract.md` | PHP | `ErrorCode` via `errorCode()` and `instanceof` | FQCN or `class_basename` is the public code (CH-103) |
| PHP-OUTCOME | green | `findings/P07/php-contract.md` | PHP + HTTP + job | Send/edit families share outcome strings and `ErrorCode` | Those strings are HTTP status numbers |
| PHP-REVISION | green | `findings/P07/php-contract.md` | PHP | Expected revision is an `int` on mutation commands | That int is the `If-Match` header |
| PHP-ID | green | `findings/P07/php-contract.md` | PHP | Public DTO ids are strings | `getChatomId()` must already be a string |
| PHP-ENUM | green | `findings/P07/php-contract.md` | PHP | Closed core enums stay closed; extension `kind` stays namespaced | Extension kinds fold into core enums |
| PHP-NULL | green | `findings/P07/php-contract.md` | PHP | Omitted PHP optionals are `null` | That is the HTTP PATCH omitted/null rule |
| PHP-CAPABILITY | green | `findings/P07/php-contract.md` | PHP | `capability_absent` is compiled absence | `attachments_disabled` means the package is missing |
| PHP-FACADE | green | `findings/P07/php-contract.md` | PHP | `pins()`, `typing()`, and `presence()` stay on the live facade | Docs that move typing/presence already removed them |

## HTTP

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| HTTP-STATUS | green | `findings/P07/http-contract.md` | HTTP | `stale_revision` is 412; fingerprint/receipt/`frozen` are 409 | Domain outcome strings choose status by themselves |
| HTTP-PRECONDITION | green | `findings/P07/http-contract.md` | HTTP | `If-Match: "N"` is revision `N`; weak and `*` are rejected | Body `revision` and `If-Match` may disagree |
| HTTP-ERROR | green | `findings/P07/http-contract.md` | HTTP | Body stays `{error, message}` plus optional `reason` | RFC 9457 is required |
| HTTP-CURSOR | green | `findings/P07/http-contract.md` | HTTP | `meta.cursor` aliases `meta.next_cursor`; bytes are HMAC-bound | The cursor is a recovery checkpoint |
| HTTP-LIST | green | `findings/P07/http-contract.md` | HTTP | Laravel `links` + `meta.path` stay as non-frozen extras | Removing `links` already happened |
| HTTP-LIMIT | green | `findings/P07/http-contract.md` | HTTP | `limit` is an integer in `1..max_limit`; abuse is 422 | Out-of-range limits are clamped (CH-102) |
| HTTP-PREFIX | green | `findings/P07/http-contract.md` | HTTP | Package errors render for route names `chatom.*` | A foreign route is intercepted (CH-104) |
| HTTP-ROUTES | green | `findings/P07/http-contract.md` | OpenAPI | Every core `chatom.*` except `chatom.forum.*` is an `operationId` | Search uses a history cursor; recovery has an HTTP route |
| HTTP-AUTHZ | green | `findings/P07/http-contract.md` | HTTP | `not_a_member` / `action_not_allowed` / `reaction_not_allowed` are 403 | A broadcast topic grants that right |

## Events

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| EVENT-ENVELOPE | green | `findings/P07/event-contract.md` | broadcast + webhook | Live body is the D22 envelope; outbox rows stay flat until send | Flat stored payload is the HTTP body |
| EVENT-NAMES | green | `findings/P07/event-contract.md` | wire | Wire keys are `WebhookEvent` names (`message.created`, not `message.sent`) | P06 family labels were renamed on the wire |
| EVENT-ONCE | green | `findings/P07/event-contract.md` | registry | Each P06 family is one `EventFamilyRegistry` row | Viewer `viewer.read` is a webhook family |
| EVENT-ID | green | `findings/P07/event-contract.md` | wire | `event_id` is the durable fact id shared by broadcast and webhook | `occurred_at` is order |
| EVENT-VERSION | green | `findings/P07/event-contract.md` | wire | `version` is the schema version of `data` | `version` is entity `resource_revision` |
| EVENT-AUDIENCE | green | `findings/P07/event-contract.md` | wire | Shared `data` drops `unread_count` and `viewer_state` | `MessageResource` is the webhook body (D12) |
| EVENT-EPHEMERAL | green | `findings/P07/event-contract.md` | none | Presence and typing are not recovered; `message.sending` is not on the wire | A socket notice is the snapshot |
| EVENT-HMAC | green | `findings/P07/event-contract.md` | webhook | HMAC still signs the raw body, now the envelope | Header names changed in P07.4 |

## Client

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| CLIENT-ENVELOPE | green | `findings/P07/client-contract.md` | `@chatom/client` | Envelope is read when `event` and `data` are present; flat pre-P07.4 payloads still apply | The client requires Ajv to accept a notice |
| CLIENT-DEDUP | green | `findings/P07/client-contract.md` | client tests | `event_id` deduplicates | A second notice with the same id is a new fact |
| CLIENT-REVISION | green | `findings/P07/client-contract.md` | client tests | `resource_revision` does not replace a newer stored revision | Event time orders the entity |
| CLIENT-GAP | green | `findings/P07/client-contract.md` | client tests | A `channel_position` jump sets recovery to `gap` | The gap cursor is the P06 checkpoint |
| CLIENT-N08 | green | `findings/P07/client-contract.md` | client tests | A thin `message.created` overlays only present fields | A late notice replaces the HTTP message |
| CLIENT-TOMBSTONE | green | `findings/P07/client-contract.md` | client tests | A delete tombstone blocks a later update from restoring the row | Delivered bytes recall a delete |
| CLIENT-REPLACE | green | `findings/P07/client-contract.md` | client tests | `replaceChannelMessages` clears the gap after an authoritative snapshot | A notice is `replace` |

## Errors and cursors (cross-surface)

| Row | Status | Owner | May rely on | Must not infer |
|:--|:--|:--|:--|:--|
| ERROR-REGISTRY | green | `php-contract.md` + `http-contract.md` | One `ErrorCode` literal on PHP, HTTP, and jobs | A class rename changes the machine code |
| ERROR-ENVELOPE | green | D22 | `{error, message}` stays; `reason` is optional | Problem Details replaced it |
| CURSOR-SEEK | green | `http-contract.md` | History cursor is an opaque HMAC seek | It is `last_read_position` or `chatom-recovery.v1…` |
| CURSOR-READ | green | `contract-architecture.md` | Read mark stays `last_read_position` | The mark reconnects the socket |
| CURSOR-CHECKPOINT | green | `event-contract.md` | Checkpoint stays on the snapshot, not on the event | `channel_position` is the checkpoint |

## Obligations

| Row | Obligation | Status | Environment | Owner | Must not infer |
|:--|:--|:--|:--|:--|:--|
| CH-101 | Enum validation | green | PHP + HTTP | Closed enums cannot be constructed in PHP; HTTP 422 before the operation | A wire string bypasses the domain enum |
| CH-102 | Pagination bounds | green | HTTP | Zero, negative, float, array, leading-zero, and over-max `limit` are 422 | Huge limits are clamped |
| CH-103 | Explicit error codes | green | PHP | `ErrorRegistry` uses `instanceof`; subclass rename keeps the ancestor code | `class_basename` is still the live renderer |
| CH-104 | Package JSON errors | green | HTTP | `chatom.*` errors ignore prefix and `Accept` when the client asked for JSON | Foreign routes get the package envelope |
| CH-105 | Event envelope | green | broadcast + webhook + client | Envelope, `WebhookEvent` names, and audience match HTTP/SDK fixtures | A green schema file proves viewer stripping |
| A03 | Public baseline | green | this index | PHP, HTTP, events, and TS are one indexed set with compatibility classes | The P07.1 "live versus documented" table is still the running API |
| A09 | Route conventions | green | OpenAPI | Core `chatom.*` methods stay; forum routes are excluded; no rename in P07 | Typing/presence HTTP 204 changed ephemeral semantics |
| F08 | Delivery and recovery guarantees | green for the client half | client tests | N08 overlay, tombstone, gap, and snapshot replace | P07 re-proved P06 crash fan-out |
| F09 | Wire as its own product | green | schemas + D22 | Shapes, errors, cursors, and envelopes have one owner | Docs pages are that owner |
| F10 | Headless identity | green | D22 + PHP | String ids; revision, schema version, cursor, read mark, and checkpoint stay distinct | `version` and `resource_revision` are one clock |
| N08 | Late thin event | green | `@chatom/client` | Present fields overlay; absent HTTP fields stay | Dedup or a schema snapshot is this proof |
| D12 | Authz versus bytes | green | event audience | Shared `data` has no viewer fields; sent bytes are not recalled | A topic name is authorization |
| D13 | One error and event form | green | D22 | Registry literals; envelope stays; RFC 9457 and CloudEvents rejected | OpenAPI may invent a second body |
| D14 | Optimistic revision | green | HTTP + PHP | Domain `int` and `If-Match` are one precondition; mismatch is 412 | 409 is the revision failure |
| D15 | Surface split | green | architecture audiences | Viewer HTTP, shared events, `viewer.*` notices, and integrations stay split | No `decisions/D15.md` file means the split was dropped |
| D22 | Schema owner | green | D22 | 2020-12 owns shapes; OAS 3.1.1 describes HTTP; envelopes stay | Tool pins changed in P07.6 |

## Decisions

| Decision | Agreement |
|:--|:--|
| D12 | Command authz commits the mutation. Shared event `data` is not the viewer resource. `EVENT-AUDIENCE`, `HTTP-AUTHZ` |
| D13 | One `{error, message}` body and one chatom envelope. `ERROR-ENVELOPE`, `EVENT-ENVELOPE` |
| D14 | Expected revision and `If-Match` are one clock. `HTTP-PRECONDITION`, `PHP-REVISION` |
| D15 | Four audiences stay distinct. There is no separate D15 decision file. `contract-architecture.md` audiences |
| D22 | JSON Schema owns shapes. OpenAPI describes HTTP. `SCHEMA-*` |
| P00 compatibility | Mode stays `migration/deprecation`. Envelope fields around previous `data` are additive. No route or event-key rename. `links` removal waits for a later deprecation window |

## P07.1–P07.5 deliverables

| Item | Status | Primary evidence |
|:--|:--|:--|
| P07.1 | green | `contract-architecture.md`, `decisions/D22.md`, `research/P07-source-register.md`. No runtime |
| P07.2 | green | `php-contract.md`. Error registry, facade `pins()`, PHP/HTTP/job parity |
| P07.3 | green | `http-contract.md`, `packages/core/resources/contracts/`. 412/409, If-Match, integer limits, HMAC cursors |
| P07.4 | green | `event-contract.md`. One registry row per P06 family; D22 envelope; viewer fields off shared `data` |
| P07.5 | green | `client-contract.md`. N08 overlay, `event_id` dedup, tombstone, channel-position gap |

## Freshness

Re-run the named proof after a change to that row's code or schema. Do not
treat a green OpenAPI file as authorization or N08 behaviour. Do not move the
P02 regression ledger pin from this index.

| Proof | Rerun when |
|:--|:--|
| P07.2 PHP parity tests | `ErrorCode`, facade proxies, or outcome strings change |
| P07.3 HTTP contract tests | Status map, `If-Match`, limits, cursors, or route inventory change |
| P07.4 event/broadcast/poll tests | Envelope, audience, or `EventFamilyRegistry` change |
| `@chatom/client` test, typecheck, build | Client apply/dedup/tombstone/gap rules change |
| `packages/core/resources/contracts/` | Shape owner or OAS wrapper changes |

## Not hidden

P07.2 recorded package analyse still red on P06 webhook files. That red is a
P06 static-analysis residue. It is not a green P07 behaviour row and it is not
repaired here. P07.1's "target ≠ live" rows for the envelope and error registry
are historical; P07.3 and P07.4 are the live owners. Docs that still describe
`unknown_panel` as 422 are docs-ahead; live status is 404. No red P07
behaviour or security acceptance is recorded here as a limitation.
