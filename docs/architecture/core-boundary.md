---
title: Core boundary
description: What belongs in the chatom core versus a companion package or the consumer application, and the tests that decide it.
outline: [2, 3]
---

# Core boundary

chatom's core is deliberately small. This page explains which modules live in the core package, which live in optional companion packages, and the reasoning that assigns each one — so that when you're deciding where a new class or a customization belongs, you can apply the same tests the package itself was built with.

The engine package is `axiomasoft/chatom` in `packages/core`. Attachments, webhooks, broadcasting, presence and search are separate packages. Core owns the transactional outbox mechanism, its table and relay command. Webhooks owns endpoint and delivery tables and queue/HTTP delivery; broadcasting owns realtime listeners. The push package is retired; its contract and null driver remain in core.

## The three possible addresses

Every module of the domain gets exactly one address:

- **Core** — the module stays in the core package entirely.
- **Companion package** — the module moves out entirely; nothing of it remains in the core.
- **Contract + null implementation in the core → companion package** — only the *declared driver axis* stays in the core (an interface plus an infrastructure-free default implementation); the real implementation and its domain move to a companion package.

### When a contract stays in the core

A contract stays in the core exactly when it is a declared **driver type** of the `ChatManager` registry — i.e. its name is a key under `chatom.drivers.*`. There are five such axes: `broadcast`, `storage`, `push`, `search`, `presence`. Along with the contract, the core keeps an implementation that requires **no external infrastructure** (a `Null*` driver for broadcast/storage/push/search, an in-memory store for presence), so that `chatom.drivers.*` resolves correctly with zero companion packages installed. Everything else that touches the same domain — services, models, tables, routes, resources, requests, events, commands, pipes — moves out.

Domain-specific contracts such as the attachment probe and attachment store repository move out with their domain. Generic extension contracts, including the outbox consumer and the temporary contribution interfaces below, remain in core as mechanisms that companions implement.

## Three tests for "does this belong in the core"

A module's address is decided by three tests, applied together:

1. **Deletion test.** Does an L0 consumer (comments on an arbitrary entity) lose anything meaningful if the module is removed? If the answer is "nothing," the module is a candidate to move out.
2. **External-infrastructure test.** Does the module require infrastructure the core itself doesn't need — a queue, an outbound HTTP client, a file disk, Redis, an external search engine? If yes, that's a strong signal it belongs in a companion package behind a driver contract.
3. **Counter-test: is the module itself a point of extension?** Some modules — spaces, channel types, the send pipeline, the nodes framework, id strategies, viewer projection — are not domain features that could move out; they *are* the mechanism other packages extend through. A mechanism of extension cannot live in an optional package, because then the thing that depends on it (a forum, say) would have nothing to extend.

## Module map

Core owns channel tables (channels, members, messages, reactions, mentions and pins), plus receipts, audit records, revisions and the outbox. Attachments owns its table; webhooks owns endpoint and delivery tables. Space-specific schemas use the same ownership boundary through registered schema contributors.

| Module | Address | Why |
| --- | --- | --- |
| channel (channels, membership, messages) | Core | Deletion test fails at step one — delete this and you've deleted the subject. No external infrastructure; there is no seam between this module and the core, because this module *is* the core |
| Read-state | Core | "Read" is state of a member in a channel, not external I/O; it adds columns to the members table rather than a table of its own. A comments-only consumer simply never touches the cursor — the cost is opt-out via a space feature flag, not an extraction |
| Reactions | Core | Present in essentially every comparable system; extracting it would produce a package everyone installs anyway. Its denormalized aggregate lives on the message row, so extraction would mean cross-package writes into someone else's table |
| Mentions | Core | No external dependency (database only); a mention is parsed out of message content by the same pipeline that processes the text itself — there's no seam between the two |
| Pins | Core | No external infrastructure; extracting it for one table's worth of behaviour isn't worth a whole package. Peripherality is handled by a space feature flag, not by address |
| Attachments | Contract + null in core → companion package | All three tests fire: comments without files are meaningful, the module pulls in a filesystem/S3 dependency, and the seam is already designed. The core keeps the storage driver contract and its null implementation; generic message contributions and schema contributors connect the package to the core |
| Presence / typing | Contract + null in core → companion package | The feed reads fine without "who's online"; the module pulls in Redis or cache; the seam is already declared |
| Search | Contract + null in core → companion package | The base scenario works without search; production-grade search pulls in an external engine |
| Outbox | Core | Records event intent on the space connection, expands registered consumers in the same transaction and finishes `fanned` or `settled`; core-only writes settle without external I/O |
| Webhooks | Companion package | Owns endpoint/delivery state, retry jobs and outbound HTTP; consumes core outbox records through `OutboxConsumer` |
| Broadcast | Contract + null in core → companion package (broadcasting) | Comments work without realtime; a real broadcast driver pulls in Reverb, Pusher or Redis |
| Spaces | Core | Counter-test: this module is itself the extension point other packages build on (a forum space provider is a real, working consumer of it). The mechanism of extension cannot live outside the core |
| Channel types | Core | Counter-test: the channel-type registry is a declared extension point; operation stages that read it express a channel-type rule, not external I/O |
| Operation pipelines | Core | The compiler and runner are the seam feature packages use to contribute stages around mandatory core stages |
| Extensions framework | Core | Optional document nodes (polls, voice notes) are built on this framework; extracting the mechanism itself would leave the core without the very thing it's extended through |
| Content / document | Core | Extensions live *inside* the document (as custom nodes), so moving the document representation out would drag the nodes framework with it. A plaintext mode remains an option at the bottom of the pyramid |
| Id strategies | Core | A declared extension point that determines the key shape of every table, including space tables — moving it out would make the core's own schema depend on an optional package |
| Viewer projection | Core | A declared seam (`ProvidesViewerProjection`) implemented by extension handlers; per-viewer fields are part of the core's own wire format |

## The five driver axes

`broadcast`, `storage`, `push`, `search`, `presence` remain in the core purely as configuration axes: a contract plus an infrastructure-free default. After a companion package for one of these is installed, the core itself never calls the real driver directly — it only exposes the axis as configuration, resolved through `ChatManager`.

Core-only uses null broadcast/storage/push/search drivers and an in-memory presence store. Installing a companion can register a real default through `LegacyRegistration`; explicitly selected drivers remain authoritative. The outbox does not need a queue or outbound HTTP to record and settle intent.

## Companion packages

| Package (working role) | What it carries |
| --- | --- |
| Attachments | Attachment model, service, storage repository, upload endpoint, `Flysystem`-backed storage driver |
| Presence | Presence and typing services, cache- and Redis-backed stores, presence/typing endpoints |
| Search | Message search service, database-backed search driver, search endpoint |
| Webhooks | Webhook endpoints/deliveries, fanout consumer, HTTP delivery and retry jobs |
| Broadcasting | Broadcast event listeners and realtime driver |

Webhooks provides at-least-once delivery; broadcasting provides realtime dispatch after commit. They are independently installable consumers of core events. The core outbox relay claims open intent on the space connection (using `SKIP LOCKED` on PostgreSQL) and completes registered fanout in the claim transaction. A core-only install settles intent with no delivery work.

Companion packages that add a **domain** rather than infrastructure (a forum, polls, voice messages) are the proof that extensibility actually works: they are built entirely from the core's public surface — its contracts, its facade and its declared extension points (spaces, channel types, the pipeline, the nodes framework, id strategies) — never from its internals.

## Plugin dependency edges

A plugin's `PluginManifest::$requires` is the contract form of its Composer dependency. The graph compiler refuses a missing
or disabled requirement (`PLUGIN_REQUIRES_MISSING`, `PLUGIN_REQUIRES_DISABLED`), and the package gate refuses a Composer
edge that is not on this list. The rule has three edges:

| Edge | Why | Surface it may use |
| --- | --- | --- |
| `companion → core` | Every plugin builds on the engine | `#[Spi]` and `#[Api]` types of `axiomasoft/chatom` |
| `voice-message → attachments` | A voice-message is an uploaded file with a duration probe | `#[Spi]` and `#[Api]` types of `axiomasoft/chatom-attachments` |
| `forum → attachments` (D04) | Forum posts keep their files in the forum space through the attachments model (`ForumAttachment extends Attachment`) | `Chatom\Attachments\Models\Attachment` and `AttachmentsPlugin::ID`, never `Chatom\Attachments\…\Internal` |

Any other edge between two plugins is a change to this rule, not a convenience: two companions that need each other go through a
core contract. A plugin never writes to a table another plugin owns.

## Operation pipelines as an open seam

The core declares 20 write operations with mandatory authorization, locking, persistence and outbox stages where applicable. Companions contribute `StageDefinition` entries at **named core anchors**. They cannot remove or reorder core stages, or anchor to another companion's stage. A plugin can also own whole operations — the ten `forum.*` operations are the largest example — each with an Authorize stage and exactly one Persist stage inside core's envelope (see [Plugins](../advanced/plugins.md)). The compiler checks phase order, effects and dependencies before execution. Persist, Project and Record run in one space-connection transaction; external effects run only after commit. Stage IDs and anchors are versioned extension contracts. See [Operation pipelines](/advanced/pipelines) for the generated graph.

## Временные швы

Companions register through the plugin SPI (`Chatom\Plugins\Plugins::add()` + `Chatom\Plugins\PluginRegistrar`, see
[Plugins](../advanced/plugins.md)). Until each companion is moved to a `Plugin` (PLAN3.P08.3–P08.5), the temporary bridge below
records its `LegacyRegistration` calls as a pseudo-plugin `legacy.<sha8(class)>` of the same compiled graph, so the graph
checks apply and core reads every contribution from one place. The architecture gate requires every class marked
`@internal Temporary seam` under `packages/core/src/Plugins/` to have a row with a removal owner.

| Класс | Назначение | Владелец удаления |
| --- | --- | --- |
| `Chatom\Plugins\LegacyRegistration` | Companion registration calls not yet moved to a plugin; config-writing defaults (spaces, channel types, nodes, models, default drivers) | PLAN3.P08.5 |
| `Chatom\Plugins\Internal\LegacyBridge` | Records LegacyRegistration declarations as graph pseudo-plugins | PLAN3.P08.5 |

`ChatManager::extend()` closures stay until PLAN3.P08.5; plugin drivers (`DriverFactory`) are resolved before them. The former
`Plugins\Legacy` interfaces are permanent SPI contracts now: `Capabilities\Contracts\CapabilityEvaluator`,
`Diagnostics\Contracts\HealthCheck`, `Messages\Contracts\MessageContributor`, `Messages\Contracts\MessagePurgeMember` and
`Retention\Contracts\RetentionPruner`; `OutboxConsumer` (`Chatom\Outbox\Contracts`) and `SchemaComponent`
(`Chatom\Schema\Contracts`) are registered the same way.

## Residual core vocabulary

`tests/Arch/core-companion-residue.json` records the exact remaining attachment and webhook lines, maximum match counts and removal owners. The gate rejects unlisted lines, count growth and entries with no remaining matches. Entries can only shrink; a new entry or higher limit requires a new decision.

Attachment error cases belong to P04.3; the capability and feature flags to P08.3 (D-P08-05); extension storage kinds to P08.2; message guards and contributions to P08.3. The event-family webhook flag belongs to P10.1. These are temporary couplings tracked separately from namespace imports: the L1 gate already forbids core → companion imports.

## See also

- [Package structure](./structure) — how this boundary maps onto actual Packagist packages, namespaces and the composer graph.
- [Layer dependency rules](./layering-rules) — the direction-of-dependency invariants that keep the boundary honest over time.
- [Design philosophy](./philosophy) — the compactness/extensibility/reliability/configurability qualities this boundary exists to satisfy.
- [Drivers reference](/reference/drivers) — the concrete driver contracts and their bundled implementations.
- [Spaces](/concepts/spaces) — the storage/isolation axis built on top of the space mechanism named above.
