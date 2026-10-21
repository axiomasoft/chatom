---
title: SemVer and deprecation policy
description: What counts as breaking, additive or patch for every class of chatom's public surface, plus the deprecation policy and the honest limits of automated enforcement.
outline: [2, 3]
---

# SemVer and deprecation policy

chatom follows **SemVer 2.0.0**: `MAJOR.MINOR.PATCH`. `MAJOR` is an incompatible change to the public API, `MINOR` is a backward-compatible extension, `PATCH` is a fix that changes neither a signature nor a declared observable behaviour.

::: tip Compatibility boundary
The compatibility promise starts at `1.0.0`. Nothing before it is covered: the `1.0.0-rc.1` build and every earlier change were free to break, and the one documented transition from `1.0.0-rc.1` to `1.0` is in [Upgrading](/upgrade#from-1-0-0-rc-1-to-1-0).
:::

## How to read the classification

**A seam has two sides, and they classify differently.** An interface has a caller (a consumer invokes a method) and, where an extension point exists, an implementer (a consumer writes their own driver, pipe, or repository). Widening a parameter type is additive for the caller and breaking for the implementer; narrowing a return type is the reverse. **An element is classified by its worse side** whenever it has a declared extension point (see [Drivers reference](/reference/drivers) and [Extending chatom](/advanced/extending) for which elements do). An element without a declared extension point — a facade-backed service, a `final readonly` class — has no implementer side, so only the caller side counts.

**Behaviour is part of the contract too.** A signature snapshot hides behavioural change worse than a signature change: a consumer's tests can go red without a single line of their code changing. [Behavioural changes the snapshot can't catch](#behavioural-changes-the-snapshot-cant-catch) lists these explicitly and names what they cost and how they're guarded.

**Parameter names are part of the contract.** Unlike Laravel core (which explicitly excludes parameter names from its BC guarantee), chatom's own code style calls for named-argument calls, so renaming a parameter breaks call sites that follow that style. **Renaming a parameter of a public element is MAJOR.**

## PHP compatibility by layer

SemVer applies from `1.0.0`. Before that boundary the API and SPI may change without compatibility aliases; from that boundary the declared layer rules apply.

The [generated PHP public API](/reference/public-api) is the inventory of classified types and signatures. Applications call Application API interfaces; extension authors implement SPI implement contracts and call SPI call services.

| Layer | Marker | BREAKING (MAJOR) | MINOR |
|:--|:--|:--|:--|
| Application API | `#[Api]` | remove or rename a type, method or parameter (parameter names are API); narrow a parameter; widen a return; remove an enum case; change an error code or category | new type; new method on an `#[Api]` interface (applications do not implement them); trailing parameter with a default; enum case; error code |
| Extension SPI — implement | `#[Spi(kind: IMPLEMENT)]` | **any** new method or abstract method, new parameter (even with a default), new return type, narrowed parameter | a new, separate interface (capability); a new optional interface the core checks with `instanceof` |
| Extension SPI — implement (abstract class) | `#[Spi(kind: IMPLEMENT)]` on an `abstract class`; refines the row above for abstract classes only (the abstract-class row wins there) | new abstract method; changed signature or visibility of a hook (`protected` method subclasses override or call); removed or renamed non-private member | new concrete method; new optional hook with a default body. Name collisions with subclass members are not protected: a subclass that already declares the same name may break, which is the subclass author's risk |
| Extension SPI — call | `#[Spi(kind: CALL)]` | as Api | as Api; separate changelog section |
| Wire | JSON Schema/OpenAPI | incompatible existing representations; see [wire versioning](/reference/wire-versioning) | optional fields, new event types, problem codes and operations |
| Internal | `\Internal\` | no promise | — |
| Testkit contract suites | `Chatom\Testkit\Contracts\*` | see [Testkit](#testkit) | see [Testkit](#testkit) |
| TypeScript exports | package entry points | remove or rename an export, narrow an argument type, widen a return type; see [TypeScript exports](/reference/ts-exports) | new export, optional argument |

Parameter names are part of the PHP contract because callers may use named arguments. Adding a method to an Application API interface is MINOR; adding a method to SPI implement is MAJOR.

Roave must exclude internal namespaces using `#\\Internal\\#` in its baseline. Release-check configuration is tracked separately. Internal symbols carry no compatibility promise and never enter the PHP manifest.

## Testkit

`axiomasoft/chatom-testkit` is a development-only package for plugin authors. Its marked classes are SemVer surfaces and appear in `packages/testkit/resources/contracts/php-api.json`:

- **Independent version.** The testkit and core both start at `1.0.0` and then follow independent SemVer. Compatibility is determined by the declared dependency ranges: the testkit requires `axiomasoft/chatom ^1.0`, and its published npm package has a peer dependency on `@axiomasoft/chatom ^1.0.0`.
- **Contract suites** (`Chatom\Testkit\Contracts\*ContractTestCase`) are `#[Spi(IMPLEMENT)]` abstract classes: plugin tests extend them, so the abstract-class row above applies.
- **Helpers, fixtures, scenarios and exceptions** are `#[Spi(CALL)]`; classification is as for Api. The abstract CALL classes `PackageTestCase` and `AgentScenario` are also extended by plugin tests, so their `protected` hooks and abstract methods follow the abstract-class row: a new abstract method or a changed hook signature is MAJOR.
- **Core Internal.** The testkit may depend on core `\Internal\` types, including in `protected` hook signatures. The Internal type itself carries no promise and never enters the manifest as a declaration; plugin code must not use it directly. A change to such a hook's Internal type follows the hook rule only for the hook's name and arity.
- **Only marked classes are covered.** Unmarked and `\Internal\` testkit types carry no promise. The global helper functions in `functions.php`, `global.php` and `RecoveryFixtures.php` cannot carry an attribute and are not in the manifest; they are test-only conveniences without a compatibility promise.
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

### The rule

In the 1.x line a public element is deprecated in a **MINOR** release and removed no earlier than the next **MAJOR**. At least one MINOR release separates the announcement from the removal. There are no compatibility aliases in 1.0: every rename that happened before `1.0.0` was a clean break, and aliases are not added retroactively. When a later release moves a class, `class_alias` may keep only the previous class name working; it never keeps an old schema, npm package, distribution or stored identity alive.

### What announces a deprecation

A deprecation counts as announced only when every item that applies to the surface exists. A missing item makes the removal an unannounced breaking change.

| Surface | Required |
| --- | --- |
| Any | An entry under `Deprecated` in the `CHANGELOG.md` of the package, naming the successor or "no successor" |
| Any | A section in the [upgrade guide](/upgrade) with the announced version, the removal version and the successor |
| PHP class, method, enum case | `@deprecated <version> <successor>` in the docblock of the element |
| Config key | `@deprecated` in the shipped config file; the reader still understands the old key and prefers the new one during the window |
| REST endpoint | `Deprecation` and `Sunset` response headers and a `Link` header with `rel="deprecation"` |
| Event type | The successor is published alongside the old type; the old representation stays through 1.x. See [wire versioning](/reference/wire-versioning) |
| TypeScript export | `@deprecated` in the TSDoc of the export |

### What does not count

- Silently dropping support.
- Removing something in a MINOR.
- A changelog line with no `@deprecated` marker and no entry in the [upgrade guide](/upgrade).
- A mention in a README.

### Removal checklist

1. The element was announced in an earlier MINOR and the next release is a MAJOR.
2. The [upgrade guide](/upgrade) states what was removed, what replaces it and what the consumer must do by hand.
3. The package `CHANGELOG.md` lists the removal under `Removed`, prefixed `**BREAKING**`.
4. The generated references (`composer docs:sync`, `composer generate:api-reference`) are regenerated.

## Enum cases

PHP enum cases belong to their declared API/SPI layer and appear in the [generated PHP public API](/reference/public-api). For Application API, removing a case is MAJOR and adding a case is MINOR under the layer policy. Applications must account for newly added cases. A backed value also present in a wire schema remains subject to that separately versioned wire contract.

## Behavioural changes the snapshot can't catch

A signature snapshot cannot see everything. The following classes of change are named explicitly, together with how each is otherwise compensated for — because a rule that can't be turned into a check must at least say so honestly.

| Behavioural change | Class | Why the snapshot misses it | Compensated by |
| --- | --- | --- | --- |
| Tightened authorization (a request that used to succeed now gets `403`) | MAJOR | Signatures don't change | Grant-matrix/role-rank test suite, the [upgrade guide](/upgrade) entry |
| HTTP status changed while the error code stays the same | MAJOR | The status lives in the error-code registry, not in a PHP signature | Error-code registry and response tests |
| Config-key default value changed | MAJOR | The value lives in the shipped file, not a signature | Platform config metadata and config behavior tests |
| `ShouldDispatchAfterCommit` removed from an event | MAJOR | The interface is visible to the snapshot, but the consequence (event fired from a rolled-back transaction) is not | Interface-declaration sweep plus an `EventNotDispatchedOnRollback` test |
| Pipeline pipe order changed while composition stays the same | MAJOR | Configuration composition is unchanged | Deterministic-order test with two packages installed, `POSITION` constants in the snapshot |
| Fail-loud replaced with silent degradation at an extension point | MAJOR | The exception isn't part of the method signature | "Unknown axis value throws" test per axis |
| Delivery guarantee changed (e.g. broadcast becomes synchronous) | MAJOR | The `void` return type doesn't change | Guarantee tests per axis |
| Human-readable problem `detail` text changed | PATCH | — | `detail` wording is explicitly outside the machine contract |

These checks are independent of the PHP manifest. The manifest does not prove authorization, config defaults or side-effect behavior; their affected tests and the required the [upgrade guide](/upgrade) entry remain necessary.

## Other policy notes

- **Framework types follow the layer boundary.** Application API signatures may name `Illuminate\Contracts` interfaces; concrete framework implementations are excluded by the classifier, apart from its exact facade/exception inheritance exceptions. SPI may name framework types where its declared contract needs them. Changing a public return FQCN is a compatibility change; extending the supported Laravel range upward is MINOR and raising the floor is MAJOR.
- **Channel identifiers are stable for the lifetime of the resource.** Changing the id of an already-existing channel is a breaking data change, not just a release concern, and is disallowed outright. For **direct** channels specifically: the id's predictability (today computed by hashing the sorted member pair) is **not** part of the public contract — a client receives the id as the response to "create or open a direct channel" and must not compute it itself. That leaves channel to change the deduplication algorithm (e.g. move to a separate hash column) as a schema change, not a breaking surface change — provided predictability was never promised in the first place.
- **Packages follow independent SemVer.** Core, feature packages and testkit all start at `1.0.0`; subsequent versions depend on changes to each package's own supported surface. Feature packages declare `axiomasoft/chatom ^1.0`, and their npm peers declare `@axiomasoft/chatom ^1.0.0`. Compatibility with core and sibling packages is determined by the declared dependency ranges. A core MAJOR does not require a MAJOR of a feature package whose supported surface has no breaking change; using that core release requires a package release whose declared range supports it.
- **Strict classification.** Every production type must be explicitly classified as API/SPI or live in an `Internal` namespace. Missing classification fails the gate; no deferred type is silently promoted to API.


## See also

- [API layers](/reference/api-layers): which types each layer contains, the manifest and the classification gate.
- [Config schema reference](/reference/config-schema) — the config keys, defaults and env vars covered by the config-key rules above.
- [REST wire reference](/reference/rest-wire) — routes, envelope, cursor pagination and error codes covered by the REST rules above.
- [Events wire reference](/reference/events-wire) — the event registry, envelope and payload rules covered above.
- [Wire versioning](/reference/wire-versioning) — additive changes, major event representations and webhook/problem compatibility.
