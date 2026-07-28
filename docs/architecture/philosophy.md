---
title: Design philosophy
description: Why chatom exists, the four qualities its core is held to, and the swappable-driver principle that keeps the engine thin while still covering every consumer's needs.
outline: [2, 3]
---

# Design philosophy

chatom is a **generic thread-and-message engine** for Laravel applications: a server-side core that stores a conversation, serves its history and announces its changes. It is not a product and not a ready-made chat UI — it is the foundation a product is assembled on top of, in layers.

::: tip Three applications, one engine
Comments on an arbitrary record, a forum, and a full messenger are not three different engines — they are three depths of use of the *same* one. The base conversation tables are required to support all three without a rewrite; the difference between "comments" and "messenger" is the number of layers stacked on top, not a difference in the foundation's shape.
:::

| Application | What it means | What it adds on top of the core |
| --- | --- | --- |
| Comments on an arbitrary entity | A conversation attached to a host-application record (article, task, product); low load, infrequent writes | Nothing, or almost nothing — the core alone serves this case |
| Forum | Sections, topics, moderation, reputation — a self-contained domain built on the conversation | A separate feature package |
| Full messenger | UI plus thin overlays on the core's base tables | A client layer and optional delivery/search/presence packages |

## The scale pyramid

Target scale is not a single number — it is a set of levels: **L0** (comments, low intensity, database only) → **L1** (team chat / forum) → **L2** (enterprise messenger) → **L3** (SaaS, out of scope for the package). The core is designed for the **lowest** level and is required to stay maximally simple there; moving up a level is achieved by **adding a layer** — a driver, a feature package, an opt-in schema lever — never by rewriting the core or shipping a breaking migration.

## Four qualities of the core

The owner's brief names four qualities in one phrase: the core is "maximally compact, maximally extensible, reliable and configurable." Below, each is translated into a checkable form — a quality without a criterion is a slogan, and a slogan cannot reject a single review decision, so it protects nothing.

### Compactness

Compactness is not minimalism for its own sake — it is a refusal to make a consumer pay an infrastructure tax for scale it doesn't have at the lowest level of the pyramid.

**Checkable criterion:** every core module passes a deletion test — the question "what breaks for an L0 consumer if this module is removed" must have a concrete answer; an answer of "nothing" means the module doesn't belong in the core. The machine-checkable side: the core installs and works **alone** — a bootstrap with zero feature packages installed passes green, and the core's dependency graph contains none of them.

**A violation looks like this:** a consumer who only needs comments under a record ends up, after installing the package, with delivery-log, presence and search-index tables — and has to migrate, clean up and monitor them without ever writing a single row.

### Extensibility

Extensibility is not a promise that "it can be extended" — it is the existence of declared seams through which extension happens without touching the core's internals.

**Checkable criterion:** a genuine consumer of the core is built **only from the public surface** — its list of reaches into the core's non-public namespaces is empty, and that list is produced by a command, not asserted by the author. Additionally: every substitutability axis (see below) has an executable swap test — swap the implementation, the core keeps working.

**A violation looks like this:** a feature package reaches into the core's internals, and the question "is it safe to change this class" is answered by grepping someone else's package rather than by a visibility marker. Extensibility is declared at that point, but not proven.

### Reliability

"Maximum testing" here does not mean "tests exist" — it means maturity gates: architecture tests that guard the contract, type-coverage and mutation-testing thresholds, an executable snapshot of the public surface, and bootstrap variants. Reliability of a conversation engine is first and foremost behaviour under races and retries, because that is exactly where counters, delivery and idempotency diverge from happy-path expectations.

**Checkable criterion:** every denormalized field and every asynchronous delivery path names a single owner of the write (who writes it, what happens on deletion, how to recompute it) and has a test for the concurrent scenario, not only the sequential one; the package's set of machine gates is no softer than the reference packages in the ecosystem (version-matrix tests, static analysis, style, type coverage, mutation threshold, public-surface snapshot).

**A violation looks like this:** the suite is green, but under a race a message is delivered twice; a counter diverges from fact after a deletion, and nobody in the project can answer "who increments it" — because three different places do.

### Configurability

Configurability is the consumer's right to choose the solution that fits their specific case, without forking the package.

**Checkable criterion:** any behaviour declared configurable changes **without touching package code** — via configuration, a driver, or a panel; configuration survives caching (no closures in a publishable config file, swappable classes referenced by fully-qualified class name string); every such behaviour has a test that boots the application with a changed value. Attaching a conversation to a host entity works for **any** entity, not for a predetermined list.

**A violation looks like this:** to change behaviour, a consumer publishes a package class and patches the copy — or a config key exists but nothing reads it, and it lives for years as an unfulfilled promise.

## Swappable drivers, not hardcoding

If a decision can differ between consumers, the core does not choose for them — it declares the axis of choice and the substitution mechanism. An axis of substitutability without a named mechanism is hardcoding with good intentions.

**Classes of mechanism** (all config-cache safe):

1. **Config-swappable implementation** — an interface is bound to a fully-qualified class name from configuration; both the facade and concrete call sites resolve through the interface, so the swap reaches every path.
2. **Container tag** — several implementations of one role are collected by a class constant tag; a consumer adds their own under the same tag.
3. **Manager / driver by key** — a family of interchangeable implementations is selected by a config key; a null driver is forbidden in production and fails loudly rather than silently swallowing work.
4. **Open pipeline** — processing runs through declared positions that a layer inserts its own step into, without overriding the core.
5. **Contract seam between packages** — the core declares an interface, an optional package supplies the implementation; in its absence the core answers with a loud failure, not silence.
6. **`Testing/` fakes and swap tests** — a seam counts as existing only when there is an executable test that swaps something through it.

**Axes of substitutability.** What must be swappable and by which mechanism class:

| Axis | What the consumer chooses | Mechanism class |
| --- | --- | --- |
| Id strategy | The shape of message/channel primary keys (time-ordered vs. coordinated generators) | Config-swappable implementation |
| Realtime delivery transport | What and where conversation changes are announced to | Contract seam + config-swappable |
| Outgoing delivery log | Whether guaranteed delivery exists and who owns the retry | Contract seam (optional package) |
| Message search | The search engine, or its absence | Contract seam (optional package) |
| Presence and typing | Whether ephemeral state is stored, and where | Contract seam (optional package) |
| Attachment storage | The disk driver and file policy | Config-swappable + contract seam |
| Notifications and push | Who and how to notify outside the session | Contract seam (optional package) |
| Message content representation | A structured document or plain text at the bottom of the pyramid | Config-swappable implementation |
| Conversation projection for the viewer | Exactly what a given participant sees | Open pipeline |
| Inbound/outbound message processing | Extra steps (mention parsing, filters, enrichment) | Open pipeline |
| Attaching the conversation to a host entity | Which entity, and with which tables, a set of channels is attached to | A panel, registered by fully-qualified class name in configuration |
| Permission model | How "can this participant do X" is decided | Config-swappable implementation |
| Domain models | Which model classes the package uses | Config-swappable implementation |

## Layers: core → feature packages → consumer

The architecture reads in one direction only: **core → feature packages → consumer**.

- **The core** knows the conversation domain and knows nothing about any layer above it. It is aware of optional packages only through declared contract seams and a non-binding installation recommendation.
- **Feature packages** depend on the core and do not depend on each other without a declared seam. They add a domain (forum, polls, voice) or infrastructure (delivery, search, presence) — and are the main proof of extensibility: if a layer cannot be built from the core's public surface, extensibility does not actually work.
- **The consumer** is the application assembling whatever combination it needs. It is not obliged to install what it doesn't need, and is not obliged to fork what it needs to change.

Dependencies point strictly downward; moving up the scale pyramid means adding a layer, not editing the core. See [Layer dependency rules](./layering-rules) for the checkable form of this principle.

## What chatom is not

Boundaries are stated explicitly, because an unwritten boundary expands silently. Each line below is a deliberate refusal, not a gap — what is listed here is either solved by a layer above the core, or is a different product entirely.

| chatom is NOT | Why this is a deliberate boundary |
| --- | --- |
| A SaaS chat platform | Multi-tenancy, billing and host-based resolution are the top of the scale pyramid, declared out of scope for the package; for a Laravel package, multi-tenancy is the host application's concern, not a shape of its schema |
| An E2EE messenger | The core is a server-side model with a database: search, moderation and queries require readable content. Client-side cryptography and key infrastructure are a separate layer; the core leaves a seam for it but does not encrypt content itself |
| A federated server | Federation is an independent domain with its own cost — resolving state in an event graph, or inbox-based delivery. That cost doesn't pay off for this package; compatibility is provided by an adapter layer, not by the core |
| A UI framework | Markup and client SDKs are a separate track outside this package; the core hands over data and events, not components. Even the "full messenger" application is described as "markup plus thin overlays over the core's base tables" — the markup lives outside |
| An identity and authentication system | The user and their login are a host-application model; the core attaches to it and does not replace it with its own identity schema |
| A generic event log with a protocol wire format | A generic event log with numeric type codes instead of typed tables breaks the DX of a Laravel package — Eloquent models, migrations and predictable API responses disappear |

## See also

- [Package structure](./structure) — how the philosophy above becomes packages, namespaces and a composer graph.
- [Core boundary](./core-boundary) — what stays in the core versus what moves to companion packages.
- [Layer dependency rules](./layering-rules) — the checkable direction-of-dependency rule.
