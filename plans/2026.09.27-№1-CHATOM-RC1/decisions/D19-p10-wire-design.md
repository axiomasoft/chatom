---
id: D19
date: 2026-10-04
status: accepted
item: P10.1
items: [P10.1, P10.2, P10.3, P10.4, P10.5, P10.6, P10.7]
supersedes: []
superseded_by: null
---

# D19 — P10 design: CloudEvents envelope, Standard Webhooks, problem+json, schema ownership, TS generation, review shape

**Actor:** claude-opus-5-5/high, `task:plan-design 2026.09.27-№1-CHATOM-RC1 P10`, 2026-10-04; author choice under
`PLAN2.D26`/`PLAN2.D27`/`PLAN2.D31` and the owner mandate «самые правильные кодовые решения».
**Evidence:** code at HEAD `cdf2967f` (paths below); external facts `artifacts/P10-design-rag/pplx-01-wire-standards.md`.

## Facts that shaped the choices

- `Chatom\Events\EventEnvelope::wrap()` emits the D22 shape `{event, event_id, version, occurred_at, space, actor_id,
  origin, resource_revision?, channel_position?, data}`; `origin` defaults to `'human'` at every call site
  (`broadcasting/.../PublishMessageCreated.php`, `RealtimePublisher.php:181,192`, `core/.../TypingService.php:108`,
  `webhooks/.../DeliverWebhook.php:168`) — the `PLAN2.D31` drift. `ActorKind {Human, Agent}` and
  `ActorDirectory::kindOf(ActorRef)` already exist.
- 22 event schemas live only in `packages/core/resources/contracts/events/`; every one is `additionalProperties:false`
  and carries `sender_id`/`actor_id` strings, not `ActorRef`. `EventFamilyRegistry::withDefaults()` registers every
  family from core; `PluginRegistrar::eventFamily()` exists but no plugin calls it.
- `openapi.json` (3.1.1, 22 paths) is in core but includes routes owned by `search`, `attachments`, `presence`;
  `forum` has `routes/api.php` and no OpenAPI. REST `MessageResource` exposes `sender_id` only.
- Errors render as `{error, message, reason?, errors?}` with `application/json` (`ChatomServiceProvider::renderChatomException`,
  `Http\Internal\Contract\HttpError`); only `ChatomException` is intercepted on `chatom.*` routes.
- Webhooks sign a chatom-specific canonical string (`WebhookSignature::canonical`, `v1=<hex>`) with `X-Chatom-*`
  headers; `WebhookSignature::verify()`/`SignatureVerdict` have no production caller (tests only). P09.2 delivered
  `WebhookSecretStore::previous()`. Secrets are host-provided arbitrary strings.
- TS wire types are hand-written (`packages/core/js/core/types.ts` 583 lines, `forum/js/core/types.ts` 416 lines).
  The Echo transport listens to a fixed `CHANNEL_EVENTS` list, so an unknown event type can never reach the client;
  `realtime.ts` drops unknown shapes. Gap detection by channel position already exists (`store.ts:455`).
  `publint`/`attw` exist only as `lint:package`; no ESLint/Biome, no size budget. `opis/json-schema` 2.3.0 (2020-12)
  is already the PHP schema validator (`Chatom\Testkit\ContractSchema`).

## Solution

### 1 Envelope v1 = CloudEvents 1.0 structured JSON.

Attributes: `specversion:"1.0"`, `id` (existing event id, stable
across retries and redrive), `source:"chatom://<app-id>/spaces/<space>"`, `type:"chatom.<wire-key>"` (v1) or
`"chatom.<wire-key>.v<N>"` (N ≥ 2, from `EventFamily::$schemaVersion`), `time` (RFC 3339 UTC, millisecond precision),
`datacontenttype:"application/json"`, `dataschema`, `subject:"channels/<id>"` when channel-scoped, extensions
`chatomspace`, `chatomactor:"<type>:<id>"` (absent for system), `chatomorigin:"human"|"agent"|"system"`,
`chatomrevision`, `chatomposition`. All names ≤ 14 chars, `a-z0-9`. The D22 keys are removed, no alias (`PLAN2.D16`).
`chatomorigin` is computed by the server from `ActorDirectory::kindOf()` of the acting actor; callers cannot pass it.
`<app-id>` comes from a new typed config key `chatom.wire.app_id` (default: slug of `app.name`, pattern `^[a-z0-9][a-z0-9-]*$`).

### 2 Schema identifiers are URNs, no hosting.

`dataschema` = `urn:chatom:event:<type>:1` (major only; additive change keeps the
URI because published schemas stay open). Every JSON Schema `$id` becomes `urn:chatom:schema:<package>:<path-without-.json>`
(e.g. `urn:chatom:schema:core:events/message.created`); problem `type` = `urn:chatom:problem:<code>`. URNs are absolute
URIs as CloudEvents requires and need no domain. Owner override point: moving to an `https://` domain is free until the
rc publish (`PLAN2.D16`) and breaking after it.

### 3 Schema ownership and openness.

The package that registers an event family (or route, or node) owns its schema
under its own `resources/contracts/`; core keeps only core families. Plugin event types must be `chatom.<plugin-slug>.*`
(compiler check); core reserves its existing family prefixes. Published schemas never set `additionalProperties:false`
(`PLAN2.R-08`); producer tests validate strictly through a test-only closed-world check. Every actor reference in
`data` and REST resources is `ActorRef {type, id}` from one shared schema `urn:chatom:schema:core:json-schema/actor-ref`.

### 4 Webhooks = Standard Webhooks v1, body = envelope.

Headers `webhook-id` (= envelope `id`), `webhook-timestamp`
(attempt time), `webhook-signature: v1,<b64>[ v1,<b64-previous>]`; informational unsigned `chatom-delivery-id`,
`chatom-endpoint-revision`, `chatom-key-version`; `Content-Type: application/cloudevents+json; charset=utf-8`.
Signing key = base64-decoded remainder of a `whsec_` secret (24–64 bytes). `EndpointAudience::create` generates
`whsec_`+base64(32 random bytes) when no secret is given and rejects any other format. The body is serialized once
and the same bytes are signed and sent. No chatom PHP/TS verifier is published: receivers use the reference libraries
(`standard-webhooks/standard-webhooks`, npm `standardwebhooks`), which are dev dependencies for conformance tests;
the unused internal `verify()`/`SignatureVerdict` are deleted.

### 5 Errors = RFC 9457.

`application/problem+json` body `{type, title, status, detail, code, instance?, errors?}` plus
code-specific extensions (`reason` for `message_rejected`). `title` = HTTP reason phrase of `status` (stable per type);
`detail` = the already-safe exception message; 5xx `detail` is generic outside debug. `errors` = `[{pointer, detail}]`
with JSON Pointer into the request body (Laravel dot keys → `#/a/0/b`). Every exception on a `chatom.*` route renders
as a problem (authentication, authorization, validation, model/route not found, method not allowed, throttling,
unhandled → `internal_error`). Missing generic codes are added to `ErrorCode` (MINOR before rc: `not_found`,
`method_not_allowed`). `ErrorCode` → `json-schema/error-code.json` enum is generated from the PHP enum.

### 6 OpenAPI per package + aggregator.

Each route-owning package (core, attachments, forum, presence, search) has
`resources/contracts/openapi.json` with its paths and `$ref`s to its JSON Schemas; request bodies move into
`json-schema/requests/*.json` so TS input types are generated too. `scripts/build-contracts.php` (with `--check`)
merges installed packages into `docs/reference/contracts/{openapi.json,asyncapi.json}`; AsyncAPI 3 is generated from
the compiled event families (Echo channels + webhook operation) and validated by `@asyncapi/parser`. Response
conformance stays on opis (no new validator dependency); a coverage gate requires every operation to be exercised.

### 7 TS from schemas.

`json-schema-to-typescript` with a `urn:chatom:` resolver writes `packages/<p>/js/generated/*.ts`
(deterministic, banner, sorted); `pnpm generate:wire --check` fails on drift. Hand-written wire types are deleted and
re-exported from generated files; client-only types stay hand-written. No runtime schema validation in the client
(bundle cost; tolerance to additive fields); contract fixtures prove shapes.

### 8 Clients.

Transport uses Echo `listenToAll` when available (Pusher protocol/Reverb) and otherwise the generated
list of known types; an unknown `type` becomes a typed `unknown` store event (counter + last envelope), never a
throw or silent drop. Recovery contract keeps `chatomposition` gap detection + snapshot replacement. ESLint 10 flat
config (`typescript-eslint` `strictTypeChecked`, `eslint-plugin-vue`, `eslint-plugin-react-hooks`) for every JS
package with zero errors; `publint` + `attw` + `npm pack --dry-run` + `size-limit` budgets for every published
JS package; client-surface snapshots per subpath. This satisfies the JS-lint part of P12.5 (reconciled at P12 design).

### 9 Versioning.

`docs/reference/wire-versioning.md` defines additive vs breaking for events, REST, webhooks and
problems. The `.v<N>` type rule is implemented now; a dual-publish flag is **not** built until a first v2 exists
(no speculative switch in 1.0; recorded as a 1.x policy).

### 10 Review shape.

Items run with self-check + affected tests (Review `none`); one independent read-only
`P10.7 Review P10` (fresh session, model ≠ executor) checks the whole wire against D19 before close. Rationale:
the wire is one cross-cutting contract (envelope ↔ webhooks ↔ problem ↔ generated TS), so a whole-phase reviewer
sees seams that per-item reviews split; P09 used the same shape (D17).

## Why

Standard semantics and reference verifiers for third parties (`PLAN2.D26`, R-07/R-08), one schema source for PHP and
TS (target architecture §10), typed actors on the wire before 1.0 makes them irreversible (`PLAN2.D31`), and no
speculative compatibility machinery before a breaking change exists.

## Consequences

- Breaking wire change for every consumer of realtime, webhooks and REST errors; acceptable pre-rc (`PLAN2.D16`);
  `UPGRADING.md` gets a P10 section; golden fixtures are updated by a reviewed diff.
- `plan.md` §2 «Review full» for P10.1–P10.3 is replaced by `P10.7` (this decision); Routing rows change accordingly.
- P11 load tests use the final envelope; P12.5 drops its JS-lint scope; P13 reference docs consume the aggregated contracts.
