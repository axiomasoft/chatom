# P07 contract architecture

Ownership, evolution, and toolchain for PHP, HTTP, events, and TypeScript.
Accepted product choice is `decisions/D22.md`. This file is the matrix P07.2–P07.6
consume. Runtime is unchanged in P07.1.

Live HEAD at index time: `b87f4b1` (P06 close). Compatibility mode:
`migration/deprecation` (`findings/P00/compatibility-mode.md`).

## Live versus documented

| Surface | Live owner | Documented / fixture target | Status |
|:--|:--|:--|:--|
| HTTP resource fields | JsonResource `toArray()` (`P07-S09`) | `docs/reference/rest-wire.md`, handwritten `clients/client/src/types.ts` | Implemented serializer; no JSON Schema file |
| HTTP list wrap | Laravel `AnonymousResourceCollection` (`data` + `links` + `meta`) | `{data, meta}` (`D13`, SemVer policy) | Drift for P07.3 to classify |
| HTTP errors | `{error, message}` from exception basename (`P07-S10`) | Frozen registry literals (`D13`) | Envelope live; codes are a defect |
| Webhook body | Projected domain array; `X-Chatom-*` (`P07-S11`) | Envelope in `events-wire.md`; fixture `message.sent` | Target ≠ live |
| Broadcast | Flat payload; Redis `{event, data}` | Same documented envelope | Target ≠ live |
| PHP caller | Facade + services | `docs/reference/public-surface.md` | `PD-FACADE-LIST` unresolved until P07.2 |
| TS published types | Handwritten `types.ts` | Claims to mirror JsonResource | Mirror, not generator |
| Recovery | `RecoveryService` arrays; no HTTP route | P06 checkpoint / replace / clear | P07.3 may add a route; spelling is not frozen here |
| OpenAPI / JSON Schema | Absent | `api-snapshot.md` target prose | Not implemented |

Do not mark a target document implemented without an executable gate.

## Canonical owner

One owner for resource *shapes*: **JSON Schema Draft 2020-12 files** written in
P07.3/P07.4 from live JsonResource / webhook fields, then locked by fixtures.

Projections of those files, never second owners:

| Projection | Tool (pinned in D22) | Role |
|:--|:--|:--|
| PHP Pest / contract fixtures | `opis/json-schema` 2.3.0 | Validate FIXTURE-* and new resource examples |
| Node / client fixtures | `ajv` 8.17.1 `ajv/dist/2020` | Same examples |
| HTTP description | OpenAPI 3.1.1 `$ref` to those files | Routes, headers, status mapping |
| TS drift | `openapi-typescript` 7.4.4 | CI `.d.ts`; not runtime parse |
| Live HTTP bytes | JsonResource (and a few `JsonResponse`s) | Serializer must satisfy the schema |
| Live PHP caller | Facade / contracts / DTOs | P07.2; not a wire schema |

Generated TypeScript is never runtime validation (N08 is reconcile, not Ajv).

## Audiences (D12 / D15 constraint)

| Audience | May contain | Must not contain |
|:--|:--|:--|
| HTTP / PHP return (current viewer) | `viewer_state`, private marks | Another viewer's ballot or read mark |
| Shared event `data` | Committed fact | Viewer-only keys (`voted`, private unread) |
| `viewer.*` notices | One viewer's overlay | Webhook body |
| Trusted integration | P06.4 endpoint scope | Viewer membership as if it were that scope |

`MessageResource` is not the broadcast/webhook serializer.

## Vocabulary (do not reuse)

| Kind | Identity | Owner later |
|:--|:--|:--|
| Entity id | JSON string | All surfaces |
| Entity revision | Integer (live `revision`); `If-Match` same clock | P07.3 maps HTTP; D14 |
| Document `schemaVersion` | `ChatomDocument` | P07.3 content |
| Extension schema version | Registered definition | P07.4 / P08; not entity revision |
| Event schema `version` | Envelope field for that key's `data` | P07.4 |
| Event id | `event_id` | P06 / P07.4 |
| History cursor | Opaque seek | P07.3; not recovery (`P07-S07`) |
| Read mark | `last_read_position` | Distinct from cursor and checkpoint |
| Recovery checkpoint | `chatom-recovery.v1.{panel}.{channel}.{unix}` | P06; P07.5 client |
| Delivery attempt | event id × destination revision | P06; not HTTP resource id |

Enums: closed PHP backed enums (`MemberRole`, `MessageType`, …) stay closed on
the wire. Extension `kind` is namespaced and open. Document node `type` is open
at the TS unknown-node fallback and closed for nodes the core validates today.

Nullability: P02 fixtures omit null optionals. Live `MessageResource` currently
emits `viewer_state: null` and `extra: null`. P07.3 picks one rule and tests it.

Dates: ISO-8601 from `FormatsTimestamps` / `toIso8601String`. Fixtures normalize
to `Z`.

## Standards

| Standard | Disposition | Class if we adopted it as required |
|:--|:--|:--|
| OpenAPI 3.1.1 | Adopted as HTTP description of the kept contract | `none` (docs/CI) until published snapshots exist |
| JSON Schema 2020-12 | Adopted as shape owner | `none` until files ship in P07.3 |
| RFC 9457 | Rejected as required error form | `breaking` |
| CloudEvents 1.0.2 | Rejected as required envelope; adapter only with a named consumer | `breaking` if required |
| RFC 9110 If-Match | Adopted as the HTTP spelling of D14 | Mapping (`412` vs `409`) is P07.3 |

## Compatibility classes for later deltas

Use `findings/P01/surface-contract-matrix.md` classes. Mode remains
`migration/deprecation`.

| Change | Class |
|:--|:--|:--|
| Add JSON Schema / OpenAPI files that match live bytes | `additive` |
| Replace `{error, message}` with Problem Details | `breaking` |
| Wrap live webhook JSON in CloudEvents | `breaking` without a window |
| Declare error registry literals instead of `class_basename` | `behavioural` (D13); envelope stays |
| Stringify ids that are already strings on JsonResource | `none` / already live |
| Align list wrap `links`/`meta` with documented `{data, meta}` | P07.3 classifies; not silent |
| Generate `@chatom/client` types from OpenAPI | `behavioural` if fields move; allowed when bit-identical to schema |
| Rename route or event key | `breaking` unless P00 reopen admits a break |

Rollback: schema files and generators are CI/docs. Revert the files. Do not
install a generator into `packages/core` in P07.1. If a later item adds opis/ajv
to a lockfile, removing that require is the rollback of the gate, not of the
wire.

## P07.2–P07.5 finite I/O

| Item | Consumes from this file / D22 | Must produce | Must not do |
|:--|:--|:--|:--|
| P07.2 | Owner split; error identity; string ids; D14 revision as domain value | PHP caller/implementer alignment (`findings/P07/php-contract.md`) | HTTP status tables; event envelope; TS |
| P07.3 | 2020-12 owner; OAS 3.1.1 wrapper; `{error, message}`; If-Match = revision; list-wrap drift | OpenAPI + resource schemas + error registry + cursor/precondition mapping | RFC 9457 body; regenerating snapshots without a gate; installing tools before the schema files exist |
| P07.4 | Audience split; live `WebhookEvent` names; envelope as required form; P06 downstream bans | Event schemas; envelope vs flat-payload delta | CloudEvents as required; `MessageResource` as webhook body; socket event as snapshot |
| P07.5 | TS projection pin; N08; P06 recovery DTO; handwritten types today | Client types that match schemas; inversion/duplicate/replace tests | Ajv in the browser as the product parser; treating a notice as replace |
| P07.6 | This matrix | Evidence index + downstream contract | New runtime |

## Must not infer

| Row | False reading | Actual |
|:--|:--|:--|
| DOC-NOT-LIVE | `events-wire.md` / target `api-snapshot.md` is the running API | Those pages mix implemented export snapshots with target envelope/registry |
| GEN-NOT-VALID | Generated `.d.ts` validates JSON | It is a compile-time projection (P07-S17) |
| RES-NOT-EVENT | HTTP `MessageResource` is the event `data` | Viewer fields must be stripped (PayloadAudience / D12) |
| CURSOR-NOT-RECOVERY | Laravel cursor is reconnect | P06 checkpoint (P07-S07) |
| CODE-NOT-REGISTRY | Today's `error` string is the frozen registry | It is `class_basename` (P07-S10) |
| FIXTURE-NOT-LIVE-EVENT | `events.json` `message.sent` is `WebhookEvent` | Live key is `message.created` (P06 index) |
