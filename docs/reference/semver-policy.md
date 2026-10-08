---
title: SemVer policy
description: What counts as breaking, additive or patch for every class of chatom's public surface, plus the deprecation policy and the honest limits of automated enforcement.
outline: [2, 3]
---

# SemVer policy

chatom follows **SemVer 2.0.0**: `MAJOR.MINOR.PATCH`. `MAJOR` is an incompatible change to the public API, `MINOR` is a backward-compatible extension, `PATCH` is a fix that changes neither a signature nor a declared observable behaviour.

::: tip Compatibility boundary
The compatibility promise starts at `1.0.0-rc.1`, including the release-candidate series. Earlier interim SPI changes did not require compatibility aliases.
:::

## How to read the classification

**A seam has two sides, and they classify differently.** An interface has a caller (a consumer invokes a method) and, where an extension point exists, an implementer (a consumer writes their own driver, pipe, or repository). Widening a parameter type is additive for the caller and breaking for the implementer; narrowing a return type is the reverse. **An element is classified by its worse side** whenever it has a declared extension point (see [Drivers reference](/reference/drivers) and [Extending chatom](/advanced/extending) for which elements do). An element without a declared extension point — a facade-backed service, a `final readonly` class — has no implementer side, so only the caller side counts.

**Behaviour is part of the contract too.** A signature snapshot hides behavioural change worse than a signature change: a consumer's tests can go red without a single line of their code changing. [Behavioural changes the snapshot can't catch](#behavioural-changes-the-snapshot-cant-catch) lists these explicitly and names what they cost and how they're guarded.

**Parameter names are part of the contract.** Unlike Laravel core (which explicitly excludes parameter names from its BC guarantee), chatom's own code style calls for named-argument calls, so renaming a parameter breaks call sites that follow that style. **Renaming a parameter of a public element is MAJOR.**

## PHP compatibility by layer

SemVer applies from `1.0.0-rc.1`. Before that boundary interim SPI may change without compatibility aliases; from that boundary the declared layer rules apply.

The [generated PHP public API](/reference/public-api) is the inventory of classified types and signatures. Applications call Application API interfaces; extension authors implement SPI implement contracts and call SPI call services.

| Layer | Marker | BREAKING (MAJOR) | MINOR |
|:--|:--|:--|:--|
| Application API | `#[Api]` | remove or rename a type, method or parameter (parameter names are API); narrow a parameter; widen a return; remove an enum case; change an error code or category | new type; new method on an `#[Api]` interface (applications do not implement them); trailing parameter with a default; enum case; error code |
| Extension SPI — implement | `#[Spi(kind: IMPLEMENT)]` | **any** new method or abstract method, new parameter (even with a default), new return type, narrowed parameter | a new, separate interface (capability); a new optional interface the core checks with `instanceof` |
| Extension SPI — implement (abstract class) | `#[Spi(kind: IMPLEMENT)]` on an `abstract class`; refines the row above for abstract classes only (the abstract-class row wins there) | new abstract method; changed signature or visibility of a hook (`protected` method subclasses override or call); removed or renamed non-private member | new concrete method; new optional hook with a default body. Name collisions with subclass members are not protected: a subclass that already declares the same name may break, which is the subclass author's risk |
| Extension SPI — call | `#[Spi(kind: CALL)]` | as Api | as Api; separate changelog section |
| Wire | JSON Schema/OpenAPI | incompatible existing representations; see [wire versioning](/reference/wire-versioning) | optional fields, new event types, problem codes and operations |
| Internal | `\Internal\` | no promise | — |

Parameter names are part of the PHP contract because callers may use named arguments. Adding a method to an Application API interface is MINOR; adding a method to SPI implement is MAJOR.

Roave must exclude internal namespaces using `#\\Internal\\#` in its baseline. Release-check configuration is tracked separately. Internal symbols carry no compatibility promise and never enter the PHP manifest.

## Testkit

`axiomasoft/chatom-testkit` is a development-only package for plugin authors. Its marked classes are SemVer surfaces and appear in `packages/testkit/resources/contracts/php-api.json`:

- **Lockstep version.** The testkit is released with the same version as the core (`self.version`); a testkit release never targets a different core line.
- **Contract suites** (`Chatom\Testkit\Contracts\*ContractTestCase`) are `#[Spi(IMPLEMENT)]` abstract classes: plugin tests extend them, so the abstract-class row above applies.
- **Helpers, fixtures, scenarios and exceptions** are `#[Spi(CALL)]`; classification is as for Api. The abstract CALL classes `PackageTestCase` and `AgentScenario` are also extended by plugin tests, so their `protected` hooks and abstract methods follow the abstract-class row: a new abstract method or a changed hook signature is MAJOR.
- **Core Internal.** The testkit may depend on core `\Internal\` types, including in a few `protected` hook signatures (for example `PluginContractTestCase::graph()`), because the two are versioned in lockstep. The Internal type itself carries no promise and never enters the manifest as a declaration; plugin code must not use it directly. A change to such a hook's Internal type follows the hook rule only for the hook's name and arity.
- **Only marked classes are covered.** Unmarked and `\Internal\` testkit types carry no promise. The global helper functions in `functions.php`, `global.php`, `RecoveryFixtures.php` and `Fixtures/ViewerProjectionFixtures.php` cannot carry an attribute and are not in the manifest; they are test-only conveniences without a compatibility promise.
- **New contract tests.** Adding an assertion to a contract suite is MINOR only when it enforces an already documented requirement (the release note links the documentation). A new obligation on plugins is MAJOR, or ships as a separate opt-in suite.

## Other compatibility surfaces

| Surface | Breaking (MAJOR) | Additive (MINOR) |
| --- | --- | --- |
| Package identity | Renaming a Composer package or provider; raising the PHP/Laravel floor | New package or extending the supported version range upward |
| Config | Renaming/removing a key or env var; changing a default value or type | New key with an inline default at its reader |
| Published schema | Removing/renaming an observable table or column; changing its type; requiring manual migration | New nullable column, index, table or migration |
| Publish tags and commands | Removing/renaming a tag, command or option; changing a target path or existing option meaning | New tag, command or optional option |
| Extension registration | Removing a declared hookup; changing its anchor or replacing fail-loud behavior with silent degradation | New declared hookup or capability interface |
| Wire | Changes to existing field types, meanings, paths, statuses or required delivery contracts | Optional fields, new types, codes and operations under [wire versioning](/reference/wire-versioning) |

## Deprecation policy

**Window: at least one MINOR release between announcing a deprecation and removing it; removal only ships in a MAJOR.** A deprecation is only considered *announced* once all four of the following are true — missing any one means the removal is an unannounced breaking change:

| Requirement | Where | 
| --- | --- |
| `@deprecated <version announced> <successor, or "no successor">` | The docblock of the element itself (class, method, enum case, config key) |
| A line in `UPGRADING.md` with the announced version, the removal version, and the successor | Repository root |
| For a REST endpoint: `Deprecation` and `Sunset` response headers plus a `Link` header with `rel="deprecation"` | The endpoint's response |
| For an event type: publish the successor alongside the old type, retaining the old representation throughout 1.x | Future first-v2 dual-publication mechanism; see [wire versioning](/reference/wire-versioning#event-representations) |

**What does *not* count as a deprecation:** silently dropping support; removing something in a MINOR; a CHANGELOG entry with no `@deprecated` marker and no `UPGRADING.md` line; "we mentioned it in the README."

`UPGRADING.md` is required and organized by version: each version's section states what was removed, what replaces it, what the consumer must do by hand, and whether an automated migration path exists.

### Deprecating a config key

Config is the one class of public surface the consumer edits by hand in a published file, so "just remove the key" cannot ship as a package release:

1. **Removing a key** — mark it `@deprecated` in the docblock of the shipped config file, plus an `UPGRADING.md` line; during the window the reader still understands the old key and prefers the new one.
2. **Changing a default's value is breaking.** A consumer on the old published file keeps the old value; a consumer on a freshly published file gets the new one — the same package version behaves differently depending on when the file was published. This is announced as a breaking change with an `UPGRADING.md` entry, never framed as "an improved default."
3. **Renaming an env var is breaking for deployment.** A consumer's `config:cache` is already built with the old variable name, and the old value silently keeps applying.

## Enum cases

PHP enum cases belong to their declared API/SPI layer and appear in the [generated PHP public API](/reference/public-api). For Application API, removing a case is MAJOR and adding a case is MINOR under the layer policy. Applications must account for newly added cases. A backed value also present in a wire schema remains subject to that separately versioned wire contract.

## Behavioural changes the snapshot can't catch

A signature snapshot cannot see everything. The following classes of change are named explicitly, together with how each is otherwise compensated for — because a rule that can't be turned into a check must at least say so honestly.

| Behavioural change | Class | Why the snapshot misses it | Compensated by |
| --- | --- | --- | --- |
| Tightened authorization (a request that used to succeed now gets `403`) | MAJOR | Signatures don't change | Grant-matrix/role-rank test suite, `UPGRADING.md` entry |
| HTTP status changed while the error code stays the same | MAJOR | The status lives in the error-code registry, not in a PHP signature | Error-code registry and response tests |
| Config-key default value changed | MAJOR | The value lives in the shipped file, not a signature | Platform config metadata and config behavior tests |
| `ShouldDispatchAfterCommit` removed from an event | MAJOR | The interface is visible to the snapshot, but the consequence (event fired from a rolled-back transaction) is not | Interface-declaration sweep plus an `EventNotDispatchedOnRollback` test |
| Pipeline pipe order changed while composition stays the same | MAJOR | Configuration composition is unchanged | Deterministic-order test with two packages installed, `POSITION` constants in the snapshot |
| Fail-loud replaced with silent degradation at an extension point | MAJOR | The exception isn't part of the method signature | "Unknown axis value throws" test per axis |
| Delivery guarantee changed (e.g. broadcast becomes synchronous) | MAJOR | The `void` return type doesn't change | Guarantee tests per axis |
| Human-readable problem `detail` text changed | PATCH | — | `detail` wording is explicitly outside the machine contract |

These checks are independent of the PHP manifest. The manifest does not prove authorization, config defaults or side-effect behavior; their affected tests and the required `UPGRADING.md` entry remain necessary.

## Other policy notes

- **Framework types follow the layer boundary.** Application API signatures may name `Illuminate\Contracts` interfaces; concrete framework implementations are excluded by the classifier, apart from its exact facade/exception inheritance exceptions. SPI may name framework types where its declared contract needs them. Changing a public return FQCN is a compatibility change; extending the supported Laravel range upward is MINOR and raising the floor is MAJOR.
- **Channel identifiers are stable for the lifetime of the resource.** Changing the id of an already-existing channel is a breaking data change, not just a release concern, and is disallowed outright. For **direct** channels specifically: the id's predictability (today computed by hashing the sorted member pair) is **not** part of the public contract — a client receives the id as the response to "create or open a direct channel" and must not compute it itself. That leaves channel to change the deduplication algorithm (e.g. move to a separate hash column) as a schema change, not a breaking surface change — provided predictability was never promised in the first place.
- **Subpackages version in lockstep.** Core and all feature packages ship under a single version number; a feature package's constraint on core (and on siblings) is `self.version`. A MAJOR in core is a MAJOR release for every package, even packages with no breaking change of their own (their CHANGELOG carries version bumps with no content for them) — but consumers can never end up with an incompatible core/feature-package pairing, since composer won't build one.
- **Strict classification.** Every production type must be explicitly classified as API/SPI or live in an `Internal` namespace. Missing classification fails the gate; no deferred type is silently promoted to API.


## See also

- [Public surface](/reference/public-surface) — the frozen inventory of contracts, facade proxies, and public classes this policy classifies.
- [API snapshot](/reference/api-snapshot) — the mechanical enforcement (signature canonicalization, arch tests) behind these rules.
- [Config schema reference](/reference/config-schema) — the config keys, defaults and env vars covered by the config-key rules above.
- [REST wire reference](/reference/rest-wire) — routes, envelope, cursor pagination and error codes covered by the REST rules above.
- [Events wire reference](/reference/events-wire) — the event registry, envelope and payload rules covered above.
- [Wire versioning](/reference/wire-versioning) — additive changes, major event representations and webhook/problem compatibility.
