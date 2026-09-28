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
3. **Counter-test: is the module itself a point of extension?** Some modules — spaces, channel types, the send pipeline, the extensions framework, id strategies, viewer projection — are not domain features that could move out; they *are* the mechanism other packages extend through. A mechanism of extension cannot live in an optional package, because then the thing that depends on it (a forum, say) would have nothing to extend.

## Module map

Core owns conversation tables (channels, members, messages, reactions, mentions and pins), plus receipts, audit records, revisions and the outbox. Attachments owns its table; webhooks owns endpoint and delivery tables. Space-specific schemas use the same ownership boundary through registered schema contributors.

| Module | Address | Why |
| --- | --- | --- |
| Conversation (channels, membership, messages) | Core | Deletion test fails at step one — delete this and you've deleted the subject. No external infrastructure; there is no seam between this module and the core, because this module *is* the core |
| Read-state | Core | "Read" is state of a participant in a conversation, not external I/O; it adds columns to the members table rather than a table of its own. A comments-only consumer simply never touches the cursor — the cost is opt-out via a space feature flag, not an extraction |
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
| Channel types | Core | Counter-test: the channel-type registry is a declared extension point; the send-pipeline pipes that read it (sender authorization, rate limiting) express a channel-type rule, not external I/O |
| Send pipeline | Core | The pipeline *is* the seam feature packages use to append or replace steps around the core's own pipes |
| Extensions framework | Core | Optional document extensions (polls, voice notes) are built on this framework; extracting the mechanism itself would leave the core without the very thing it's extended through |
| Content / document | Core | Extensions live *inside* the document (as custom nodes), so moving the document representation out would drag the extensions framework with it. A plaintext mode remains an option at the bottom of the pyramid |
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

Companion packages that add a **domain** rather than infrastructure (a forum, polls, voice messages) are the proof that extensibility actually works: they are built entirely from the core's public surface — its contracts, its facade and its declared extension points (spaces, channel types, the pipeline, the extensions framework, id strategies) — never from its internals.

## The send pipeline as an open seam

The core config declares twelve pipeline steps: validate content, normalize content, parse mentions, authorize sender, apply content filters, enforce rate limit, persist message, persist mentions, attach extensions, broadcast message, record outbox event and notify offline members. Companion-package pipes attach at **named positions anchored to a core pipe** — never "at the end," and never anchored to another companion package's pipe, because then the order would depend on which packages happen to be installed. The anchor and its position are part of the pipeline's public contract: changing them is an observable, versioned change, not an implementation detail.

## Временные швы

`Chatom\Plugins\LegacyRegistration` is the temporary registration bridge. These interfaces under `packages/core/src/Plugins/Legacy/` are tracked debt; they are replaced by the indicated plugin/SPI work. The architecture gate requires every interface to have a row with a removal owner.

| Класс | Назначение | Владелец удаления |
| --- | --- | --- |
| `Chatom\Plugins\Legacy\CapabilityEvaluator` | Evaluate a contributed capability | PLAN3.P08.1 |
| `Chatom\Plugins\Legacy\DoctorSliceContributor` | Add package diagnostics and health facts | PLAN3.P08 |
| `Chatom\Plugins\Legacy\MessageContribution` | Contribute send rules, payloads, eager loads and wire resource fields | PLAN3.P08.3 |
| `Chatom\Plugins\Legacy\MessagePurgeParticipant` | Coordinate package-owned cleanup during message purge | PLAN3.P08 |
| `Chatom\Plugins\Legacy\SpaceSchemaContributor` | Create and drop package-owned space schema and indexes | P07 |
| `Chatom\Plugins\Legacy\ProvidesErrorCode` | Map contributed exceptions to the current error enum | P04.3 |
| `Chatom\Plugins\Legacy\Pruner` | Register package-owned retention cleanup | PLAN3.P08 |

`OutboxConsumer` lives under `Chatom\Outbox\Contracts` and is registered through the same bridge. It is outside the Legacy-directory inventory.

## Residual core vocabulary

`tests/Arch/core-companion-residue.json` records the exact remaining attachment and webhook lines, maximum match counts and removal owners. The gate rejects unlisted lines, count growth and entries with no remaining matches. Entries can only shrink; a new entry or higher limit requires a new decision.

Attachment error cases belong to P04.3; the capability and feature flags to P08.1; extension storage kinds to P08.2; message guards and contributions to P08.3. The event-family webhook flag belongs to P10.1. These are temporary couplings tracked separately from namespace imports: the L1 gate already forbids core → companion imports.

## See also

- [Package structure](./structure) — how this boundary maps onto actual Packagist packages, namespaces and the composer graph.
- [Layer dependency rules](./layering-rules) — the direction-of-dependency invariants that keep the boundary honest over time.
- [Design philosophy](./philosophy) — the compactness/extensibility/reliability/configurability qualities this boundary exists to satisfy.
- [Drivers reference](/reference/drivers) — the concrete driver contracts and their bundled implementations.
- [Spaces](/concepts/spaces) — the storage/isolation axis built on top of the space mechanism named above.
