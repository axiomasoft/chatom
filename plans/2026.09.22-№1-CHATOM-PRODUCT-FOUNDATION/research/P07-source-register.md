# P07 source register

Primary-source check for the claims D22 relies on. Discovery is not evidence.
Checked 2026-09-24. Rows marked `[UNVERIFIED]` were not executed here.

## Query

One Perplexity query was discovery only: OpenAPI 3.1 dialect vs JSON Schema
2020-12, Ajv 8, opis/json-schema, swagger-php, openapi-typescript
nondeterminism. Adopted rows below were fetched or run in this item.

| ID | Source | Status | What was checked | Use in D22 |
|:--|:--|:--|:--|:--|
| P07-S01 | OpenAPI 3.1.1 [Schema Object](https://spec.openapis.org/oas/v3.1.1.html) | verified 2026-09-24 | OAS 3.1 Schema Object is a superset of JSON Schema Draft 2020-12. Dialect id is `https://spec.openapis.org/oas/3.1/dialect/base`. `discriminator` does not change JSON Schema validation outcome. `nullable: true` is OAS 3.0; 3.1 uses `type: [string, "null"]`. | OpenAPI 3.1.1 may describe HTTP only as a wrapper around 2020-12 resource schemas. Discriminator is not a validator. Pin 3.1.1, not "latest". |
| P07-S02 | JSON Schema [2020-12 Core](https://json-schema.org/draft/2020-12/json-schema-core.html) | verified 2026-09-24 | `$schema` selects the dialect. `oneOf` + `const` tags a union. `additionalProperties` is a keyword of this draft. | Canonical shape files use Draft 2020-12. Closed resource objects set `additionalProperties: false`. Document nodes use `oneOf` with `const` type tags, not OAS discriminator. |
| P07-S03 | [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457.html) Problem Details | verified 2026-09-24 | Members include `type` (uri), `status`, `title`. Media type is `application/problem+json`. | A Problem Details body is a second public error form. Live renderer emits `{error, message}`. Replacing it is `breaking` under `migration/deprecation`. Not adopted. |
| P07-S04 | CloudEvents [1.0.2](https://raw.githubusercontent.com/cloudevents/spec/v1.0.2/cloudevents/spec.md) | verified 2026-09-24 | REQUIRED context attributes: `id`, `source`, `specversion`, `type`. | A CloudEvents envelope is a second required event form. Documented chatom envelope is `event`, `event_id`, `version`, `occurred_at`, `panel`, `actor_id`, `origin`, `data`. Not adopted as required. An adapter needs a named consumer. None is observed. |
| P07-S05 | [RFC 9110](https://www.rfc-editor.org/rfc/rfc9110) §13.1.1 If-Match (S18, already D) | verified by citation | `If-Match` is an HTTP precondition on the selected representation. | Same clock as D14 expected revision. Status mapping stays P07.3. Not two preconditions. |
| P07-S06 | [MDN `Number.MAX_SAFE_INTEGER`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Number/MAX_SAFE_INTEGER) (S34) | verified 2026-09-24 | `9007199254740991`. `MAX_SAFE_INTEGER + 1 === MAX_SAFE_INTEGER + 2`. | JSON ids stay strings. Numeric ids in fixtures are normalized to strings (`FIXTURE-MSG-01`). |
| P07-S07 | Laravel 12 [cursor pagination](https://laravel.com/docs/12.x/pagination) (S12) | verified 2026-09-24 | Cursor pagination needs a unique order; columns with `null` are unsupported. It is next/previous, not page numbers, and not a sync cursor. | History seek is opaque `meta.cursor`. It is not the P06 recovery checkpoint and not `last_read_position`. |
| P07-S08 | `findings/P00/compatibility-mode.md` | verified local | Mode is `migration/deprecation`. Private consumers unknown. | No clean-break replacement of routes, `{error, message}`, or the documented event envelope. |
| P07-S09 | Live HTTP resources | verified local | `packages/core/src/Http/Resources/*.php` (9 classes). `MessageResource::toArray` casts ids to string, ISO-8601 timestamps, nested attachments/extensions, `viewer_state` / `extra` as `null` when empty. No OpenAPI or JSON Schema files in the tree. | JsonResource is the live HTTP serializer, not the schema owner. P07.3 must match these fields; it must not treat `docs/reference/api-snapshot.md` target sections as implemented. |
| P07-S10 | Live errors | verified local | `ChatomServiceProvider::errorCode` snake-cases `class_basename`. Body is `{error, message}` plus `reason` on reject. FormRequest 422 stays Laravel `{message, errors}`. | Product codes must become a registry (D13). Envelope stays. RFC 9457 is not this body. |
| P07-S11 | Live events / webhooks | verified local | `WebhookEvent` cases (`message.created`, …). `DeliverWebhook` JSON-encodes the projected payload. Headers `X-Chatom-*`. Redis wrap is `{event, data}`. No `EventRegistry`. `tests/Fixtures/Contracts/events.json` uses `message.sent` and the documented envelope. | Live webhook bytes are the domain payload, not the documented envelope. Envelope spelling is P07.4. Header names are P07.3. Fixture `message.sent` is target, not live. |
| P07-S12 | Live TypeScript | verified local | `clients/client/src/types.ts` is handwritten and claims to mirror JsonResource. `realtime.ts` payloads are unexported. No `ajv` / `openapi-typescript` in `clients/package-lock.json`. | Published TS is a separate handwritten mirror. Generated types may be a CI projection, not runtime validation, and must not become a second schema. |
| P07-S13 | P02 fixtures and snapshots | verified local | `tests/Fixtures/Contracts/{messages,errors,events}.json`; `composer test:api-snapshot` / `test:contract-fixtures`; `PublicApiSnapshot` does not extract resource fields, event keys, or the HTTP envelope. | Snapshots are export lists. Wire field schemas are not golden yet. Fixtures already encode string ids and omit-null normalizer rules. |
| P07-S14 | python `jsonschema` 4.10.3 `Draft202012Validator` | verified run 2026-09-24 | Representative fixtures: string ids, omit `viewer_state`, closed `oneOf` document nodes, `{error, message}`, cursor `{data, meta}`, chatom event envelope. Numeric id, extra field, RFC 9457 body, CloudEvents body, unknown document type all FAIL. Two runs byte-identical (`sha256:9660f504de5058cda6f914ec99f0bbc88593b801b693522ea51bbef8977fff87`). | 2020-12 can express the needed subset. This Python package is a probe, not a P02 product gate. |
| P07-S15 | `ajv` 8.17.1 (`ajv/dist/2020`) + `ajv-formats` 3.0.1 on Node v24.5.0 | verified run 2026-09-24 | Same pass/fail set as P07-S14. Two fresh Ajv instances byte-identical (`sha256:188c47977bb069dbb23038c95c61b0835206444c46515118ba485f04aebfc258`). Recompiling the same `$id` on one instance is unsafe (Ajv uniqueness). | Selected Node CI validator. Pin 8.17.1. One compile per `$id` per process. |
| P07-S16 | `opis/json-schema` 2.3.0 on PHP 8.4.1 | verified run 2026-09-24 | `message.valid` PASS; numeric `id` FAIL; second validate PASS. Not added to `packages/core/composer.json`. | Selected PHP CI validator. Floor PHP ^8.2 is inside opis 2.x. Install is P07.3, not this item. |
| P07-S17 | `openapi-typescript` 7.4.4 | verified run 2026-09-24 | OAS 3.1.1 document `$ref`ing a 2020-12 message schema. Two runs identical (`sha256:81a5d91f99b80de5890ab133547115b8ce654599a562325551321cf8810f5442`). Output is types, not a validator. | Selected TS projection for drift checks. Not imported as runtime validation. P07.5 may publish this projection only when it is generated from the same schema files. |

## Rejected (with one concrete cost)

| ID | Candidate | Cost |
|:--|:--|:--|
| P07-R01 | RFC 9457 as the required error body | Probe `error.invalid-problem.json` fails the live `{error, message}` schema (missing `error` / `message`; extra `type`/`title`/`status`). |
| P07-R02 | CloudEvents 1.0.2 as the required event envelope | Probe `event.invalid-cloudevents.json` fails the documented chatom envelope (missing `event` / `event_id`). |
| P07-R03 | `swagger-php` / `l5-swagger` as schema owner | Not in `composer.lock`. PHP attributes would be a second owner beside JsonResource and JSON Schema files. |
| P07-R04 | `spatie/laravel-data` TypeScript transformer | Not in `packages/core/composer.json`. Data classes would compete with JsonResource for HTTP shape. |
| P07-R05 | `justinrainbow/json-schema` | Draft-04; cannot express OAS 3.1 / 2020-12 `type: [string, "null"]`. |
| P07-R06 | Treating `docs/reference/events-wire.md` or target sections of `api-snapshot.md` as implemented | Live webhook body is flat; `PublicApiSnapshot` has no `events` / `envelope` sections (P02.4). |
| P07-R07 | Generated TS as runtime validation | `openapi-typescript` emits `.d.ts` only. N08 is a merge-time client bug, not a missing Ajv parse. |

`[UNVERIFIED]`: S21 OWASP authorization (already D in `research/sources.md`; not re-fetched). swagger-php 3.1 keyword coverage was not executed (P07-R03).
