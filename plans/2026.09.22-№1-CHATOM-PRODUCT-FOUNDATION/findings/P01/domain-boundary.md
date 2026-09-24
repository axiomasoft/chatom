# P01.2 domain boundary

Classification and ownership for the language in `product-language.md`. No package is
moved here, no migration is written, and no container lifecycle is chosen. Current
bytes that still sit in `packages/core` are recorded as debt, not as a revised boundary.

Evidence: `RAG:—` Q-P01-005–Q-P01-009; `docs/architecture/core-boundary.md`;
`docs/architecture/philosophy.md`; `docs/architecture/layering-rules.md`;
`foundation.md` F01, F02, F05, F11; composer requires of `packages/{core,forum,poll,voice}`.
Forum, poll, and voice require `axioma-studio/chatom`. Core's composer require does
not list them.

## Context and dependency map

Arrows point toward core. Nothing on the right imports or writes tables owned by
something on the left.

```text
Host application (identity, host entities)
        │ supplies resolver / Chatable implementations
        ▼
Consumer ──depends on──▶ Companions and adapters ──depends on──▶ Core ──depends on──▶ Laravel
                              forum, poll, voice,                    conversation,
                              attachments, presence,                 extension mechanisms,
                              search, delivery, push                 driver contracts +
                                                                     infrastructure-free defaults
```

| From | May know | Must not know |
|:--|:--|:--|
| Core | Laravel and its own contracts | Feature-package namespaces; a specific host application |
| Companion | Core public surface (contracts, facade, declared seams) | Unpublished core internals; another companion's internals, except a declared seam |
| Adapter | The core contract it implements, and its external system | A second copy of Channel or Message |
| Consumer | Public surface of installed packages | Internal classes |
| Host | Its own users and entities | Is not a chatom package; packages read it only through a contract |

Deletion test used below: if an L0 comments install loses nothing meaningful when the
module is removed, the module is not core. Counter-test: a mechanism other packages
extend through cannot move out. External-infrastructure test: a queue, disk, Redis,
HTTP client, or search engine is a companion behind a contract, not a core dependency.

## Entity ownership and lifecycle

| Entity | Owner | Identity | Visibility | Storage boundary | Public name | Lifecycle |
|:--|:--|:--|:--|:--|:--|:--|
| Panel | Core | Registry id | Not content | Defines the boundary | Panel | Register → validate → freeze → use. Late mutation after freeze is rejected. |
| Channel | Core | Panel-scoped id | Membership-scoped | Panel dedicated storage | Channel | Created inside one Panel. Archived or removed only by core operations. |
| Message | Core | Panel-scoped id | Viewer projection | Same boundary as its Channel | Message | Accepted on one connection with its children and any delivery intent. |
| Membership | Core | `(channel, actor)` | Private seat; privileged viewers may see role | Same boundary as the Channel | Membership | Joined, muted, soft-left. Not a second Actor. |
| Actor reference | Host owns the subject; core owns the stored reference | `(namespace, id)` | Not content | Not a chatom user table | Actor | Resolved by the host. Deleted-host behaviour is a later lifecycle note, not a new entity. |
| Forum Topic | Forum companion | Channel id | Forum projection of that Channel | Forum-owned sidecar table | Forum Topic | Created with the Channel, removed with it. |
| Forum Post | Core message; forum owns overlays | Message id | Viewer plus forum moderation projection | Message table of the Panel; overlay tables owned by forum | Forum Post | The Message lifecycle. Overlays follow that id. |
| Vote, Category, Accepted answer, Moderation row | Forum companion | Companion keys pointing at Message or Topic | Forum projection | Forum-owned tables | Those public names | Companion lifecycle. Not core entities. |
| Extension document node | Registering package | Namespaced extension id | Capability-gated Viewer fields | Owner package, or a declared core slot | Extension | Unknown node may be retained; unknown action fails closed. |

No row has two owners. Where a projection exists, the projection owner is not the
entity owner: forum owns the Forum Post *name* and its overlay rows; core owns the
Message.

Observed static fact, not a second owner: `ForumTopic.channel_id` is a primary key
and a foreign key to the channel table. Channel remains core-owned. Whether that
foreign key is an allowed seam or a layering exception is P08/P09 schema work. This
item does not approve an `ALTER` of a core table by the forum package.

## Core, capability, companion, adapter

Target address from the core-boundary document. "Bytes today" is the P00 fact that
several companion-shaped modules still live in `packages/core`. D01 keeps the target.
P09 moves bytes under `migration/deprecation`. Keeping them because they are already
written is rejected.

| Module | Class | Target address | Bytes today | Absent | Disabled | Enabled |
|:--|:--|:--|:--|:--|:--|:--|
| Channels, messages, membership, read cursor | Core | Core | Core | Not applicable: L0 requires them | Read cursor may be unused by a comments Panel; the columns stay | Used when a Membership advances its cursor |
| Reactions, mentions, pins | Core, feature-flagged | Core | Core | Not a separate package | Panel feature flag off: no behaviour, no obligation to show them | Flag on: core behaviour |
| Panels, channel types, send pipeline, extension framework, content document, id strategy, viewer projection | Core mechanism | Core | Core | Cannot be absent | A Panel may narrow types or features | Default registration |
| Attachments | Optional capability | Contract + null default in core; body in a companion | Still in core (debt) | Package not installed: comments work; only the declared slot remains | Panel feature off: no upload | Package installed and flag on |
| Presence, typing | Optional capability | Contract + in-memory default; body in a companion | Still in core (debt) | Not installed: no online state | Flag or driver off | Companion store enabled |
| Search | Optional capability | Contract + null default; body in a companion | Still in core (debt) | Not installed: history still reads | Flag off | Companion driver enabled |
| Broadcast | Optional capability | Contract + null default; real driver in a companion | Driver contract in core | Null driver: no realtime | Panel driver override to null | Real driver configured |
| Delivery (outbox, webhooks) | Optional capability | Companion | Still in core (debt) | Not installed: UX01 has no queue | Capability off: no intent row | On: intent commits on the panel connection |
| Push | Optional capability | Companion behind the push contract | Still in core (debt) | Not installed | Off | Adapter installed |
| Forum, poll, voice | Domain companion | Own packages | Already separate packages; they require core | Package not installed: no routes, tables, or listeners | Installed but Panel does not use the type/extension | Installed and the Panel allows the type |
| Bot runtime | Adapter | Outside core; `ChatAgent` contract stays | Contract in core | No adapter: bots are not runnable | Handler missing: fail closed | Adapter registered for the handler key |

An L0 consumer pays for none of the optional rows. Disabled is an installed module
with the Panel flag or driver off. Enabled is installed and selected. Absent never
silently substitutes a real broker, disk, or search engine.

## Registration, validation, freeze, use

Semantic lifecycle only. P03 chooses the mechanism.

| Stage | Meaning | Not this stage |
|:--|:--|:--|
| Registration | Panels, channel types, extensions, drivers, and policies are named. Namespaced extension ids stay open. | A closed enum of every future extension. |
| Validation | Required pipeline stages, connection/model/table match, known core keys, unique registrations, and id compatibility are checked. Unknown core keys fail closed. | A live database. Config cache must not need one. |
| Freeze | The resolved definition becomes immutable for that configuration generation. | A request-scoped mutable current panel. A container overwrite after freeze. |
| Use | Operations read the frozen definition and pass Actor, Panel, connection, and capabilities explicitly. | Late registration. A generic map consulted at runtime without the key check. |

Intentional replacement is a new compiled definition, not a mutation of a frozen one.

## Storage modes

| Mode | Status | Meaning |
|:--|:--|:--|
| Dedicated storage | Supported | One Panel's conversation rows live in tables that other Panels do not share. Isolation is the table boundary. A missing `panel` predicate is not a cross-panel leak. |
| Explicit alias | Supported only when named | Two Panel ids declared to share one namespace are one storage boundary. They are not described as isolated from each other. |
| Shared isolation | Unsupported | A discriminator column on a shared table is not isolation. Configurations that claim isolation this way fail closed. They are not quietly treated as safe. |

The concept doc that describes a shared `chatom_*` schema as the default is current
implementation language. It is not this canon. Comprehensive shared scoping, if it is
ever built, needs its own later decision with scoped constraints. This item does not
specify that SQL.

Connection: the panel mutation and, when delivery is enabled, its delivery intent,
commit on the same connection. A global outbox is not a member of that transaction.

## UX01, UX03, UX04, UX05

| Scenario | Mapping | Smallest alternative rejected |
|:--|:--|:--|
| UX01 comments on a host entity, core only, no Redis, queue, or WebSocket | One Panel, one Channel attached to a Host entity, Messages called comments, Membership for the Actor, Viewer projection for the caller. Optional capabilities absent. | Folding forum or delivery into the L0 install. Rejected: the deletion test says an L0 consumer loses nothing without them, and compactness forbids the infrastructure tax. |
| UX03 two isolated spaces, overlapping ids and extension names | Two Panels on dedicated storage. Channel and Message ids are panel-scoped, so equal ids in two spaces are not one row. Extension ids are namespaced, so equal short names are not one registration. | Calling both spaces tenants, or isolating them with only a `panel` column. Rejected: no tenant contract; shared isolation is unsupported (D06). |
| UX04 forum topic, post, vote, moderation, accepted answer, categories | Forum Topic sidecar of a Channel; Forum Post = Message; vote, moderation, accepted answer, and category are forum-owned rows pointing at those ids. | A new Topic identity and a second post table. Rejected: the sidecar is already 1:1 with the Channel, and a second message store would split ownership. |
| UX05 consumer replaces identity, model, policy, driver, and adds an extension | Host resolver supplies Actor. Panel model map supplies Model. Policy map and Driver axes are compiled bindings. Extension registers a namespaced id through the implementer API. | Reaching unpublished core classes, or a closed enum that lists the consumer's extension in core. Rejected: layering forbids the first; D05 forbids the second. |

## Boundary rows and the smaller alternative

| Boundary | Choice | Smaller alternative | Why it lost |
|:--|:--|:--|:--|
| Core vs current core bytes | Target stays the core-boundary document | Rewrite the document to match today's `packages/core` | "Already written" is not an argument. L0 would keep delivery, presence, and search. Move is P09, classification is now. |
| Companions forum/poll/voice | Stay optional domain companions | Fold poll and voice into core | L0 would pay for domains UX01 does not use. Their composer edge already points at core. |
| Panel | Storage/isolation definition | Rename to ChatTenant | No tenant contract. A DX rename is CH-202-class work and is not evidenced here. |
| Actor / Membership / Viewer | Three facts | Collapse Viewer into Actor | A projection audience is not the stored subject. Moderation visibility would become an identity change. |
| Forum Topic / Post | Sidecar and projection | New topic entity | Sidecar key is already the channel id. A new id would be a second owner of the same conversation. |
| Typed keys | Core keys typed; extension ids open | Closed enum of extensions | Consumers could not register an extension without a core change. |
| Dedicated storage | Supported isolation | Treat today's shared discriminator as isolation | A missing `where(panel)` is then a silent leak. Fail-closed is the smaller safe behaviour until scoping is actually specified. |
| Global outbox | Not ACID with the panel database | One trusted integration bus as the consistency boundary | A second database cannot commit with the panel row. Delivery proof stays on P06. |

## What this item does not choose

P03 still chooses how freeze is implemented, how unknown core keys are rejected in
code, and how unsupported shared configuration fails. P06 still proves delivery.
P08 owns companion table lifecycle and the forum foreign-key question. P09 owns
moving bytes and any public rename, including CH-202, under `migration/deprecation`.
