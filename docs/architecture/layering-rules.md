---
title: Layer dependency rules
description: Target package graph, public seams, operation boundaries and data ownership for 1.0.
outline: [2, 3]
---

# Layer dependency rules

Dependencies point from consumers to declared public contracts. Core provides the shared protocol and chat domain; features can depend on core and on other required features. Package dependencies are explicit and acyclic. [ADR-0007](/architecture/adr/0007-package-dependency-graph) replaces the earlier sibling/module prohibition.

## Layers and what each is allowed to know

| Layer | Allowed knowledge | Boundary |
| --- | --- | --- |
| Core | Its own modules and declared framework/dependency types | No dependency on optional Chatom packages or a specific host |
| Feature package | Its own implementation and public `#[Api]`/`#[Spi]` types from Composer-required packages | No foreign `\Internal\`, implicit `suggest` edge or foreign config-root reads |
| Package tests | Public types from `require` plus `require-dev` | Foreign `\Internal\` remains forbidden |
| Consumer / host application | Installed packages' public surfaces; implementations of declared host contracts | Packages receive host entities and services through contracts |

## The invariants

1. A runtime edge `A → B` exists exactly when A's Composer `require` names B. `src/` references must follow those edges, including `use`, FQCN strings, `::class` and `class_exists` references. References may also use the package's own namespace, Illuminate/Symfony/PSR and its own Composer dependencies.
2. Cross-package references use only `#[Api]`/`#[Spi]` types. Another package's `\Internal\` namespace is forbidden in both production and test code.
3. The graph is acyclic; core requires no `axiomasoft/*` package.
4. `suggest` grants no import right. Voice-message uses core's `MessageFileSource` SPI rather than importing attachments. Branching on another package's existence through `class_exists` is forbidden.
5. Schema foreign keys target only tables of components listed in `dependsOn()`, within the same space. Component dependencies name only core or Composer-required packages.
6. Code does not name another package's plugin ID, except in composition tests. A neighboring feature is requested through a capability or core SPI.
7. `packages/<slug>/tests` may additionally import public types of packages in `require-dev`. Voice-message and forum use attachments for upload tests this way; that does not establish a runtime edge.

`tests/Arch/PackageGraphTest.php` checks production references against `require` and test references against `require` plus `require-dev`. Module-layout, package-boundary and ownership gates complement it. See the [dependency diagram](/architecture/adr/0007-package-dependency-graph#graph).

A future `forum → comments → core` graph is valid. Forum adds a real comments requirement; it uses comments' public ports. Composer requirements between packages start at `^1.0`; independent package versions replace `self.version` lockstep. See [ADR-0009](/architecture/adr/0009-versioning-and-publishing).

## Allowed mechanisms of extension

| Task | Mechanism | Example |
| --- | --- | --- |
| Change state | `OperationDefinition` and stages | `forum.cast-vote` |
| Query / immediate answer | Contract or `#[Spi(Call)]` port | `Messages::find()`, `MessageReader` |
| Add work to an operation | `StageDefinition` in Authorize, Validate, Project, Record or AfterCommit; never replace Persist | `forum.content-limits` in `message.send` |
| Declare availability in a space | `CapabilityDefinition` | Attachments available in a forum space |
| Supply an extension implementation | Typed `PluginRegistrar` method | `messageFiles()`, `mediaProbe()` |
| Required reaction after commit | Outbox consumer with durable state recorded in its own table in the originating operation's transaction, before commit | Webhook deliveries |
| Best-effort reaction after commit | Declared AfterCommit stage | Local process listeners, typing/presence refresh |
| Add serialized content | Document node | Poll or voice-message |
| Extend core entity data | Owned companion table | Forum topics keyed by `channel_id` |
| Add HTTP endpoints | Typed `routeGroup(RouteContribution)` within mandatory `chatom.api` policy | Forum routes; legacy `routes(string)` remains callable |
| Rebuild a projection | `ProjectionRebuilder` | Forum ranking/search |

Capabilities express space availability; typed registrar methods connect implementations. No service locator is introduced. State changes retain the fixed operation phases, receipts, outbox and reauthorization under lock. Required work after commit is recorded before commit; AfterCommit alone cannot guarantee it.

## Forbidden forms of coupling

- Importing another package's unpublished types or inheriting from a class that is not a declared extension point.
- Sending a query or command through events as RPC.
- Reading another package's configuration root instead of its contract.
- Writing another owner's rows except through that owner's operation/port, or altering foreign tables.
- Cross-space foreign keys or transactions.
- Passing another package's Eloquent model as a substitute for a public port.

The immutable facts in [ADR-0005](/architecture/adr/0005-operation-facts-at-package-seams) replace model-backed first-party paths. `PersistedMessage` carries a `MessageSnapshot` and `CompletedMessage` supplies the completed value. Retained model-valued adapters are host-only deprecated compatibility. Foreign ORM reads, hydration and writes are forbidden throughout feature runtime paths, including Project.

Required configured effects use `IntegrationEvents`/`DeliveryWriter` or the established owner ledger (Webhooks). The atomic promise is local intent; cross-DB/network delivery is eventual, at least once, with stable deduplication identity. Projection repair reconstructs owned derived state and does not redeliver remote effects. Audit decisions D7, D20 and D21 are superseded to this extent; no event supplies command/query authorization.

The documentation detector (A18) checks Chatom FQCN imports/class references in PHP fences and inline code, plus Markdown source links in package docs and author guides. It rejects core and sibling Internal references with a document/line diagnostic. Namespace labels and text output of inspection commands are not executable examples. It does not infer short names, dynamic PHP or dependencies from arbitrary prose.

Data ownership, globally unique logical table names, component dependencies and registry-backed uninstall are specified in [ADR-0008](/architecture/adr/0008-data-extension-and-component-lifecycle). A package can extend another required package with its own companion tables; it cannot modify that package's schema.

## See also

- [Core boundary](/architecture/core-boundary)
- [Package structure](/architecture/structure)
- [Design philosophy](/architecture/philosophy)
