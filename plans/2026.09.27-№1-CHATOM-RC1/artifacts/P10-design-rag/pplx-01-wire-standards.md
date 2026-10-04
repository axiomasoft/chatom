# pplx-01 — wire standards facts for P10 design

**Tool:** perplexity-web search (owner-requested, 2026-10-04) + `npm view` / `composer show -a` at design time.
Provenance data, not authority; the executor cites the primary spec URL in docs and code comments.

## Q1 — CloudEvents 1.0.2

- Context attribute names (core and extensions): ASCII `a-z0-9` only, ≥1 char, SHOULD start with a letter,
  SHOULD NOT exceed 20 chars (recommendation, not a hard limit). `data` is reserved.
- `dataschema`: optional; when present a non-empty **absolute URI**; incompatible change → different URI.
- `source`: URI-reference; `id` unique per `source`; one occurrence published as several CloudEvents → distinct ids.
- HTTP binding, structured mode: `Content-Type: application/cloudevents+json` (charset param allowed); `application/json`
  is the `datacontenttype` of `data`, or the content type of binary mode (`ce-*` headers).
- Primer: keep `type` for compatible changes; breaking change → new `type` (+ new `dataschema`), optionally dual publish.
Sources: github.com/cloudevents/spec `cloudevents/spec.md`, `bindings/http-protocol-binding.md`, `primer.md`.

## Q2 — Standard Webhooks v1

- Secret: `whsec_` + base64 of 24–64 random bytes; HMAC key = base64-decoded remainder.
- Signed content: `{webhook-id}.{webhook-timestamp}.{raw body}`; HMAC-SHA256, base64; header entry `v1,<b64>`.
- `webhook-signature` is a **space-delimited** list (rotation: current + previous); `v1a,` = Ed25519 (not used).
- `webhook-timestamp` = attempt time (unix seconds); `webhook-id` stable across retries of one message.
- PHP reference: `standard-webhooks/standard-webhooks` (`StandardWebhooks\Webhook`, `new Webhook($secret)`, `verify($body, $headers)`),
  latest `v1.0.2`, PHP ^8.0. npm reference: `standardwebhooks` `1.1.1` (`new Webhook(secret).verify(body, headers)`).
Sources: github.com/standard-webhooks/standard-webhooks `spec/standard-webhooks.md`, `libraries/php`, npmjs `standardwebhooks`.

## Q3 — RFC 9457

- All five members optional; `type` defaults to `about:blank`; `status` must equal the HTTP status; `detail` is
  occurrence-specific and not for parsing; media type `application/problem+json`.
- Extension names: letter first, letters/digits/underscore, ≥3 chars (`code`, `errors` fit).
- Non-normative validation example: `errors: [{detail, pointer: "#/age"}]` (JSON Pointer into the request body).
- Obsoletes RFC 7807 (same core model).
Source: rfc-editor.org/rfc/rfc9457.

## Q4 — tooling

| Need | Finding | Design consequence |
|:--|:--|:--|
| JSON Schema → TS | `json-schema-to-typescript` 16.0.0 is the closest fit for standalone 2020-12 schemas; `unevaluatedProperties` only partially modelled; cross-file `$ref` via json-schema-ref-parser resolvers | use it; schemas avoid `unevaluatedProperties`; custom resolver for `urn:chatom:` refs |
| OpenAPI 3.1 response validation in PHP | `league/openapi-psr7-validator` documents 3.0 only; Spectator 3.1 unconfirmed; `opis/json-schema` implements 2020-12 | keep own opis-based helper (already `Chatom\Testkit\ContractSchema`) |
| AsyncAPI 3 validation | `@asyncapi/parser` 3.6.3 | Node check script validates generated document |
| Lint | Biome Vue SFC support still behind an experimental flag; typescript-eslint `strictTypeChecked` + `eslint-plugin-vue` + `eslint-plugin-react-hooks` mature | ESLint 10 flat config |
| Size | `size-limit` 14.1.0 + `@size-limit/preset-small-lib` | per-entry budgets |
| Echo unknown events | `listenToAll((event, data))` documented for Pusher-protocol channels (Reverb, Echo ≥1.16); Socket.IO connector unconfirmed | feature-detect `listenToAll`, fall back to generated known list |
