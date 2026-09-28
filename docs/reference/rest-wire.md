---
title: REST wire-format contract
description: Which parts of the chatom REST surface are frozen against breaking change — route identity, the response envelope, the cursor shape, the error-code registry — and what counts as a breaking change to each.
outline: [2, 3]
---

# REST wire-format contract

[REST API reference](/reference/rest-api) documents how to call the surface. This page documents the narrower, stricter thing underneath it: which parts of that surface carry an explicit backward-compatibility guarantee, and what change to each part counts as breaking versus additive under [the SemVer policy](/reference/semver-policy).

The wire format matters beyond this repository: the TypeScript SDK (`packages/*/js`) is written against it as a machine consumer, and "fix it in the client" is not an available escape hatch for a contract violation — a wire-format break is a break for every consumer, generated or hand-written.

## What is frozen versus what is a detail

| Frozen (breaking to change) | Not frozen (free to change) |
| --- | --- |
| Route name (`chatom.channels.store`, …) | The absolute URL — the mount prefix belongs to the consumer |
| Relative path after the mount point | — |
| HTTP method per route | — |
| Success status code per route | — |
| Envelope shape `{data, meta}` | The `message` string on an error body (human text, not contract) |
| `meta.cursor` end-of-page semantics | — |
| Error-code registry (the `error` string) | — |
| Closed enum value sets on the wire | The `reason` sub-code set inside `message_rejected` (open by design) |
| ID representation (string, always) | — |
| Timestamp representation (ISO-8601, explicit offset, UTC) | — |

## Route identity: name over path

**The route *name* is the stable machine identifier; the path is a derivative of it.** The mount point (`chatom.route.prefix`, default `api/v1/chatom`) is the consumer's own configuration value, not something the package can promise absolutely — so the contract freezes the path *relative to the mount point* plus the `chatom.*` / `chatom.forum.*` route name, not an absolute URL. This is already how the SDK is built: `ChatomClientOptions.baseUrl` carries the origin and prefix, and client methods only ever compose relative paths against it. Consumers should resolve endpoints with `route('chatom.channels.store')`, never a hardcoded prefix.

Consequence: moving a route into a feature package (e.g. presence, search, attachments) must preserve both the relative path and the route name — a consumer's `route()` call must survive the package split, which is meant to be additive.

::: tip Missing feature package is observable, not a 404
A route that ships with core but moves out to a feature package keeps a stub registered in core: it answers `501` with `error: feature_unavailable` and names the missing package, rather than `404`. `404` is unusable for this purpose — it is indistinguishable from "no such channel" or a typo in the path. Routes core never promised (all forum routes) get no such stub; forum is an independent product, not a core axis, and stubbing for it would leak feature-package knowledge into core.
:::

**Versioning is on the whole path, majorly, not per endpoint.** The major-version segment lives inside the mount point itself (default `api/v1/chatom` carries `v1`). Per-endpoint versioning was rejected: it would force clients to track a path × version matrix, and the envelope and error-code registry are frozen *across* the whole surface — they cannot be split per endpoint without splitting the contract itself. The trade-off is stated honestly: the prefix is a free string, so the package cannot machinely guarantee that a version segment is present at all — that promise is documentation-level, addressed to the consumer, not machine-enforced.

**A path identifier must be stable, or survive rename by redirect.** Most routes address a resource by id; the forum's `topics`/`flags`/`read` group instead addresses by slug. Freezing the path also freezes the addressing method: a slug in the path must either never change across the resource's lifetime, or a changed slug must keep resolving to the resource (`301`) for a declared window. "Slug changes with the title, old links die" is not on the table — that is a silent `404` on a previously working URL, i.e. a break triggered by a user action rather than a release.

## Deprecating an individual endpoint

| What | Obligation |
| --- | --- |
| Window | at least one MINOR release between announcing a deprecation and removing it; removal only in MAJOR |
| "Deprecated" header | `Deprecation` (RFC 9745) — when the deprecation took effect |
| "Will stop responding" header | `Sunset` (RFC 8594) — after which the endpoint may stop responding |
| Explanation link | `Link` with `rel="deprecation"` to a migration page; `rel="successor-version"` when there is a replacement |
| Documentation | a line in UPGRADING naming the successor and the date — without it, the deprecation isn't announced |
| What is *not* a deprecation | silently dropping support, a bare `410` with no preceding headers, removal in a MINOR |

## The response envelope

**Every response with a body is `{data, meta}`; `204` is reserved for responses with genuinely no body.**

```json
{
  "data": "<a resource, or an array of resources>",
  "meta": { "…": "always present; {} on a non-paginated response" }
}
```

- `data` is the single payload container. The key is never renamed and never disappears on any endpoint.
- `meta` is always present, even when empty — a client should never branch on whether it exists.
- A `links` block of absolute URLs is not part of the frozen envelope: it would bake the consumer's mount point into the response body. The one portable signal that more data exists is the cursor.

`204 No Content` is reserved for operations whose only observable outcome is success itself — never chosen "because there's nothing obvious to return." Anything with a domain-meaningful before/after (most visibly: delete, which needs to expose a tombstone rather than just vanish) gets a `200` body instead.

## Cursor pagination shape

```json
{
  "cursor": "<opaque string> | null",
  "prev_cursor": "<opaque string> | null",
  "per_page": 50
}
```

sitting inside `meta` on every list endpoint.

1. **The cursor is opaque.** A client never parses, constructs, or compares it — only echoes it back as `?cursor=`.
2. **End-of-page is exactly `meta.cursor === null` — never inferred by counting.** A page is free to come back shorter than `limit` (moderation-hidden messages, invisible channels), and a client that stops on a short page silently loses the tail of the feed instead of following a `null` cursor.
3. **Replay after a dropped connection is defined behaviour.** A client reconnecting resumes from the last confirmed element's cursor *inclusive* (one element of overlap) and dedupes by id. Re-seeing an already-seen element on replay is normal; a gap is the bug.
4. **`limit` is clamped on both ends.** An out-of-range `limit` is `422 validation_failed`, never silently coerced.

::: warning Cursor key requirements
The sort key backing a cursor must be `NOT NULL`, monotonic, and unique within the result set (or paired with a tiebreaker id) — a nullable or non-unique sort key is not just a style problem, it is a value `cursorPaginate` cannot support correctly.
:::

## Error-code registry

**A code is declared, never derived from a class name.** Deriving the wire `error` value from the exception's PHP class name (`class_basename` minus `Exception`, snake_cased) means a routine class rename silently changes a public error code — a break invisible to any signature test. Every `ChatomException` carries a string `errorCode()` and a transport-neutral `ErrorCategory`. Core codes live in `Chatom\Errors\Enums\ErrorCode`; each companion owns codes prefixed with its package slug (`voice-message` becomes `voice_message`). `Chatom\Http\Internal\Contract\ErrorStatus` owns the single category-to-HTTP map. `is(ErrorCode::…)` compares core identity, and `context()` contains only safe scalar identifiers and limits.

**One error envelope for every case:**

```json
{ "error": "<machine code>", "message": "<human text>", "reason": "<optional refinement>", "errors": "<optional, validation only>" }
```

- `error` is present on *every* error response, including validation failures — there is no second, `error`-less body shape.
- `reason` is an open-ended machine refinement inside a code (today only under `message_rejected`: `too_many_links`, `attachment_type_not_allowed`, `muted`, …). A client must have an "unknown reason" branch and must not build an exhaustive switch on it.
- `errors` appears only on `validation_failed`, in Laravel's field → messages shape.
- `message` is for humans and carries **no contractual meaning** — wording changes are never breaking.

| Code | HTTP | When | Stable |
| --- | --- | --- | --- |
| `unauthenticated` | 401 | no actor resolves on a protected route | yes |
| `invalid_command` | 422 | command or query arguments violate their invariant | yes |
| `unknown_actor_type` | 422 | unknown actor type | yes |
| `actor_not_found` | 404 | unknown actor | yes |
| `unknown_event` | 422 | unknown event wire key | yes |
| `voice_message.probe_unavailable` | 503 | voice-message duration probe unavailable | yes |
| `forum.space_misconfigured` | 500 | forum storage configuration is invalid | yes |
| `channel_not_found` | 404 | unknown channel | yes |
| `message_not_found` | 404 | unknown message | yes |
| `extension_instance_not_found` | 404 | unknown extension instance on a message | yes |
| `not_a_member` | 403 | actor lacks membership/view | yes |
| `action_not_allowed` | 403 | actor's role lacks the grant | yes |
| `reaction_not_allowed` | 403 | reaction denied by channel/type rule | yes |
| `rate_limit_exceeded` | 429 | rate cap hit; carries `Retry-After` | yes |
| `attachments.too_large` | 413 | attachment over the space's per-type ceiling | yes |
| `message_rejected` | 422 | send pipeline vetoed/filtered; see `reason` | yes |
| `attachments.disabled` | 422 | space has attachments turned off | yes |
| `invalid_channel_type` | 422 | unregistered channel type on create | yes |
| `extension_not_interactive` | 422 | action addressed a non-interactive extension | yes |
| `direct_channels_unsupported` | 422 | direct channel unsupported by the current key form | yes |
| `unknown_extension` | 422 | content references an unregistered extension type | yes |
| `unknown_space` | 404 | `space` query param not in the space registry | yes |
| `duplicate_extension` | 409 | duplicate extension `instanceId` on one message | yes |
| `storage_driver_unavailable` | 503 | storage driver down | yes |
| `invalid_extension_definition` | 500 | broken extension config — an install-time error, not a request error | yes |
| `validation_failed` | 422 | `FormRequest` rejected the body/params; body carries `error` alongside `errors` | yes |
| `feature_unavailable` | 501 | endpoint of an uninstalled feature package | yes |
| `internal_error` | 500 | explicit internal failure code | yes |

`Retry-After` is a contractual part of every `429`, not an implementation detail:

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 30
Content-Type: application/json

{ "error": "rate_limit_exceeded", "message": "Rate limit exceeded, retry after 30s." }
```

## Data on the wire

**Every id is a string, unconditionally.** Regardless of the configured id strategy — including auto-increment bigint — every entity and actor identifier is serialized as a string. The reason is external and non-negotiable: JavaScript's safe integer ceiling is 2⁵³−1, and a numeric id overflows the first JS consumer that touches it. (Same convention as Discord snowflakes: "always returned as strings in the HTTP API to prevent integer overflows.")

**Timestamps are ISO-8601 with an explicit offset, serialized in UTC.** A missing value is `null` — never an empty string or `0`. Switching to unix timestamps, or to a string without an offset, is breaking.

**Enums on the wire are closed sets.** A wire enum value is a PHP backed-enum string; the set is closed, and *adding* a new case is breaking for a consumer with an exhaustive match/switch over it — same rule, from the other direction, as removing one.

## Rate-limit visibility

Only `Retry-After` on `429` is a required, standard signal. A minimal proactive budget is also contractual: `X-RateLimit-Remaining` and `X-RateLimit-Reset` on endpoints that have a declared limit, so a client can throttle itself before hitting the wall rather than only reacting to a `429` — useful for a chat client sending at typing pace. The full Discord-style header family (`-Limit`, `-Bucket`, `-Scope`, …) is deliberately *not* adopted: those describe an internal multi-bucket rate-limiter model chatom doesn't have, and freezing them would freeze a promise about internal structure. The chosen minimal set is a subset of the fuller scheme, so growing toward it later is additive; declaring the full family now and failing to honor it would have required a MAJOR to walk back.

**Fail-closed on limiter unavailability.** If the rate-limit counter store itself is unreachable, the request is rejected as `429 rate_limit_exceeded` with `Retry-After` — not waved through. An open door is most expensive exactly when the cache is degraded, which is also when a spam burst is most likely to land.

## Media links are not authoritative

- **Storage is not authoritative for access.** The right to a file is derived from the database (the attachment row, its channel, the actor's membership) — never from knowledge of a URL. A leaked URL must not grant access; revoking access must not require moving the file.
- **The reference to media in a send body is an opaque id, not a URL.** An upload returns `attachment_id`; sending a message accepts only that id. Client-supplied `url`, `type`, and `size_bytes` are not accepted on send — the server already knows them from its own row. This closes three holes at once: faking a size, faking a type, and referencing someone else's attachment by URL.
- **Type and size are derived server-side, never accepted from the client.** Size comes from the object actually written; type comes from content sniffing, not `Content-Type` or a filename extension.
- **The delivery *form* of an attachment `url` — permanent proxy address or presigned link with a TTL — is a driver property, not a contract fixture.** A client must treat `url` as perishable: don't cache it past the response, don't forward it, re-fetch the resource on `403` rather than retry the stale link.

## What counts as a breaking change

| Change | Classification |
| --- | --- |
| Rename a route name | Breaking |
| Change a route's relative path (name unchanged) | Breaking |
| Change an endpoint's HTTP method, success status, or response semantics | Breaking |
| Remove an endpoint | Breaking (MAJOR) |
| Add a new endpoint | Additive (MINOR) |
| Add an optional field to `data` or `meta` | Additive |
| Remove or rename a field in the envelope | Breaking |
| Add a case to a closed wire enum | Breaking for exhaustive-match consumers |
| Remove a case from a closed wire enum | Breaking |
| Rename or remove an error code | Breaking |
| Add a new error code | Additive |
| Change the HTTP status mapped to an existing error code | Breaking |
| Tighten request validation (reject input previously accepted) | Breaking |
| Loosen request validation (accept input previously rejected) | Additive |
| Add a response header | Additive |
| Announce a deprecation (with `Deprecation`/`Sunset` headers and a documented successor) | Not breaking by itself — removal after the window is |
| Silently drop support for an endpoint or field | Breaking, regardless of a MINOR/MAJOR label |

## See also

- [REST API reference](/reference/rest-api) — the usage guide: every endpoint, request/response shapes, resource fields.
- [SemVer policy](/reference/semver-policy) — the project-wide breaking-change classification this page's table specializes for the wire format.
- [Public surface](/reference/public-surface) — the full inventory of what is and isn't part of chatom's public contract, beyond REST.
- [API snapshot](/reference/api-snapshot) — the machine-checked snapshot that guards this contract against drift.
