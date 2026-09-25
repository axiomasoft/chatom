---
title: Glossary
description: Canonical product language for current documentation. One meaning per term.
release_truth: current
---

# Glossary

Public language follows CH-201 (D04). The live PHP class `ChannelMember` remains a **legacy alias** of Membership (NAME-MEMBER). Do not treat a rename as shipped.

| Term | Meaning | Not |
| --- | --- | --- |
| **Panel** | Named, compiled chat configuration with its own table map, connection and feature flags. | A tenant row or a runtime morph discriminator. |
| **Actor** | Host-resolved subject `(namespace, id)`. | Membership. Viewer. |
| **Participant** | The Actor while a Membership exists. | A table or identity model. |
| **Membership** | One Actor's seat in one Channel `(channel id, actor id)`. | The Actor. The Viewer. |
| **Viewer** | The Actor a projection is rendered for (authorization at read time). | A stored identity. |
| **Channel** | Conversation container addressed by id. | A forum topic (forum topic *is* a channel). |
| **Message** | Persistable chat body in a Channel. Forum **Post** is public language for a Message. | A second forum-post table. |
| **Engine** | Composer package `axioma-studio/chatom`. | `axioma-studio/chatom-core` (rejected, D24). |
| **Batteries** | Metapackage `axioma-studio/chatom-full` (engine + delivery + attachments + presence). | Search or push. |
| **Current claim** | Packed artifact + fixture + assertion. | Path repository, npm workspace, VitePress HTML. |

JSON columns use Laravel `$table->json()`, which is PostgreSQL **`json`**, not `jsonb` (CH-208 / N09). See [Installation](./installation).

## ADR index

| ADR | Topic |
| --- | --- |
| [ADR-0001](/reference/adr/0001-package-structure-canon) | Package structure canon |
| [ADR-0002](/reference/adr/0002-partitioning-and-upgrade-path) | Partitioning and upgrade path |
| [ADR-0003](/adr/ADR-0003-reactions-feature-first-pilot) | Reactions feature-first pilot |
| [ADR-0004](/adr/ADR-0004-architecture-gate-allowlists) | Architecture gate allowlists |

Invariant tables and wire shapes live in [Data model](/reference/data-model), [REST wire](/reference/rest-wire) and [Events wire](/reference/events-wire). Do not duplicate them here.
