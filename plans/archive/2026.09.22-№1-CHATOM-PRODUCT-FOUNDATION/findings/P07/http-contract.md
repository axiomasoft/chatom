# P07.3 HTTP contract

Executable HTTP mapping of the P07.2 application boundary. Compatibility mode
remains `migration/deprecation`. JSON Schema 2020-12 owns shapes; OpenAPI 3.1.1
describes HTTP (`packages/core/resources/contracts/`).

## Status mapping (D14)

| Product code | HTTP | Notes |
|:--|:--|:--|
| `stale_revision` | 412 | Failed expected revision / `If-Match` |
| `fingerprint_mismatch`, `fingerprint_version`, `duplicate_extension`, receipt codes, `frozen` | 409 | Distinct committed-state conflict |
| `not_a_member`, `action_not_allowed`, `reaction_not_allowed` | 403 | Unchanged |
| `*_not_found`, `unknown_panel` | 404 | Live 404 for unknown_panel; rest-wire 422 is docs-ahead |
| `validation_failed` | 422 | FormRequest and limit/cursor abuse |
| `unauthenticated` | 401 | Middleware |
| `rate_limit_exceeded` | 429 + `Retry-After` | Unchanged |
| `capability_absent` | 422 | Compiled absence, not missing package |
| `feature_unavailable` | 501 | Reserved; no extracted-package stub in this item |

`If-Match: "N"` is the HTTP spelling of domain revision `N`. Weak ETags and `*`
are rejected. Body `revision` remains accepted; both clocks must agree.

## List wrap

Live Laravel `links` + `meta.path` stay as non-frozen extras. Documented
portable signal `meta.cursor` is added (alias of `meta.next_cursor`). Removal
of `links` is a later MINOR after a deprecation window (P09/P12). Cursor bytes
are HMAC-bound to panel/feed/subject; raw Laravel cursors remain a deprecation
adapter.

## Limits

`limit` is an integer in `1..chatom.pagination.max_limit`. Zero, negatives,
floats, arrays, leading zeros and values above max are `validation_failed` 422,
never coerced.

## Prefix and foreign routes

Package errors render when the matched route name starts with `chatom.`,
independent of `chatom.route.prefix` and of `Accept` as long as the client
asked for JSON. An unrelated application route is not intercepted.

## Route coverage

Every core `chatom.*` name (except `chatom.forum.*`) is an OpenAPI
`operationId`. Search is a collection, not a history cursor (N/A cursor).
Typing/presence/heartbeat are 204 with no resource schema. Recovery remains
PHP-only (P07.3 adds no recovery HTTP route).

## Classification

| Delta | Class |
|:--|:--|
| JSON Schema + OpenAPI files matching live JsonResource fields | `additive` |
| `stale_revision` HTTP 400 → 412 | `behavioural` |
| receipt fingerprint HTTP 400 → 409 | `behavioural` |
| `validation_failed` on 422 FormRequest bodies | `additive` (errors key kept) |
| `meta.cursor` + HMAC-wrapped next_cursor | `additive` / opaque |
| Integer limit rejection instead of clamp | `behavioural` |
| `unknown_panel` stays 404 | `none` vs live; rest-wire 422 classified docs-ahead |
