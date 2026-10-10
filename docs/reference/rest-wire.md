---
title: REST wire-format contract
description: Success envelopes, RFC 9457 problems, typed actors and the generated OpenAPI contract.
outline: [2, 3]
---

# REST wire-format contract

The [generated OpenAPI contract](./contracts/openapi.json) is the authoritative inventory of routes, request schemas, response schemas and statuses. Each route-owning package supplies its own contracts; the aggregate resolves their shared schemas. The [REST API reference](/reference/rest-api) provides usage examples, and [wire versioning](/reference/wire-versioning) defines compatibility rules.

## Route identity

Route names, HTTP methods and paths relative to the mount point are public contracts. The host chooses the absolute mount prefix (`chatom.route.prefix`, default `api/v1/chatom`); clients configure it in `baseUrl` and use relative endpoints. Adding a distinct operation is additive. Moving or changing an existing path does not preserve compatibility merely because its route name stays the same.

Core's stubs for unavailable optional features return a `501` problem with `code: feature_unavailable`. Independent forum routes are registered by the forum package rather than represented by core stubs.

The HTTP renderer covers registered routes named `chatom.*`, including forum routes. It also recognizes registered paths when the wrong HTTP method prevents route binding. Rendering does not depend on an `Accept` variant or a hardcoded mount prefix. Unmatched host routes retain the host's error handling.

## Success bodies and pagination

Success bodies use a `data` container and response metadata where declared by the operation schema. Bodyless `204` responses remain bodyless; consult the operation's declared status rather than inferring a body from the kind of mutation.

```json
{
  "data": [],
  "meta": {
    "cursor": null,
    "prev_cursor": null,
    "per_page": 50
  }
}
```

List cursors are opaque: echo them back without parsing or constructing them. Follow a non-null `meta.cursor` even when the returned page is short; `null` ends that direction. A limit outside the accepted range produces `validation_failed`. History cursors, read watermarks and recovery checkpoints are separate contracts. See [Retry and reconnect](/guides/retry-and-reconnect) for snapshot recovery after a missed publication.

## Problem Details

Errors use `Content-Type: application/problem+json` and RFC 9457 Problem Details, independently of the success envelope:

```json
{
  "type": "urn:chatom:problem:validation_failed",
  "title": "Unprocessable Content",
  "status": 422,
  "detail": "The given data was invalid.",
  "code": "validation_failed",
  "instance": "/api/v1/chatom/channels/c1/messages",
  "errors": [
    { "pointer": "#/content/nodes/0/type", "detail": "The selected type is invalid." }
  ]
}
```

`type` is `urn:chatom:problem:<code>`. `title` is the HTTP reason phrase for the status; `detail` is human-readable text and must not be parsed for machine decisions. `status` matches the response status, `code` identifies the failure, and `instance` is the request path. Domain errors at 5xx use generic detail outside debug; unhandled failures use generic internal-error detail.

Validation `errors` is an array of `{pointer, detail}` entries. Laravel dotted keys become URI-fragment JSON Pointers: `content.nodes.0.type` becomes `#/content/nodes/0/type`; pointer escapes and URI encoding preserve special characters. Multiple messages for a field produce multiple entries. `message_rejected` may add an open-ended `reason` refinement; consumers need an unknown-reason branch.

The renderer covers domain exceptions, authentication, authorization, validation, missing resources, method mismatch, throttling and unhandled exceptions. Domain codes are declared by the owning exception, not derived from its class name. The generated OpenAPI components contain the problem schemas and the error-code registry; consult them for the current catalog instead of maintaining a second enum.

Rate-limit problems preserve `Retry-After` where the limiter supplies it. Domain slow-mode rejection supplies seconds in that header.

The TypeScript `ChatomApiError` keeps its client-facing `error` and inherited `message` properties: these are populated from problem `code` and `detail`. Its `errors` map groups validation details by pointer. The original problem is available as `body`.

## Typed actors

Actor identities in resources are `{type, id}` objects: messages use `sender`, members use `member`, reactions use `reactor`, and pins use `pinned_by`. The provider `type` and string `id` together identify the actor. All entity IDs are strings on the wire regardless of the storage ID strategy.

Message history and recovery rows also support optional nullable `sender_kind`: `human`, `agent` or `null`. PHP projections obtain the category from `ActorDirectory`; a retired or missing provider yields `null` so history remains readable. This field is additive, and consumers must accept its absence from an older producer. It describes the author, independently of an event's acting `chatomorigin`; clients do not infer it from provider names or send it as an origin/category claim.

Resource timestamps use ISO-8601 strings with offsets; nullable timestamps remain `null`. The event envelope's millisecond UTC timestamp is documented in [Events wire contract](/reference/events-wire).

## Evolution

Adding an optional field, operation or problem code is MINOR. Removing or renaming fields, changing existing meanings or HTTP statuses, tightening accepted input, or replacing existing paths is breaking. Published schemas are open to additive fields; this does not make existing declared fields optional or waive their types.

[Wire versioning](/reference/wire-versioning) specifies the release boundary and deprecation obligations. [SemVer policy](/reference/semver-policy) covers the related PHP, configuration and package surfaces.

## See also

- [REST API reference](/reference/rest-api)
- [Generated OpenAPI contract](./contracts/openapi.json)
- [Events wire contract](/reference/events-wire)
- [Wire versioning](/reference/wire-versioning)
