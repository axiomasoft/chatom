---
title: Core boundary
description: The 1.0 criterion for core and independently delivered feature packages.
outline: [2, 3]
---

# Core boundary

Core is the protocol, safety envelope and base chat domain. It defines how plugins connect and execute safely and owns actor, space, channel, member, message and document vocabulary. It does not know which optional products exist. [ADR-0006](/architecture/adr/0006-package-boundary-1-0) is the accepted boundary decision; the 2026-10-09 audit's D1–D3 single-package decisions are superseded.

## The boundary criterion

A feature is a package when **A** holds and at least one of **B1–B3** holds:

- **A:** core is meaningful and works without it, including for a consumer who never installs it.
- **B1:** it owns durable artifacts: tables, routes, commands, a configuration root or frontend.
- **B2:** it requires a dependency or PHP extension not required by core.
- **B3:** it owns a security surface, such as upload, egress or external-binary execution.

Core retains **K1**, correctness/security required for every write; **K2**, common vocabulary or SPI for at least two packages; and **K3**, core ports and drivers without extra dependencies or independent artifacts. This criterion is the only basis for reconsidering a boundary; a different result requires a new fact.

| Feature | Address | Reason |
| --- | --- | --- |
| Attachments | `packages/attachments` | Optional upload pipeline, table, routes, sweep, config, JS and upload security; `ext-fileinfo`/`ext-ctype` |
| Poll | `packages/poll` | Optional node, tables, frontend and tally rebuilder |
| Voice message | `packages/voice-message` | Optional node/config/frontend, `symfony/process`, `ext-fileinfo`, external `ffprobe` execution |
| Webhooks | `packages/webhooks` | Optional endpoints/deliveries, commands/config, `ext-curl`, egress/SSRF security; no JS |
| Forum | `packages/forum` | Optional bounded context with tables, routes, command, config, frontend and its default space |
| Testkit | `packages/testkit` (dev) | Contract suites and harness with development-only testing dependencies |
| Broadcasting, presence, search | Core | K3: built-in Echo/Redis broadcast, cache/Redis presence, database search and null drivers have no extra package dependency or independent artifacts |
| Agents | Core | K2: shared extension protocol; provider integrations can be future packages |
| REST (`Http`) | Core | Core transport with route opt-out |

Composer/npm identities, namespaces and plugin IDs are listed in the [package map](/architecture/adr/0006-package-boundary-1-0#package-map) and [package structure](/architecture/structure#package-composition). Future dependency-bearing drivers use `chatom-<kind>-<engine>`; future comments, Filament and agent-provider integrations are outside this extraction.

## What remains in core

The complete `packages/core/src` module list is Actors, Agents, Attributes, Audit, Authorization, Broadcasting, Capabilities, Channels, Configuration, Diagnostics, Documents, Errors, Events, Facades, Http, Internal, Members, Mentions, Messages, Notifications, Operations, Outbox, Pins, Plugins, Presence, Reactions, ReadState, Realtime, Repair, Retention, Schema, Search, Spaces, Storage, Support and Telemetry. These modules are not renamed or moved during extraction.

Core owns operation compilation and execution, authorization under lock, receipts, outbox intent and relay, schema protocols, capabilities and typed extension points. Optional packages own their domain data and delivery implementations. Webhooks, for example, owns endpoint/delivery persistence and HTTP retry work; core owns the transactional outbox protocol it consumes.

## Plugin dependency edges

Dependencies are an acyclic Composer graph, not a fixed list of permitted siblings. Runtime imports use only `#[Api]`/`#[Spi]` types of packages in `require`; tests additionally use public types in `require-dev`. Core requires no feature package. Another package's `\Internal\` types are forbidden everywhere.

`suggest` never creates an import right. Voice-message uses core's `MessageFileSource` for files; voice-message and forum test upload through attachments in `require-dev`. A future forum → comments dependency is valid when declared in `require`. Schema `dependsOn()` follows required components, and code does not name another package's plugin ID except in composition tests. See [ADR-0007](/architecture/adr/0007-package-dependency-graph) for the full rules and `PackageGraphTest` enforcement.

## Operation pipelines as an open seam

Every business-state change uses an operation pipeline with fixed phases from Prepare through AfterCommit. Extensions register typed stages and operations through `PluginRegistrar`. A contributed stage can participate in Authorize, Validate, Project, Record or AfterCommit; it does not replace Persist. Compilation requires exactly one Persist and the owner's Reauthorize under lock.

Required work after commit is recorded before commit, either by Project/Record in the transaction or through a durable outbox consumer. AfterCommit is best-effort. Queries use ports, writes use operations and events report facts; an event is not a substitute for a command or query.

[ADR-0005](/architecture/adr/0005-operation-facts-at-package-seams) now requires immutable seams: `PersistedMessage`/`CompletedMessage`, bounded snapshot/view ports and typed owner operations. Model-valued legacy facts are host-only deprecated compatibility. First-party companion packages neither hydrate nor query through foreign ORM models. The closed query exceptions (`ChannelListingScope`, `MessageListingScope`, `MessageStreamAggregates`) accept a caller-owned framework query for bounded owner predicates/aggregates; they return no foreign rows/models or unbounded ID lists.

Reactions, Pins and Mentions remain measured parts of the base chat domain. Core is a small protocol kernel plus that agreed domain in one distribution, not a promise to ship only a physically minimal kernel.

## Data and lifecycle boundaries

A package owns its tables, schema steps and projections. Extensions of a core entity use companion tables; no package alters another component's columns, indexes, triggers or foreign keys, or writes another owner's rows except through its operation/port. Foreign keys target declared dependencies within one space.

Installation registers a feature through its provider; capabilities govern space availability. Disabling discovery or the plugin keeps its data. Removing code keeps its data. Explicit uninstall removes data while step classes are still installed and registered. The schema registry tracks retained components as `unregistered` and prevents uninstall when dependent components remain. [ADR-0008](/architecture/adr/0008-data-extension-and-component-lifecycle) defines the complete lifecycle.

## Residual core vocabulary

Core may declare a generic delivery-eligibility flag without owning a webhook delivery implementation. Ownership and package-boundary gates guard such vocabulary and prevent optional feature code from leaking back into core. A future extension uses a public contract, capability or typed registrar method; it does not introduce a service locator or inspect another package's configuration.

## Conformance and remaining limits

The audit's 56 recommendations, 25 gates and 57 questions are mapped individually in `tests/Fixtures/Architecture/invariants.json`: selected guarantee, current sources, implementation owners, proof owner, phase gate and canonical positive/negative cases. [ADR-0011](/architecture/adr/0011-core-conformance-contract) records every answer and the evidence/closure protocol. A planned row or a missing required receipt prevents qualification; a prepared checker is not a final verdict.

Adaptations are explicit: core includes the measured base chat domain; dependency-free drivers stay; normalization retains Prepare and Validate; HTTP route groups follow real actor-API consumers. Host-only deprecated ORM adapters remain until the existing released-minor/next-major policy permits removal. First-party packages use the bounded public seams, and an arbitrary host listing policy requires its explicit SQL adapter.

Delivery is at least once with stable identity. A local durable intent is atomic with its mutation; remote audit/search/network effects are eventual and may repeat. Presence, typing and UI-refresh hints remain best effort. Populated-space identity moves, a kernel-only distribution, a Forum React adapter, speculative route scopes and a new calendar support SLA are outside the selected guarantees. Performance observations still marked inconclusive and final consumer/server qualification remain limitations until actual receipts close their registry rows.

The package-graph allowance ceiling is frozen at zero after migration. Replacing today's scanner snapshot cannot widen it; an intentional boundary change requires an explicit contract decision. Final closure additionally requires a single independent phase review or its bounded `corrected_after` chain, with the raw verdict preserved and all final required proofs rerun on the accepted source SHA.

## See also

- [Package structure](/architecture/structure)
- [Layer dependency rules](/architecture/layering-rules)
- [Design philosophy](/architecture/philosophy)
- [Versioning and publishing](/architecture/adr/0009-versioning-and-publishing)
