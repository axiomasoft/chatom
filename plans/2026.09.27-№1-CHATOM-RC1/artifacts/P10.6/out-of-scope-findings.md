# Separate follow-up: playground extension hydration

The generated recovery snapshot is explicitly `core_only`: it restores messages,
membership and ordering without extension-node projections or attachment metadata.
The minimal playground recovery endpoints preserve that contract. Extension-flow
tests use the supported `watch()` followed by `loadFirstPage()` to hydrate the REST
projection before acting on a node.

Standalone extension demo panes that only call `watch()` need a separately designed
projection-hydration step. This is a pre-existing app integration gap, not a promise
that recovery supplies extension projections. P10.6 does not change recovery's
contract or implement a hidden fallback. Track this in the next owning playground
work item; no future plan specification is changed by this invocation.
