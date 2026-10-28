---
title: "ADR-0006: Package boundary for 1.0"
description: The criterion and delivery map for core, optional feature packages and the development testkit.
outline: [2, 3]
---

# ADR-0006: Package boundary for 1.0

## Status

Accepted, 2026-10-19. This record describes the package architecture implemented for 1.0.

Supersedes: the 2026-10-09 audit decisions D1, D2 and D3, including their single-package distribution and sibling-dependency restrictions. Those decisions are **superseded**, not an alternative current policy. [ADR-0001](/architecture/adr/0001-package-structure-canon) is superseded in part for the single-package distribution; module-first organization inside each package is retained.

## Context

The rc.1 distribution had eleven Composer packages and six npm packages with lockstep versions. It included broadcasting, presence and search drivers with no independent artifacts. The 2026-10-09 audit consolidated that distribution into one package with modules. That extraction work established useful ownership declarations, relocation rehearsals, negative controls and module-first organization, which remain useful.

On 2026-10-19 the owner required independently deliverable forum functionality, a future comments package, and forum built on comments. A module cannot express an independent Composer version or a required package dependency, and installing one package installs all its code. The earlier audit's criterion, usefulness outside Chatom, would exclude every feature package built on this engine. Installation, dependencies and security provide the boundary instead.

## Decision

### Boundary criterion

A feature is a separate package when **A and at least one of B1–B3** hold:

- **A:** core works and remains meaningful without the feature; a consumer can install core and never install it.
- **B1:** the feature owns durable artifacts: tables, routes, commands, a configuration root or frontend code.
- **B2:** it requires a Composer dependency or PHP extension that core does not require.
- **B3:** it has its own security surface, such as upload, egress or external-binary execution.

A feature belongs in core when **K1**, **K2** or **K3** applies:

- **K1:** it is necessary for correctness or security of every write.
- **K2:** it is shared vocabulary or an SPI used by at least two packages.
- **K3:** it is a core port or driver without additional dependencies or independent artifacts, such as Echo/Redis broadcast, cache/Redis presence, database search or null drivers.

This criterion decides future boundaries. Reopening the modules-versus-packages discussion requires a new fact that changes its result.

The base chat domain is an explicit retained boundary, rather than a kernel-only distribution promise: Actors, Channels, Members, Messages, Documents and ReadState, with Reactions, Pins and Mentions, remain in core. They share message/access lifecycle and add no separate dependency or security surface. Their tables, events and code count toward the measured core budget. An off switch alone does not require a separate package. This clarification supersedes the ambiguous application of A/B/K to these existing chat modules.

| Feature | A | B1 | B2 | B3 | Result |
| --- | --- | --- | --- | --- | --- |
| Forum | Yes | Tables, routes, command, config, JS | — | — | Package |
| Attachments | Yes | Table, route, command, config, JS | `ext-fileinfo`, `ext-ctype` | Upload | Package |
| Webhooks | Yes | Tables, commands, config | `ext-curl` | Egress/SSRF | Package |
| Poll | Yes | Tables, document node, JS | — | — | Package |
| Voice message | Yes | Config, JS | `symfony/process`, `ext-fileinfo` | `ffprobe` execution | Package |
| Broadcast/presence/search drivers | — | No independent artifacts; core config sections only | None beyond Laravel | — | Core, K3 |
| Agents | — | None | None | — | Core, K2 |
| REST (`Http`) | — | Core routes | None | — | Core with route opt-out, as requested by the owner |
| Testkit | Yes | — | Pest/PHPUnit/Testbench for development | — | Development package |

### Package map

| Directory | Composer | npm | PHP namespace root | Plugin ID | Responsibility |
| --- | --- | --- | --- | --- | --- |
| `packages/core` | `axiomasoft/chatom` | `@axiomasoft/chatom` | `Chatom\` | Internal plugins `chatom.broadcasting`, `chatom.presence`, `chatom.search` | Kernel, chat domain, ports, built-in drivers, REST, agents |
| `packages/attachments` | `axiomasoft/chatom-attachments` | `@axiomasoft/chatom-attachments` | `Chatom\Attachments\` | `chatom.attachments` | Upload pipeline, attachments table, routes, sweep |
| `packages/poll` | `axiomasoft/chatom-poll` | `@axiomasoft/chatom-poll` | `Chatom\Poll\` | `chatom.poll` | Poll node, tables, tally rebuilder |
| `packages/voice-message` | `axiomasoft/chatom-voice-message` | `@axiomasoft/chatom-voice-message` | `Chatom\VoiceMessage\` | `chatom.voice-message` | Voice node and `ffprobe` probe; hard requirement on `symfony/process` |
| `packages/webhooks` | `axiomasoft/chatom-webhooks` | — | `Chatom\Webhooks\` | `chatom.webhooks` | Endpoints, deliveries, egress guard, `chatom:webhooks:*` commands |
| `packages/forum` | `axiomasoft/chatom-forum` | `@axiomasoft/chatom-forum` | `Chatom\Forum\` | `chatom.forum` | Forum bounded context with its own default space |
| `packages/testkit` | `axiomasoft/chatom-testkit` (dev) | `@axiomasoft/chatom-testkit` | `Chatom\Testkit\` | — | Contract suites and harness |

### What stays in core

The complete module list under `packages/core/src` is: Actors, Agents, Attributes, Audit, Authorization, Broadcasting, Capabilities, Channels, Configuration, Diagnostics, Documents, Errors, Events, Facades, Http, Internal, Members, Mentions, Messages, Notifications, Operations, Outbox, Pins, Plugins, Presence, Reactions, ReadState, Realtime, Repair, Retention, Schema, Search, Spaces, Storage, Support and Telemetry. Extraction does not rename or relocate these core modules.

Core owns the base actor, space, channel, member, message and document vocabulary, operation safety, authorization, receipts, outbox and extension protocols. REST remains in core with opt-out; Agents remains its SPI. A future driver with its own dependency belongs in `chatom-<kind>-<engine>`.

Future comments, Filament integrations, agent-provider packages and search-engine packages must be possible without changing core's public API. Their implementation is outside this extraction. Dependencies follow [ADR-0007](/architecture/adr/0007-package-dependency-graph), data ownership follows [ADR-0008](/architecture/adr/0008-data-extension-and-component-lifecycle), and releases follow [ADR-0009](/architecture/adr/0009-versioning-and-publishing).

## Consequences

The earlier audit D7/D20/D21 delivery/extension interpretations are superseded by the selected contract in ADR-0011 and the [current layering rules](/architecture/layering-rules): configured persistent broadcasts, configured new-message offline push, durable agents, external search and enabled audit require local durable intent before commit. Capability governs availability; typed contributions provide implementations. Process events and AfterCommit callbacks are best effort. The legacy push mode is an explicit migration exception, never a durable qualification. These decisions do not rename public IDs or create a general contribution resolver.

Consumers install optional products independently. Package boundaries express dependencies and versions, while modules continue to organize code inside each package. Core must work alone and must not know which optional products exist. Architecture, ownership and package-boundary tests enforce this separation.

Extraction reuses the existing implementation and rehearsals. It preserves FQCNs, plugin IDs, schema component and step IDs, migration wrapper names, tables and columns, configuration roots and keys, publish tags, routes, commands, events, nodes, morph aliases, error codes and stored values. The documented registration and schema-registry changes are explicit compatibility changes, not incidental effects of moving files.

## Alternatives considered

- **Single package with modules:** rejected because installation and versions cannot be independent and Composer cannot express a future forum → comments dependency within one package. Module-first organization remains appropriate inside packages.
- **11 packages incl. drivers:** rejected because dependency-free drivers without independent artifacts fail the boundary criterion. This repeats the rc.1 fragmentation without providing an installation or security boundary.
