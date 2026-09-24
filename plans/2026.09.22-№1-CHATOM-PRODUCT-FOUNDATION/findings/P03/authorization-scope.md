# P03.4 authorization and scope across execution boundaries

**Item:** P03.4
**Date:** 2026-09-23
**Affirms:** D07, A08, A20, UX03

## Resolution path

`ScopeResolver` is the single panel-resolution path for HTTP and PHP. An omitted
selector names the compiled `default` panel. An unknown or non-string selector
raises `UnknownPanelException` (`404 unknown_panel`) before model lookup.
A missing row discriminator is the default panel's own rows; an unknown name
fails closed and never substitutes `default`.

HTTP and PHP authorize the same object, operation, actor and panel through
`PanelPolicyResolver`. A foreign object on another panel is `404 channel_not_found`
/ `message_not_found` — the same non-disclosure as an unknown id. Machine codes
stay separate from internal denial reasons.

## Cache, jobs, events

Distributed cache and rate-limit keys include the definition digest and panel id
(`ScopeResolver::cacheKey()`). Typing keys are
`typing:{digest}:{panelId}:{channelId}:{actorId}` so overlapping channel ids do
not share ephemeral state. Online presence stays actor-global (`online:{userId}`).

`ScopeIdentity` is the serializable job/event scope: panel, actor, definition
digest, optional channel/object ids. It never holds Request, Container, or live
models. `ScopeRehydrator` compares the digest, reloads panel and actor, and
`ReauthorizeScopedWork` runs the channel policy again at execution (D07). A
stale digest or unknown actor is `StaleScopeException`. Worker reuse retains no
prior actor/panel; leftover request attributes are ignored.

Broadcast fan-out stamps `panel` on every payload. An unknown discriminator
fails closed and does not default the driver.

## TOCTOU

The current recheck is authorize-then-persist inside the panel transaction on
the request/PHP path, and reload-then-reauthorize on the job path. Membership
can still change between those two moments on a different connection; P05 may
strengthen linearization. The job never infers scope from ambient container
state.

## A08 / A20 / UX03

HTTP/PHP agree on the reference matrix. Unknown and foreign selectors cannot
read, mutate or disclose. Panel policy overrides remain scoped to one panel
(`PanelPolicyOverrideTest`). Cache/rate/typing state cannot cross panel.
Selector and digest mutations fail closed.

Receipt rows live in `tests/Feature/PanelScopeBoundaryTest.php`,
`tests/Feature/PanelWorkerRehydrationTest.php`, and
`tests/Unit/PanelPolicyResolverTest.php`.
