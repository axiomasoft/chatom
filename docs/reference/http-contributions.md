# HTTP contribution contract

Register a `Chatom\Http\RouteContribution` with `PluginRegistrar::routeGroup`. Its stable group ID,
absolute canonical route file, URI/name prefixes and middleware are compiled under the manifest owner.
Use `dirname(__DIR__).'/routes/api.php'`; traversal and symlink escape are rejected. The trusted
file must contain cache-safe controller actions. Declaration does not create a framework sandbox.

The host's mandatory `chatom.api` actor/tenant policy applies. Removing it through aliases,
controller exclusions or `withoutMiddleware` fails. Duplicate group/name/method-domain-URI,
shadowing core routes, closure actions, missing files and unknown disabled groups fail with
specific diagnostics and no partially merged route collection. Actor/space come from the
configured request context; client actor IDs cannot grant authorization.

`chatom.route.enabled=false` is the master off switch. `core_enabled=false` disables only core
REST; standard UI dependencies then fail `HTTP_ENDPOINT_DEPENDENCY` unless the host selects an
explicit headless/custom-HTTP profile. `disabled_groups` disables one known installed group.
A known group of a disabled plugin is a no-op; an unknown/uninstalled stale group is an error.
Disabling HTTP does not disable its domain operations or remove its stored data.

Cached boot does not execute contribution files. Dispatch validates effective compiled config
and denies stale generations with `HTTP_ROUTE_CACHE_STALE` before controller effects. Rebuild
config, `chatom:optimize` and `route:cache` and restart serving workers together. A running process
with unchanged cached config cannot detect raw environment edits.

Legacy `routes(string)` retains its callable ABI and grouping behavior. The typed file-ownership
contract is additive. `TypedHttpContributionTest` and `HttpContributionNegativeTest` prove legal
and illegal declarations; `HttpContributionContextTest` and `HttpContributionCacheTest` prove
request isolation and cached dispatch. OpenAPI describes the default enabled core route set.
