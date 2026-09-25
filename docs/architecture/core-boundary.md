---
title: Core boundary
description: What belongs in the chatom core versus a companion package or the consumer application, and the tests that decide it.
outline: [2, 3]
---

# Core boundary

chatom's core is deliberately small. This page explains which modules live in the core package, which live in optional companion packages, and the reasoning that assigns each one — so that when you're deciding where a new class or a customization belongs, you can apply the same tests the package itself was built with.

**Actual versus target.** The engine package is `axioma-studio/chatom` in `packages/core`. Delivery, attachments, presence, search, and push are separate packages. The engine keeps the five driver contracts and their infrastructure-free defaults, caller-public FQCNs, and the send-pipeline anchors. Real drivers, owned tables, routes, and the relay command live in the companion that D24 names. `axioma-studio/chatom-core` is not an install name.

## The three possible addresses

Every module of the domain gets exactly one address:

- **Core** — the module stays in the core package entirely.
- **Companion package** — the module moves out entirely; nothing of it remains in the core.
- **Contract + null implementation in the core → companion package** — only the *declared driver axis* stays in the core (an interface plus an infrastructure-free default implementation); the real implementation and its domain move to a companion package.

### When a contract stays in the core

A contract stays in the core exactly when it is a declared **driver type** of the `ChatManager` registry — i.e. its name is a key under `chatom.drivers.*`. There are five such axes: `broadcast`, `storage`, `push`, `search`, `presence`. Along with the contract, the core keeps an implementation that requires **no external infrastructure** (a `Null*` driver for broadcast/storage/push/search, an in-memory store for presence), so that `chatom.drivers.*` resolves correctly with zero companion packages installed. Everything else that touches the same domain — services, models, tables, routes, resources, requests, events, commands, pipes — moves out.

A contract that is *not* a driver axis (for example an attachment probe or an attachment store repository) moves out together with its domain; it does not get a null-implementation seat in the core.

## Three tests for "does this belong in the core"

A module's address is decided by three tests, applied together:

1. **Deletion test.** Does an L0 consumer (comments on an arbitrary entity) lose anything meaningful if the module is removed? If the answer is "nothing," the module is a candidate to move out.
2. **External-infrastructure test.** Does the module require infrastructure the core itself doesn't need — a queue, an outbound HTTP client, a file disk, Redis, an external search engine? If yes, that's a strong signal it belongs in a companion package behind a driver contract.
3. **Counter-test: is the module itself a point of extension?** Some modules — panels, channel types, the send pipeline, the extensions framework, id strategies, viewer projection — are not domain features that could move out; they *are* the mechanism other packages extend through. A mechanism of extension cannot live in an optional package, because then the thing that depends on it (a forum, say) would have nothing to extend.

## Module map

**Six tables stay in the core:** channels, members, messages, reactions, mentions, pins. Everything else — attachments and the three delivery tables (outbox, webhook endpoints, webhook deliveries) — moves to companion packages.

| Module | Address | Why |
| --- | --- | --- |
| Conversation (channels, membership, messages) | Core | Deletion test fails at step one — delete this and you've deleted the subject. No external infrastructure; there is no seam between this module and the core, because this module *is* the core |
| Read-state | Core | "Read" is state of a participant in a conversation, not external I/O; it adds columns to the members table rather than a table of its own. A comments-only consumer simply never touches the cursor — the cost is opt-out via a panel feature flag, not an extraction |
| Reactions | Core | Present in essentially every comparable system; extracting it would produce a package everyone installs anyway. Its denormalized aggregate lives on the message row, so extraction would mean cross-package writes into someone else's table |
| Mentions | Core | No external dependency (database only); a mention is parsed out of message content by the same pipeline that processes the text itself — there's no seam between the two |
| Pins | Core | No external infrastructure; extracting it for one table's worth of behaviour isn't worth a whole package. Peripherality is handled by a panel feature flag, not by address |
| Attachments | Contract + null in core → companion package | All three tests fire: comments without files are meaningful, the module pulls in a filesystem/S3 dependency, and the seam is already designed. The core keeps the storage driver contract and its null implementation; the input DTO, wire resource and panel table schema keep a *slot* for attachments (see "The price of this decision" below) |
| Presence / typing | Contract + null in core → companion package | The feed reads fine without "who's online"; the module pulls in Redis or cache; the seam is already declared |
| Search | Contract + null in core → companion package | The base scenario works without search; production-grade search pulls in an external engine |
| Outbox + webhooks | Companion package (delivery) | The heaviest infrastructure footprint of any module: it's the only consumer of the queue in the whole core. It has no driver axis of its own, so nothing of it stays behind |
| Broadcast | Contract + null in core → companion package (delivery) | Comments work without realtime; a real broadcast driver pulls in Reverb, Pusher or Redis |
| Push | Contract + null in core → companion package | Reads presence through the core's driver axis, not through the presence companion package directly — merging it into delivery would wrongly pull in a presence dependency that push otherwise doesn't have |
| Panels | Core | Counter-test: this module is itself the extension point other packages build on (a forum panel provider is a real, working consumer of it). The mechanism of extension cannot live outside the core |
| Channel types | Core | Counter-test: the channel-type registry is a declared extension point; the send-pipeline pipes that read it (sender authorization, rate limiting) express a channel-type rule, not external I/O |
| Send pipeline | Core | The pipeline *is* the seam feature packages use to append or replace steps around the core's own pipes |
| Extensions framework | Core | Optional document extensions (polls, voice notes) are built on this framework; extracting the mechanism itself would leave the core without the very thing it's extended through |
| Content / document | Core | Extensions live *inside* the document (as custom nodes), so moving the document representation out would drag the extensions framework with it. A plaintext mode remains an option at the bottom of the pyramid |
| Id strategies | Core | A declared extension point that determines the key shape of every table, including panel tables — moving it out would make the core's own schema depend on an optional package |
| Viewer projection | Core | A declared seam (`ProvidesViewerProjection`) implemented by extension handlers; per-viewer fields are part of the core's own wire format |

## The five driver axes

`broadcast`, `storage`, `push`, `search`, `presence` remain in the core purely as configuration axes: a contract plus an infrastructure-free default. After a companion package for one of these is installed, the core itself never calls the real driver directly — it only exposes the axis as configuration, resolved through `ChatManager`.

**What the core stops carrying** once the delivery, attachments, presence and search domains move out: a queue and scheduler (the outbox job is the only queue consumer), outbound HTTP, file storage, Redis, and any external search engine. The L0 profile — database only — becomes true once these are gone.

## Companion packages

| Package (working role) | What it carries |
| --- | --- |
| Attachments | Attachment model, service, storage repository, upload endpoint, `Flysystem`-backed storage driver |
| Presence | Presence and typing services, cache- and Redis-backed stores, presence/typing endpoints |
| Search | Message search service, database-backed search driver, search endpoint |
| Delivery | Outbox, webhook endpoints/deliveries, the webhook-relay job, the broadcast listener that turns domain events into realtime pushes |
| Push | The offline-notification pipe and its DTO — a declared extension point for third-party FCM/APNs drivers |

Delivery carries **two independent mechanisms with different guarantees**, not one: an at-least-once outbox for webhooks, and a fire-and-forget broadcast issued directly after the database commit. They are packaged together because both are forms of outgoing delivery and both are configured together — but they are not the same mechanism, and documentation and code that treats them as one will misdescribe the guarantees.

Companion packages that add a **domain** rather than infrastructure (a forum, polls, voice messages) are the proof that extensibility actually works: they are built entirely from the core's public surface — its contracts, its facade and its declared extension points (panels, channel types, the pipeline, the extensions framework, id strategies) — never from its internals.

## The send pipeline as an open seam

The core ships nine pipes that run in a fixed order (validate content, normalize content, parse mentions, authorize sender, apply content filters, enforce rate limit, persist message, persist mentions, attach extensions). Companion-package pipes attach at **named positions anchored to a core pipe** — never "at the end," and never anchored to another companion package's pipe, because then the order would depend on which packages happen to be installed. The anchor and its position are part of the pipeline's public contract: changing them is an observable, versioned change, not an implementation detail.

## The price of this decision

Splitting the core this way is not free, and the cost is worth naming rather than glossing over:

- **Attachments cut through live code.** The core keeps a *slot* for attachments even after the attachments package moves out: the message-send input carries an attachments array, the content-validation pipe reads it to decide whether a message is empty, the message wire-resource still returns an attachments collection, and the panel-table builder still creates the attachments table shape when the attachments feature flag is on. This is a deliberate seam, not a leftover — but it means "moving attachments out" doesn't mean the core forgets attachments exist.
- **The core shrinks less than a first glance suggests.** Splitting off delivery, attachments, presence, search and push adds real packaging overhead — composer manifests, service providers, migrations, tests, documentation — for each one.
- **New cross-package edges appear that a monolithic core didn't have.** Push depends on the core's presence driver axis (not the presence package directly); presence depends on the core's broadcast axis; a voice-message package depends on the attachments package for its probe contract. Each edge needs an explicit `require` or `suggest` with a real explanation, not just a config default that happens to work.
- **Default drivers change.** Because the core has to boot and pass its own test suite with zero companion packages installed, its default drivers must be infrastructure-neutral (null implementations) rather than defaulting to a real backend that isn't installed.

## See also

- [Package structure](./structure) — how this boundary maps onto actual Packagist packages, namespaces and the composer graph.
- [Layer dependency rules](./layering-rules) — the direction-of-dependency invariants that keep the boundary honest over time.
- [Design philosophy](./philosophy) — the compactness/extensibility/reliability/configurability qualities this boundary exists to satisfy.
- [Drivers reference](/reference/drivers) — the concrete driver contracts and their bundled implementations.
- [Panels](/concepts/panels) — the storage/isolation axis built on top of the panel mechanism named above.
