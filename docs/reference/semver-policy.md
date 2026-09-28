---
title: SemVer policy
description: What counts as breaking, additive or patch for every class of chatom's public surface, plus the deprecation policy and the honest limits of automated enforcement.
outline: [2, 3]
---

# SemVer policy

chatom follows **SemVer 2.0.0**: `MAJOR.MINOR.PATCH`. `MAJOR` is an incompatible change to the public API, `MINOR` is a backward-compatible extension, `PATCH` is a fix that changes neither a signature nor a declared observable behaviour.

::: tip Before `1.0.0`
Before the first `1.0.0` tag, the package lives in `0.y.z` mode: a breaking change ships as `0.y+1.0`, a compatible one as `0.y.z+1`. The words "breaking" and "additive" below read identically in both modes — only the version component that gets bumped differs. After `1.0.0`, the same classification costs a MAJOR release.
:::

## How to read the classification

**A seam has two sides, and they classify differently.** An interface has a caller (a consumer invokes a method) and, where an extension point exists, an implementer (a consumer writes their own driver, pipe, or repository). Widening a parameter type is additive for the caller and breaking for the implementer; narrowing a return type is the reverse. **An element is classified by its worse side** whenever it has a declared extension point (see [Drivers reference](/reference/drivers) and [Extending chatom](/advanced/extending) for which elements do). An element without a declared extension point — a facade-backed service, a `final readonly` class — has no implementer side, so only the caller side counts.

**Behaviour is part of the contract too.** A signature snapshot hides behavioural change worse than a signature change: a consumer's tests can go red without a single line of their code changing. [Behavioural changes the snapshot can't catch](#behavioural-changes-the-snapshot-cant-catch) lists these explicitly and names what they cost and how they're guarded.

**Parameter names are part of the contract.** Unlike Laravel core (which explicitly excludes parameter names from its BC guarantee), chatom's own code style calls for named-argument calls, so renaming a parameter breaks call sites that follow that style. **Renaming a parameter of a public element is MAJOR.**

## Public-surface classes and their classification

Each row is a class of public-surface element: what makes it public, what change to it is breaking, and what change is additive. This mirrors, in simplified form, the internal `SEM-*` registry that the [public API snapshot](/reference/api-snapshot) enforces mechanically.

| Class of element | What's public | Breaking | Additive |
| --- | --- | --- | --- |
| **Contracts** (`Chatom\Contracts\**` interfaces) | The full interface | Removing/renaming a method or parameter, changing a parameter/return type, narrowing a return type, widening a parameter type, **adding a method to the interface** (an implementer would have to write it), renaming the interface FQCN | A wholly new, separate interface; widening a return type via a union; a new trailing parameter with a default, but only on an interface that has no external implementers |
| **Facade** (`Chatom\Facades\Chatom`) and its `@method` docblock | Every proxy method and its docblock entry | Removing or renaming a proxy or its parameters, changing the returned class, docblock/implementation drift, removing a name from the entry-point registry | A new proxy together with its `@method` line; a new registry name |
| **Facade-backed services** (`ChannelService`, `MessageService`, `ReactionService`, `PinService`, `ReadReceiptService`) | Only methods explicitly marked `@api`; unmarked methods are out of contract | Changing an `@api` method's signature, removing its `@api` marker, changing its declared observable behaviour | A new unmarked method; a new trailing parameter with a default (these classes are `final`, so there is no implementer side); adding a new `@api` marker to an existing method |
| **Core classes declared public** (`SpaceRegistry`, `ChatomDocument`, `MessageResource`, `SenderAuthorization`, `MessageExtensionResolver`, `ViewerProjection`, `Support\Config`) | Only the methods explicitly listed as extension points | Changing or removing a listed method's signature, making the class `final` where a feature package extends it, moving the class to another namespace | A new unmarked method; a new class of the same purpose; extending the listed-methods registry |
| **Events** (`Chatom\Events\**`) and their `ShouldDispatchAfterCommit` declaration | Class FQCN, implemented interfaces, public properties (the wire payload) | Renaming or removing an event class, removing `ShouldDispatchAfterCommit`, an incompatible constructor change | A new event class; a new public `readonly` attribute not part of the declared payload |
| **Event registry keys** and the composition of their `data` | Keys with an emission point and a test | Renaming a key, removing/renaming a `data` field, changing a field's type, narrowing which subscribers receive a topic, changing an event's class (e.g. domain → ephemeral) | A new key; a new `data` field (paired with a `version` bump); bumping `version` alone, without touching existing fields |
| **Event envelope** (`event`, `event_id`, `version`, `occurred_at`, `space`, `actor_id`, `origin`, `data`) and the `broadcastAs()` name | All envelope fields, the broadcast name | Removing/renaming an envelope field, changing the broadcast name, adding a value to a closed field (e.g. `origin`: `human`/`machine`), accepting `origin` from the client | A new optional envelope field; a new value on an explicitly open field (e.g. `reason`) |
| **Config keys**, their defaults, env var names, and the space-overridable key list | Keys with a read point and a test | Removing/renaming a key, renaming its env var, changing a default **value**, changing a value's type, shrinking the `Space::settingValue()` key list, moving a key to another package without preserving its read point | A new key with an inline default at its reader; a new env var; extending the space-overridable list; a new entry in the `channel_types` or `extensions` map |
| **REST routes**: relative path (after the mount point) and route name | Every registered route | Removing a route, changing its relative path or name, changing its HTTP method, changing its success status code, tightening input validation, removing the `501` stub of a not-yet-shipped route | A new route; a new optional query parameter; a new response header; relaxed validation |
| **Response envelope and cursor shape** | `data`/`meta` keys, end-of-list signal, `limit` range | Changing the `data` or `meta` key, removing `meta`, changing the end-of-list signal, narrowing the `limit` range, returning `204` where a body used to be returned | A new `meta` field; a new resource field; a new cursor endpoint |
| **Error codes** (machine-readable `error` codes and their HTTP status) | The registry of codes and statuses | Renaming/removing a code, changing the status of an existing code, reusing a code on an already-existing condition, deriving the code from a PHP class name instead of the registry | A new code on a **new** condition; a new value on an explicitly open `reason` field; a new header on failure |
| **Published migrations and the tables they create** | Table names (`table_names` map) and columns observable through the public API | Renaming a table or an observable column, removing a column, changing a column's type, a migration requiring manual consumer intervention, changing the primary-key shape | A new migration adding a nullable column or an index; a new table; a new `table_names` entry paired with a model |
| **Generator stubs** (`packages/core/stubs/**`) | The stub filename and the contract it generates (class name, required-method signatures); comments/formatting are not public | Removing/renaming a stub file, changing the generated contract, changing the generation target directory | A new stub; a new optional block in generated code; comment/formatting changes |
| **Publish tags** | The tag name and its publish target path | Renaming/removing a tag, changing its target path, turning a publishable resource unpublishable | A new tag; a new file inside an existing tag |
| **Artisan commands** | Command name, required arguments, declared options | Renaming/removing a command, removing/renaming an option, turning an option into a required argument, changing what an existing option means | A new command; a new optional option; a new default for a previously-required-value option |
| **Enums and their backed values** | Case values, and the closed-vs-extensible flag (see [Enum openness](#enum-openness)) | Removing a case, changing a backed value, renaming a case, **adding a case to a closed enum**, flipping extensible → closed | Adding a case to an **extensible** enum; a new enum implementing `GrantableAction` with prefixed values |
| **Extension points** (driver axes, pipeline positions) | Mechanism, hookup method, unknown-value behaviour, anchor/position number | Removing an axis, changing its mechanism, replacing fail-loud with silent degradation, changing an anchor or position number on a declared pipe slot, removing a core pipe that serves as an anchor | A new axis; a new declared position; a new free number on an existing anchor; a new hookup mechanism added alongside the old one |
| **Exceptions** (`Chatom\Exceptions\**`) | FQCN and inheritance hierarchy | Renaming/moving a class, changing its parent class (consumers catch by type), removing a class, swapping a domain exception for a framework one | A new exception extending `ChatomException`; a new accessor method; a new value on a `reason` refinement |
| **Middleware** (`chatom.user` alias, `ResolveChatomUser`) | The alias and its resolution contract | Renaming/removing the alias, changing the actor-resolution contract, changing the response status for an unresolved actor | A new alias; new optional behaviour behind a config flag |
| **Public DTOs / value objects** (`SendMessageData`, `PushNotificationData`, `Space`, `ChannelTypeDefinition`, `ExtensionTypeDefinition`) | Properties/methods that appear in public signatures | Removing/renaming a property, narrowing a property's type, a new **required** constructor parameter, reordering constructor parameters | A new optional property with a default; a new fluent method on `Space`; a new channel-type-definition key |
| **Eloquent models** (core, `10`) and the `chatom.models` / `chatom.table_names` map keys | Model FQCNs as substitution points, and map key names | Removing/renaming a map key, changing a model's base class, requiring a consumer model to adopt a new mandatory trait | A new map key paired with a model; a new trait applied by default; a new non-mandatory scope |
| **Package identity** (composer name, PHP namespace, ServiceProvider FQCNs, PHP/Laravel floor) | Everything a `composer require` and provider discovery depend on | Renaming the package or namespace, changing a provider FQCN, **raising** the PHP or Laravel floor, dropping a subpackage | Extending the supported version range **upward** (a new Laravel/PHP major); a new subpackage; a new alias provider alongside the old one |
| **Declared test surface** (Null/fake infrastructure implementations shipped for testing) | FQCN and the declared "works with no external infrastructure" behaviour | Removing a Null implementation, changing its behaviour from silent pass-through to failure, moving it into a feature package | A new Null implementation for a new axis; a new `Testing/`-namespace fake in a feature package |

::: warning "Public by default" is a rejected position
An element with no explicit `@api`/`@internal` marker is treated as `@internal`. The reverse default — "unmarked means public" — would turn every forgotten `public` method into an obligation and is exactly the mechanism by which internals silently become contract. See the [public API snapshot](/reference/api-snapshot) for how this marking is enforced.
:::

## Deprecation policy

**Window: at least one MINOR release between announcing a deprecation and removing it; removal only ships in a MAJOR.** A deprecation is only considered *announced* once all four of the following are true — missing any one means the removal is an unannounced breaking change:

| Requirement | Where | 
| --- | --- |
| `@deprecated <version announced> <successor, or "no successor">` | The docblock of the element itself (class, method, enum case, config key) |
| A line in `UPGRADING.md` with the announced version, the removal version, and the successor | Repository root |
| For a REST endpoint: `Deprecation` and `Sunset` response headers plus a `Link` header with `rel="deprecation"` | The endpoint's response |
| For an event registry key: the successor key is emitted in parallel throughout the window | `EventRegistry` (both keys present, the old one flagged deprecated) |

**What does *not* count as a deprecation:** silently dropping support; removing something in a MINOR; a CHANGELOG entry with no `@deprecated` marker and no `UPGRADING.md` line; "we mentioned it in the README."

`UPGRADING.md` is required and organized by version: each version's section states what was removed, what replaces it, what the consumer must do by hand, and whether an automated migration path exists.

### Deprecating a config key

Config is the one class of public surface the consumer edits by hand in a published file, so "just remove the key" cannot ship as a package release:

1. **Removing a key** — mark it `@deprecated` in the docblock of the shipped config file, plus an `UPGRADING.md` line; during the window the reader still understands the old key and prefers the new one.
2. **Changing a default's value is breaking.** A consumer on the old published file keeps the old value; a consumer on a freshly published file gets the new one — the same package version behaves differently depending on when the file was published. This is announced as a breaking change with an `UPGRADING.md` entry, never framed as "an improved default."
3. **Renaming an env var is breaking for deployment.** A consumer's `config:cache` is already built with the old variable name, and the old value silently keeps applying.

## Enum openness

Every enum on the public surface carries an explicit flag: **closed** (adding a case is MAJOR — an exhaustive consumer `match` would otherwise throw `UnhandledMatchError` at runtime, or fail to type-check in a generated TS client) or **extensible** (adding a case is MINOR — consumers are expected to handle unknown cases via a default branch).

| Enum | Openness | Why |
| --- | --- | --- |
| `Members\MemberRole` | closed | Every case defines a rank used by the permission matrix; a new case needs a new rank |
| `ChannelTypes\ChannelAction` | closed | New actions are added via a *separate* enum through `GrantableAction`, not by adding a core case |
| `Messages\MessageType` | closed | The type is a wire discriminator and the anti-loop gate input for agent messages |
| `Messages\MessageStatus` | closed | A new case would mean a new axis, not a new value |
| `Messages\DeleteScope` | closed | The two delete scopes are a fixed domain distinction |
| `Attachments\AttachmentType` | closed | The value reaches the wire and validation (`allowed_types`) |
| `Webhooks\WebhookEvent` | extensible | Its composition is derived from the event registry, and a new registry key is additive; subscriptions are opt-in by key list |
| `Ranking\ForumFeedSort`, `Search\ForumSearchSort` | extensible | Values arrive as a query parameter; a new sort order doesn't remove existing ones |
| `Subscriptions\ForumSubscriptionLevel` | closed | Levels are ordered and used as a notification threshold |
| `Subscriptions\ForumSubscriptionTarget` | closed | The target is a schema-level relation shape, not a wire value |
| `Taxonomy\ForumTagType` | extensible | A tag-type classifier; a new type doesn't change existing behaviour |

**Consumer obligation on an extensible enum:** parsing must include a default branch; an exhaustive `match` with no `default` against an extensible enum is a consumer bug, not a package breaking change. The reverse holds for closed enums: consumers are entitled to write an exhaustive match, which is exactly why adding a case there is MAJOR.

## Behavioural changes the snapshot can't catch

A signature snapshot cannot see everything. The following classes of change are named explicitly, together with how each is otherwise compensated for — because a rule that can't be turned into a check must at least say so honestly.

| Behavioural change | Class | Why the snapshot misses it | Compensated by |
| --- | --- | --- | --- |
| Tightened authorization (a request that used to succeed now gets `403`) | MAJOR | Signatures don't change | Grant-matrix/role-rank test suite, `UPGRADING.md` entry |
| HTTP status changed while the error code stays the same | MAJOR | The status lives in the error-code registry, not in a PHP signature | The error registry is snapshotted as data, plus a response test |
| Config-key default value changed | MAJOR | The value lives in the shipped file, not a signature | Config-surface snapshot includes default values |
| `ShouldDispatchAfterCommit` removed from an event | MAJOR | The interface is visible to the snapshot, but the consequence (event fired from a rolled-back transaction) is not | Interface-declaration sweep plus an `EventNotDispatchedOnRollback` test |
| Pipeline pipe order changed while composition stays the same | MAJOR | Configuration composition is unchanged | Deterministic-order test with two packages installed, `POSITION` constants in the snapshot |
| Fail-loud replaced with silent degradation at an extension point | MAJOR | The exception isn't part of the method signature | "Unknown axis value throws" test per axis |
| Delivery guarantee changed (e.g. broadcast becomes synchronous) | MAJOR | The `void` return type doesn't change | Guarantee tests per axis |
| Human-readable error `message` text changed | PATCH | — | `message` is explicitly declared not part of the contract |

**Honestly, some of this list is not machine-checked at all** — no test proves authorization wasn't tightened somewhere untested. The compensation is two concrete things, not "review instead of a test": (1) the grant matrix itself is snapshotted as data, so a change to the matrix does turn red; (2) every behavioural change in this list requires an `UPGRADING.md` entry, and its absence is treated as a release defect.

## Other policy notes

- **Illuminate types in public signatures are accepted, but bound by name to framework *contracts*, not implementations** — `Illuminate\Contracts\Pagination\CursorPaginator` for feeds, `Illuminate\Support\Collection` for bounded sets, `Illuminate\Database\Eloquent\Model` only where the subject genuinely is a domain model. A bare `mixed` or an unparametrized `Collection` in a public return is not allowed. One consequence follows directly: **a breaking change in Illuminate itself, in a type chatom exposes, is inherited as a chatom MAJOR** — that's the price of the binding, named plainly. Changing the FQCN of a returned type is itself MAJOR (the snapshot canonizes the FQCN, not the short name); extending the supported Laravel range upward is MINOR, raising the floor is MAJOR.
- **Channel identifiers are stable for the lifetime of the resource.** Changing the id of an already-existing channel is a breaking data change, not just a release concern, and is disallowed outright. For **direct** channels specifically: the id's predictability (today computed by hashing the sorted participant pair) is **not** part of the public contract — a client receives the id as the response to "create or open a direct channel" and must not compute it itself. That leaves room to change the deduplication algorithm (e.g. move to a separate hash column) as a schema change, not a breaking surface change — provided predictability was never promised in the first place.
- **Subpackages version in lockstep.** Core and all feature packages ship under a single version number; a feature package's constraint on core (and on siblings) is `self.version`. A MAJOR in core is a MAJOR release for every package, even packages with no breaking change of their own (their CHANGELOG carries version bumps with no content for them) — but consumers can never end up with an incompatible core/feature-package pairing, since composer won't build one.
- **Live-surface rule.** An element with no read or emission point in the code *and* no test is not public, does not enter the API snapshot, and removing it is not a breaking change — even if it is `public` in visibility, and even if a prior contract listed it with a deferred status. A consumer can still see and rely on such an element (it's `public`), but the package owes it no compatibility guarantee; the only protection is an `@internal` marker plus documentation stating it is not part of the contract. Anything left with this status is expected to resolve — kept (with a read point and a test) or dropped — before `1.0.0`; anything still undecided at that point enters the snapshot by default, after which removing it does cost a MAJOR.

## See also

- [Public surface](/reference/public-surface) — the frozen inventory of contracts, facade proxies, and public classes this policy classifies.
- [API snapshot](/reference/api-snapshot) — the mechanical enforcement (signature canonicalization, arch tests) behind these rules.
- [Config schema reference](/reference/config-schema) — the config keys, defaults and env vars covered by the config-key rules above.
- [REST wire reference](/reference/rest-wire) — routes, envelope, cursor pagination and error codes covered by the REST rules above.
- [Events wire reference](/reference/events-wire) — the event registry, envelope and payload rules covered above.
