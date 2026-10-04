# Chatom glossary v1

This glossary fixes the product vocabulary used by PHP, storage, wire contracts, TypeScript,
configuration, commands, and documentation. A role name such as `sender` or `reader` may qualify
an actor reference; it does not create another identity concept. `n/a` means that the concept has
no surface of that kind.

Database names use plural `snake_case` for tables and singular role-qualified names for
references. Every actor reference is the pair `<role>_type` + `<role>_id`; a bare `user_id` or
`actor_id` is not a complete identity. Event types use `chatom.<entity>.<past-tense-verb>`.

## Structure

### Space

- **Definition:** A named Chatom installation unit that fixes a connection, table map, ID strategy, enabled capabilities, and models.
- **Not:** A UI panel, channel, tenant row, or database table.
- **PHP:** `Space`, `SpaceProvider`, `SpaceRegistry`, `SpaceDefinition`; **DB:** logical discriminator `space` where a cross-space record needs one, with no `spaces` table; **Wire:** `space` / `chatomspace`; **TS:** `Space`, `space`; **Config/CLI:** `chatom.spaces`, `chatom.default_space`, `chatom:space:*`.
- **Forbidden synonyms:** `panel`, `chat panel`. **Source:** D23.

### Channel

- **Definition:** An ordered conversation container inside one space.
- **Not:** A space, thread, realtime transport channel, or channel type.
- **PHP:** `Channel`; **DB:** `chatom_channels`, `channel_id`; **Wire:** `channel`; **TS:** `Channel`, `channelId`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `room`, `conversation` (both observed by the scan). **Source:** proposal P00.3.

### Channel type

- **Definition:** A stable kind that selects channel behavior and policy.
- **Not:** A PHP class name, space, feature flag, or plugin.
- **PHP:** `ChannelType`, `ChannelTypeDefinition`; **DB:** `chatom_channels.type`; **Wire:** `channel.type`; **TS:** `ChannelType`; **Config/CLI:** `chatom.channel_types`.
- **Forbidden synonyms:** `channel kind`. **Source:** proposal P00.3.

### Member

- **Definition:** One actor's membership state and role in a channel.
- **Not:** The actor itself, a generic user, or a participant list detached from membership state.
- **PHP:** `Member`; **DB:** `chatom_members`, `member_id`; **Wire:** `member`; **TS:** `Member`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `participant`, `channel participant`. **Source:** D23.

### Actor

- **Definition:** Any identity that performs or receives a Chatom action, resolved through its typed reference.
- **Not:** Necessarily an application user, member, sender, or agent.
- **PHP:** `Actor`, `ActorProvider`; **DB:** `<role>_type` + `<role>_id`; **Wire:** `{type,id}`; **TS:** `ActorRef`; **Config/CLI:** `chatom.actor_types`.
- **Forbidden synonyms:** `Chatable`, `chat actor`. The registered actor-type alias `user` remains valid. **Source:** D23, D31.

### Actor provider

- **Definition:** Resolver registered for one actor type, including batched hydration of actor references.
- **Not:** The actor, authentication guard, service provider, or generic user resolver.
- **PHP:** `ActorProvider`; **DB:** `n/a`; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** `chatom.actor_types`.
- **Forbidden synonyms:** `UserResolver`. **Source:** D31.

### Actor ref

- **Definition:** Immutable identity value `{type, id}`; equality uses both fields.
- **Not:** A hydrated model, membership, authorization principal, or bare scalar ID.
- **PHP:** `ActorRef`; **DB:** `<role>_type` + `<role>_id`; **Wire:** `{type,id}` and `chatomactor: "<type>:<id>"`; **TS:** `ActorRef`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `actor id`, `user id`. **Source:** D31.

### Actor type

- **Definition:** Registered stable alias identifying the provider that resolves an actor reference, such as `user` or `bot`.
- **Not:** An FQCN, actor kind, role, or database table name.
- **PHP:** `ActorType`; **DB:** `<role>_type`; **Wire:** `actor.type`; **TS:** `ActorType`; **Config/CLI:** `chatom.actor_types`.
- **Forbidden synonyms:** `morph type`, `model type`. **Source:** D31; PHP name proposal P00.3.

### Actor kind

- **Definition:** Behavioral classification `human|agent` used for origin and loop prevention.
- **Not:** Actor type, provider alias, authorization role, or storage discriminator.
- **PHP:** `ActorKind`; **DB:** `n/a`; **Wire:** `origin`; **TS:** `ActorKind`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `user type`. **Source:** D31; PHP name proposal P00.3.

## Messages and nodes

### Message

- **Definition:** A persisted entry in a channel feed, authored by one typed actor reference.
- **Not:** A delivery attempt, event envelope, document node, or realtime frame.
- **PHP:** `Message`; **DB:** `chatom_messages`, `message_id`; **Wire:** `message`; **TS:** `Message`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `chat message` (observed by the scan). **Source:** proposal P00.3.

### Message document

- **Definition:** The validated, versioned content tree stored by a message.
- **Not:** The message row, plain body projection, payload of an event, or mutable extension state.
- **PHP:** `MessageDocument`; **DB:** `chatom_messages.content`; **Wire:** `message.content`; **TS:** `MessageDocument`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `ChatomDocument`, `content document`. **Source:** proposal P00.3.

### Node

- **Definition:** One typed element in a message document.
- **Not:** A plugin, package, arbitrary JSON fragment, or database row.
- **PHP:** `MessageNode`; **DB:** `n/a`; **Wire:** `message.content.nodes[]`; **TS:** `MessageNode`; **Config/CLI:** `chatom.nodes`.
- **Forbidden synonyms:** `content block`. `Extension` remains valid for the Extension SPI. **Source:** D23; PHP name proposal P00.3.

### Extension node

- **Definition:** A message node whose stable type is registered by a plugin and may own child state.
- **Not:** Every node, the plugin itself, or its child-state row.
- **PHP:** `ExtensionNode`, `ExtensionNodeDefinition`; **DB:** plugin-owned child table when stateful; **Wire:** node `{type,version,data}`; **TS:** `ExtensionNode`; **Config/CLI:** `chatom.nodes`.
- **Forbidden synonyms:** `message extension`, `extension kind`. **Source:** proposal P00.3.

### Payload

- **Definition:** Validated value object representing one node's `data` field.
- **Not:** An event envelope, whole message document, untyped array, or persisted child state.
- **PHP:** `MessageNodePayload`; **DB:** node `data` JSON where persisted; **Wire:** node `data`; **TS:** `MessageNodePayload`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `ExtensionPayload`, `message extension payload`. **Source:** proposal P00.3.

### Interactive node

- **Definition:** Extension node that declares actions handled by its plugin.
- **Not:** Any stateful node, controller route, or frontend component.
- **PHP:** `InteractiveNode`; **DB:** `n/a`; **Wire:** node actions; **TS:** `InteractiveNode`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `actionable extension`. **Source:** proposal P00.3.

### Action

- **Definition:** Named, idempotent command directed at one interactive node instance.
- **Not:** HTTP controller action, pipeline stage, event, or arbitrary callback.
- **PHP:** `NodeAction`; **DB:** idempotency receipt target; **Wire:** `node.action`; **TS:** `NodeAction`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `extension action`. **Source:** proposal P00.3.

## Agents

### Agent

- **Definition:** Non-human actor that participates through registered trigger and handler SPI; `bot` is the conventional actor-type alias.
- **Not:** The handler, language model, queue job, or framework process.
- **PHP:** `Agent`; **DB:** host-owned table such as `bots` plus typed actor references; **Wire:** actor type `bot`; **TS:** `ActorRef`; **Config/CLI:** `chatom.agents`.
- **Forbidden synonyms:** `ChatAgent`, `chat bot`. **Source:** D31.

### Agent handler

- **Definition:** SPI that receives an eligible post-commit trigger and returns zero or more operations.
- **Not:** The agent identity, trigger policy, queue runtime, or model provider.
- **PHP:** `AgentHandler`; **DB:** `n/a`; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** handler FQCN in agent registration.
- **Forbidden synonyms:** `bot handler`. **Source:** D31.

### Trigger policy

- **Definition:** Pure rule deciding whether an event should invoke an agent.
- **Not:** Authorization policy, queue retry policy, prompt, or handler.
- **PHP:** `TriggerPolicy`; **DB:** `n/a`; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** agent registration.
- **Forbidden synonyms:** `bot trigger`. **Source:** D31.

### Origin

- **Definition:** Event provenance `human|agent`, derived from the operation's actor kind and preserved through follow-up work.
- **Not:** Actor type, event source URI, transport, or authentication method.
- **PHP:** `Origin`; **DB:** outbox event metadata; **Wire:** `origin`; **TS:** `Origin`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `machine origin`. **Source:** D31.

## Operations and events

### Operation

- **Definition:** One application command executed through a named invariant-preserving pipeline.
- **Not:** A database transaction, HTTP request, event, or queue job.
- **PHP:** `Operation`; **DB:** `n/a`; **Wire:** command-specific request; **TS:** operation command type; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `service action`. **Source:** proposal P00.3.

### Receipt

- **Definition:** A typed outcome proving how an operation was accepted, replayed, rejected, or conflicted.
- **Not:** Read state, delivery acknowledgement, HTTP response, or event.
- **PHP:** `ReceiptCode`; **DB:** `n/a`; **Wire:** operation result `receipt`; **TS:** `ReceiptCode`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** none; read state and webhook delivery use their qualified terms. **Source:** proposal P00.3.

### Idempotency receipt

- **Definition:** Durable operation fingerprint and result used to replay the same intent and reject key reuse with a different intent.
- **Not:** A read watermark, webhook delivery row, or generic cache entry.
- **PHP:** `IdempotencyReceipt`, `IdempotencyReceiptStore`; **DB:** `chatom_idempotency_receipts`; **Wire:** idempotency result; **TS:** `IdempotencyReceipt`; **Config/CLI:** `chatom.idempotency`.
- **Forbidden synonyms:** `OperationReceipt`, `operation receipt`. **Source:** D23.

### Outbox

- **Definition:** Transactional journal of facts awaiting asynchronous publication.
- **Not:** The queue, webhook journal, dead-letter table, or event bus.
- **PHP:** core `Outbox`; **DB:** core-owned `chatom_outbox`; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** `chatom.outbox`.
- **Forbidden synonyms:** `event queue`. **Source:** proposal P00.3.

### Event

- **Definition:** Immutable fact emitted after a successful state transition.
- **Not:** Command, operation, callback, queue job, or transport frame.
- **PHP:** domain event class; **DB:** outbox payload; **Wire:** CloudEvents envelope with `type=chatom.<entity>.<past-tense-verb>`; **TS:** generated event type; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** none; `notification` remains a valid downstream capability. **Source:** D26.

### Event family

- **Definition:** Registered set of related event types sharing audience and projection semantics.
- **Not:** PHP namespace, transport topic, event version, or plugin.
- **PHP:** `EventFamily`, `EventFamilyDefinition`; **DB:** `n/a`; **Wire:** stable family metadata; **TS:** generated event union; **Config/CLI:** plugin registration.
- **Forbidden synonyms:** `event group`. **Source:** proposal P00.3.

## Delivery

### Delivery

- **Definition:** At-least-once publication of an event to one external destination.
- **Not:** Event creation, realtime projection, operation receipt, or exactly-once guarantee.
- **PHP:** `Delivery`; **DB:** delivery-owned journal; **Wire:** Standard Webhooks request; **TS:** `n/a`; **Config/CLI:** `chatom-webhooks`.
- **Forbidden synonyms:** none; `dispatch` remains a valid implementation verb. **Source:** proposal P00.3.

### Webhook endpoint

- **Definition:** Registered HTTP destination, subscription, and signing policy for webhook delivery.
- **Not:** A route in the host app, a delivery attempt, or an event family.
- **PHP:** `WebhookEndpoint`; **DB:** `chatom_webhook_endpoints`; **Wire:** endpoint URL is not part of event data; **TS:** `WebhookEndpoint`; **Config/CLI:** webhook endpoint operations.
- **Forbidden synonyms:** `webhook target`. **Source:** proposal P00.3.

### Webhook delivery attempt

- **Definition:** One leased attempt to deliver one event to one webhook endpoint.
- **Not:** The durable event, endpoint, outbox row, or generic delivery capability.
- **PHP:** `WebhookDeliveryAttempt`; **DB:** `chatom_webhook_deliveries`; **Wire:** Standard Webhooks request; **TS:** `n/a`; **Config/CLI:** `chatom-webhooks`.
- **Forbidden synonyms:** `DeliveryAttempt`. **Source:** proposal P00.3.

### Realtime

- **Definition:** Product capability that projects committed events to connected clients.
- **Not:** Laravel broadcasting itself, durable delivery, or an event family.
- **PHP:** `Realtime`; **DB:** `n/a`; **Wire:** realtime channel carrying the event envelope; **TS:** realtime client; **Config/CLI:** realtime transport settings.
- **Forbidden synonyms:** none; `broadcasting` remains the canonical adapter package name. **Source:** proposal P00.3.

### Broadcast

- **Definition:** One framework transport operation used by the realtime capability.
- **Not:** The realtime capability, webhook delivery, domain event, or persistence stage.
- **PHP:** `Broadcast`; **DB:** `n/a`; **Wire:** transport frame; **TS:** `n/a`; **Config/CLI:** broadcast driver.
- **Forbidden synonyms:** none; `realtime` remains the canonical capability name. **Source:** proposal P00.3.

## Conversation state

### Presence

- **Definition:** Ephemeral availability state for a typed actor in a channel or space.
- **Not:** Membership, authentication status, typing, or durable event history.
- **PHP:** `Presence`; **DB:** `n/a`; **Wire:** `chatom.presence.changed`; **TS:** `Presence`; **Config/CLI:** presence store.
- **Forbidden synonyms:** `online status`. **Source:** proposal P00.3.

### Typing

- **Definition:** Ephemeral signal that an actor is composing content in a channel.
- **Not:** Presence, message draft storage, or operation progress.
- **PHP:** `Typing`; **DB:** `n/a`; **Wire:** `chatom.typing.started|stopped`; **TS:** `TypingState`; **Config/CLI:** typing TTL.
- **Forbidden synonyms:** `typing status`. **Source:** proposal P00.3.

### Read state

- **Definition:** A member's durable progress through a channel feed.
- **Not:** A delivery receipt, per-message acknowledgement row, or unread counter.
- **PHP:** `ReadState`; **DB:** member read-watermark columns; **Wire:** `read_state`; **TS:** `ReadState`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `read receipt`, `last read`. **Source:** proposal P00.3.

### Watermark

- **Definition:** Monotonic message reference forming the source of truth for read state.
- **Not:** Unread count, timestamp, delivery cursor, or pagination cursor.
- **PHP:** `ReadWatermark`; **DB:** `chatom_members.last_read_message_id`; **Wire:** `lastReadMessageId`; **TS:** `ReadWatermark`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `read cursor`. **Source:** proposal P00.3.

### Mention

- **Definition:** Durable relation from a message to a mentioned typed actor.
- **Not:** Plain `@text`, notification, membership, or agent trigger by itself.
- **PHP:** `Mention`; **DB:** `chatom_mentions`; **Wire:** `mention`; **TS:** `Mention`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `tagged user`. **Source:** proposal P00.3.

### Reaction

- **Definition:** One actor's idempotent emoji response to a message.
- **Not:** Message content, vote, action, or aggregate summary.
- **PHP:** `Reaction`; **DB:** `chatom_reactions`; **Wire:** `reaction`; **TS:** `Reaction`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `emoji reaction`. **Source:** proposal P00.3.

### Pin

- **Definition:** Durable channel relation marking a message for prominent retrieval.
- **Not:** Message flag, bookmark owned by one viewer, or moderation state.
- **PHP:** `Pin`; **DB:** `chatom_pins`; **Wire:** `pin`; **TS:** `Pin`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `pinned message`. **Source:** proposal P00.3.

### Thread

- **Definition:** Ordered sub-feed rooted at one message inside the same channel.
- **Not:** Channel, reply link alone, forum topic, or transport thread.
- **PHP:** `Thread`; **DB:** `chatom_messages.thread_root_id`; **Wire:** `threadRootId`; **TS:** `Thread`; **Config/CLI:** `n/a`.
- **Forbidden synonyms:** `conversation thread`. **Source:** proposal P00.3.

## Extensibility and operations

### Capability

- **Definition:** Stable, queryable behavior that the compiled runtime graph can provide.
- **Not:** Feature flag, package, plugin, permission, or service-container binding.
- **PHP:** `Capability`; **DB:** `n/a`; **Wire:** capability identifier where exposed; **TS:** `Capability`; **Config/CLI:** compiled plugin graph.
- **Forbidden synonyms:** none; `Ability` remains the authorization-policy term. **Source:** proposal P00.3.

### Feature

- **Definition:** Space-level switch that selects optional behavior or schema within already installed code.
- **Not:** Composer/npm package, plugin, capability, or authorization permission.
- **PHP:** `Feature`; **DB:** space definition; **Wire:** `n/a`; **TS:** `Feature`; **Config/CLI:** `chatom.spaces.*.features`.
- **Forbidden synonyms:** `package feature`. **Source:** proposal P00.3.

### Package

- **Definition:** Composer/npm distribution and ownership boundary.
- **Not:** Runtime plugin, feature flag, module namespace, or capability.
- **PHP:** package namespace root; **DB:** owns only its declared tables; **Wire:** `n/a`; **TS:** npm package; **Config/CLI:** package-owned config file.
- **Forbidden synonyms:** `module package`. **Source:** D21; proposal P00.3.

### Plugin

- **Definition:** Runtime extension registered through the Plugin SPI and compiled into the plugin graph.
- **Not:** Necessarily a separately published package, feature flag, service provider, or arbitrary callback.
- **PHP:** `Plugin`, `PluginManifest`, `PluginRegistrar`; **DB:** owns schema components it registers; **Wire:** plugin-defined stable IDs; **TS:** plugin exports when applicable; **Config/CLI:** plugin registration.
- **Forbidden synonyms:** `extension package`, `addon`. **Source:** proposal P00.3.

### Stage

- **Definition:** Named unit in one operation pipeline with declared phase, ordering, and side-effect class.
- **Not:** Laravel middleware, anonymous pipe, whole pipeline, or queue job.
- **PHP:** `Stage`, `StageDefinition`; **DB:** `n/a`; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** plugin registration.
- **Forbidden synonyms:** `middleware stage`; `pipe` remains valid in shell and transport contexts. **Source:** proposal P00.3.

### Pipeline

- **Definition:** Compiled ordered graph of mandatory core stages and constrained plugin stages for one operation.
- **Not:** A list of FQCNs, queue chain, HTTP middleware stack, or single stage.
- **PHP:** `OperationPipeline`; **DB:** transaction boundary around declared phases; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** compiled runtime definitions.
- **Forbidden synonyms:** `pipe list`, `middleware pipeline`. **Source:** proposal P00.3.

### Schema component

- **Definition:** Package-owned ordered collection of immutable schema steps.
- **Not:** Migration journal row, table builder, space, or whole database schema.
- **PHP:** `SchemaComponent`; **DB:** owns its declared tables and indexes; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** plugin registration, `chatom:schema:*`.
- **Forbidden synonyms:** `PanelTablesBuilder`, `ChatSchemaInstaller`, `schema installer`. **Source:** D23, proposal P00.3.

### Schema step

- **Definition:** Immutable, versioned, atomic schema transition within one component.
- **Not:** Mutable builder recipe, generated migration file, component, or automatic repair.
- **PHP:** `SchemaStep`; **DB:** deterministic migration name per space/component/step; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** `chatom:schema:status|sync`.
- **Forbidden synonyms:** none; a generated Laravel migration remains a valid carrier for a schema step. **Source:** proposal P00.3.

### Doctor

- **Definition:** Read-only diagnostic command that compares expected runtime/schema state with observed state.
- **Not:** Repair, migration, destructive cleanup, or health endpoint.
- **PHP:** `Doctor`; **DB:** read-only inspection; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** `chatom:doctor`, `chatom:schema:doctor`.
- **Forbidden synonyms:** none; a health check remains a separate runtime readiness concept. **Source:** proposal P00.3.

### Repair

- **Definition:** Explicit operator action that restores a named projection or reconciles a diagnosed mismatch.
- **Not:** Automatic destructive recovery, migration, retry, or doctor check.
- **PHP:** `Repair`, `ProjectionRebuilder`; **DB:** operation-specific writes; **Wire:** `n/a`; **TS:** `n/a`; **Config/CLI:** `chatom:repair`, `chatom:schema:repair`.
- **Forbidden synonyms:** `fix command`. **Source:** proposal P00.3.

## Rename decisions

| Before | After | Surfaces | Source / verdict |
|:--|:--|:--|:--|
| `Panel` | `Space` | php, db, wire, ts, config, cli, docs | D23 — accepted |
| `Chatable` | `Actor` | php, wire, ts, docs | D23 — accepted; audit's `ChatActor` is rejected because the package namespace already supplies context |
| `participants` | `members` | php, db, wire, ts, docs | D23 — accepted |
| `voice` | `voice-message` | php, wire, ts, config, docs | D23 — accepted for package, namespace, npm package, and node/plugin slug |
| config `extensions` | config `nodes` | config, docs | D23 — accepted; audit's `message_extensions` is rejected because nodes include core and plugin kinds |
| `OperationReceipt` | `IdempotencyReceipt` | php, db, ts, docs | D23 — accepted |
| `ChatAgent` | `Agent` | php, docs | D31 — accepted |
| `UserResolver` | `ActorProvider` | php, config, docs | D31 — accepted |
| `PanelTablesBuilder` | remove; redesign as `SchemaComponent` + `SchemaStep` | php, cli, docs | D23 — deletion/redesign, deliberately excluded from the mechanical rename list; audit's `ChatSchemaInstaller` is rejected because schema is declarative |
| `DefaultChatPanel` | `DefaultSpaceProvider` | php, config, docs | proposal P00.3 -> P00.4 |
| `PanelRegistry` | `SpaceRegistry` | php, docs | D23 — accepted |
| `ExtensionPayload` | `MessageNodePayload` | php, ts, docs | proposal P00.3 -> P00.4; more precise than audit's `MessageExtensionPayload` and applies to all nodes |
| `AttachExtensions` | `PersistExtensionNodeState` | php, docs | proposal P00.3 -> P00.4; accepts the audit intent and names the stateful effect |
| `DeliveryAttempt` | `WebhookDeliveryAttempt` | php, docs | proposal P00.3 -> P00.4; accepts the audit candidate |
| `ChatomDocument` | `MessageDocument` | php, wire, ts, docs | proposal P00.3 -> P00.4 |

## Audit candidate verdicts

Every G-05 candidate is resolved above: `PanelTablesBuilder` is removed in favor of schema
components/steps; `extensions` becomes `nodes` in config rather than `message_extensions`;
`ExtensionPayload` becomes `MessageNodePayload`; `AttachExtensions` becomes
`PersistExtensionNodeState`; `OperationReceipt` becomes `IdempotencyReceipt`; `Chatable`
becomes `Actor`; and `DeliveryAttempt` becomes `WebhookDeliveryAttempt`. The additional catalog
catalog proposal `DefaultChatPanel` becomes `DefaultSpaceProvider`; D23 already settles
`PanelRegistry` as `SpaceRegistry`. The forum package may keep its own qualified member concepts such as
`ForumMemberTrust`; those names do not redefine core `Member`.

## Preventive synonyms

The scan reports zero product occurrences for these forbidden forms, so they are preventive:
`chat actor`, `user type`, `model type`, `morph type`, `chat bot`, `bot handler`,
`event group`, `package feature`, `actionable extension`, `channel participant`,
`tagged user`, `content block`, `service action`, `machine origin`, `event queue`, `module package`,
`message extension payload`, `middleware pipeline`, `online status`, `fix command`,
`ChatSchemaInstaller`, `schema installer`, `middleware stage`, `conversation thread`, `bot trigger`,
`typing status`, and `webhook target`. `health check`, `ability`, `schema migration`, `pipe`,
`broadcasting`, `realtime`, `notification`, `dispatch`, and generic `extension` were removed from
the forbidden list because they are valid names for distinct accepted concepts.

## Machine-readable glossary

P03 consumes only this block. Prose and this block form one contract.

<!-- chatom-glossary-v1 -->
```yaml
id: chatom-glossary-v1
terms:
  - {term: space, php: Space, db: space, wire: space, ts: Space, config: chatom.spaces, forbidden: [panel, "chat panel"], renames: [{from: Panel, to: Space, surfaces: [php, db, wire, ts, config, cli, docs]}, {from: DefaultChatPanel, to: DefaultSpaceProvider, surfaces: [php, config, docs]}, {from: PanelRegistry, to: SpaceRegistry, surfaces: [php, docs]}]}
  - {term: channel, php: Channel, db: chatom_channels, wire: channel, ts: Channel, config: n/a, forbidden: [room, conversation], renames: []}
  - {term: channel-type, php: ChannelType, db: chatom_channels.type, wire: channel.type, ts: ChannelType, config: chatom.channel_types, forbidden: ["channel kind"], renames: []}
  - {term: member, php: Member, db: chatom_members, wire: member, ts: Member, config: n/a, forbidden: [participant, "channel participant"], renames: [{from: participants, to: members, surfaces: [php, db, wire, ts, docs]}]}
  - {term: actor, php: Actor, db: "<role>_type+<role>_id", wire: "{type,id}", ts: ActorRef, config: chatom.actor_types, forbidden: [Chatable, "chat actor"], renames: [{from: Chatable, to: Actor, surfaces: [php, wire, ts, docs]}]}
  - {term: actor-provider, php: ActorProvider, db: n/a, wire: n/a, ts: n/a, config: chatom.actor_types, forbidden: [UserResolver], renames: [{from: UserResolver, to: ActorProvider, surfaces: [php, config, docs]}]}
  - {term: actor-ref, php: ActorRef, db: "<role>_type+<role>_id", wire: "{type,id}", ts: ActorRef, config: n/a, forbidden: ["actor id", "user id"], renames: []}
  - {term: actor-type, php: ActorType, db: "<role>_type", wire: actor.type, ts: ActorType, config: chatom.actor_types, forbidden: ["morph type", "model type"], renames: []}
  - {term: actor-kind, php: ActorKind, db: n/a, wire: origin, ts: ActorKind, config: n/a, forbidden: ["user type"], renames: []}
  - {term: message, php: Message, db: chatom_messages, wire: message, ts: Message, config: n/a, forbidden: ["chat message"], renames: []}
  - {term: message-document, php: MessageDocument, db: chatom_messages.content, wire: message.content, ts: MessageDocument, config: n/a, forbidden: [ChatomDocument, "content document"], renames: [{from: ChatomDocument, to: MessageDocument, surfaces: [php, wire, ts, docs]}]}
  - {term: node, php: MessageNode, db: n/a, wire: message.content.nodes, ts: MessageNode, config: chatom.nodes, forbidden: ["content block"], renames: [{from: extensions, to: nodes, surfaces: [config, docs]}]}
  - {term: extension-node, php: ExtensionNode, db: plugin-owned, wire: "{type,version,data}", ts: ExtensionNode, config: chatom.nodes, forbidden: ["message extension", "extension kind"], renames: [{from: voice, to: voice-message, surfaces: [php, wire, ts, config, docs]}]}
  - {term: payload, php: MessageNodePayload, db: data, wire: data, ts: MessageNodePayload, config: n/a, forbidden: [ExtensionPayload, "message extension payload"], renames: [{from: ExtensionPayload, to: MessageNodePayload, surfaces: [php, ts, docs]}]}
  - {term: interactive-node, php: InteractiveNode, db: n/a, wire: actions, ts: InteractiveNode, config: n/a, forbidden: ["actionable extension"], renames: []}
  - {term: action, php: NodeAction, db: idempotency-target, wire: node.action, ts: NodeAction, config: n/a, forbidden: ["extension action"], renames: []}
  - {term: agent, php: Agent, db: host-owned, wire: bot, ts: ActorRef, config: chatom.agents, forbidden: [ChatAgent, "chat bot"], renames: [{from: ChatAgent, to: Agent, surfaces: [php, docs]}]}
  - {term: agent-handler, php: AgentHandler, db: n/a, wire: n/a, ts: n/a, config: agent-registration, forbidden: ["bot handler"], renames: []}
  - {term: trigger-policy, php: TriggerPolicy, db: n/a, wire: n/a, ts: n/a, config: agent-registration, forbidden: ["bot trigger"], renames: []}
  - {term: origin, php: Origin, db: outbox-metadata, wire: origin, ts: Origin, config: n/a, forbidden: ["machine origin"], renames: []}
  - {term: operation, php: Operation, db: n/a, wire: command-specific, ts: Operation, config: n/a, forbidden: ["service action"], renames: []}
  - {term: receipt, php: ReceiptCode, db: n/a, wire: receipt, ts: ReceiptCode, config: n/a, forbidden: [], renames: []}
  - {term: idempotency-receipt, php: IdempotencyReceipt, db: chatom_idempotency_receipts, wire: idempotency-result, ts: IdempotencyReceipt, config: chatom.idempotency, forbidden: [OperationReceipt, "operation receipt"], renames: [{from: OperationReceipt, to: IdempotencyReceipt, surfaces: [php, db, ts, docs]}]}
  - {term: outbox, php: Outbox, db: chatom_outbox, wire: n/a, ts: n/a, config: chatom.outbox, forbidden: ["event queue"], renames: []}
  - {term: event, php: DomainEvent, db: outbox.payload, wire: "chatom.<entity>.<past-tense-verb>", ts: Event, config: n/a, forbidden: [], renames: []}
  - {term: event-family, php: EventFamily, db: n/a, wire: event-family, ts: EventFamily, config: plugin-registration, forbidden: ["event group"], renames: []}
  - {term: delivery, php: Delivery, db: delivery-journal, wire: standard-webhooks, ts: n/a, config: chatom-webhooks, forbidden: [], renames: []}
  - {term: webhook-endpoint, php: WebhookEndpoint, db: chatom_webhook_endpoints, wire: n/a, ts: WebhookEndpoint, config: webhook-operations, forbidden: ["webhook target"], renames: []}
  - {term: realtime, php: Realtime, db: n/a, wire: realtime-channel, ts: RealtimeClient, config: realtime-transport, forbidden: [], renames: []}
  - {term: broadcast, php: Broadcast, db: n/a, wire: transport-frame, ts: n/a, config: broadcast-driver, forbidden: [], renames: []}
  - {term: presence, php: Presence, db: n/a, wire: chatom.presence.changed, ts: Presence, config: presence-store, forbidden: ["online status"], renames: []}
  - {term: typing, php: Typing, db: n/a, wire: "chatom.typing.started|stopped", ts: TypingState, config: typing-ttl, forbidden: ["typing status"], renames: []}
  - {term: read-state, php: ReadState, db: member-read-watermark, wire: read_state, ts: ReadState, config: n/a, forbidden: ["read receipt", "last read"], renames: []}
  - {term: watermark, php: ReadWatermark, db: chatom_members.last_read_message_id, wire: lastReadMessageId, ts: ReadWatermark, config: n/a, forbidden: ["read cursor"], renames: []}
  - {term: mention, php: Mention, db: chatom_mentions, wire: mention, ts: Mention, config: n/a, forbidden: ["tagged user"], renames: []}
  - {term: reaction, php: Reaction, db: chatom_reactions, wire: reaction, ts: Reaction, config: n/a, forbidden: ["emoji reaction"], renames: []}
  - {term: pin, php: Pin, db: chatom_pins, wire: pin, ts: Pin, config: n/a, forbidden: ["pinned message"], renames: []}
  - {term: thread, php: Thread, db: chatom_messages.thread_root_id, wire: threadRootId, ts: Thread, config: n/a, forbidden: ["conversation thread"], renames: []}
  - {term: capability, php: Capability, db: n/a, wire: capability, ts: Capability, config: compiled-plugin-graph, forbidden: [], renames: []}
  - {term: feature, php: Feature, db: space-definition, wire: n/a, ts: Feature, config: "chatom.spaces.*.features", forbidden: ["package feature"], renames: []}
  - {term: package, php: namespace-root, db: owned-tables, wire: n/a, ts: npm-package, config: package-owned, forbidden: ["module package"], renames: []}
  - {term: plugin, php: Plugin, db: registered-components, wire: plugin-ids, ts: plugin-exports, config: plugin-registration, forbidden: ["extension package", addon], renames: []}
  - {term: stage, php: StageDefinition, db: n/a, wire: n/a, ts: n/a, config: plugin-registration, forbidden: ["middleware stage"], renames: [{from: AttachExtensions, to: PersistExtensionNodeState, surfaces: [php, docs]}]}
  - {term: pipeline, php: OperationPipeline, db: transaction-boundary, wire: n/a, ts: n/a, config: compiled-runtime, forbidden: ["pipe list", "middleware pipeline"], renames: []}
  - {term: schema-component, php: SchemaComponent, db: owned-schema, wire: n/a, ts: n/a, config: plugin-registration, forbidden: [PanelTablesBuilder, ChatSchemaInstaller, "schema installer"], renames: [], removals: [{name: PanelTablesBuilder, replacement: "SchemaComponent+SchemaStep", surfaces: [php, cli, docs]}]}
  - {term: schema-step, php: SchemaStep, db: deterministic-migration, wire: n/a, ts: n/a, config: "n/a (CLI chatom:schema:status|sync)", forbidden: [], renames: []}
  - {term: doctor, php: Doctor, db: read-only, wire: n/a, ts: n/a, config: "chatom:doctor", forbidden: [], renames: []}
  - {term: repair, php: Repair, db: operation-specific, wire: n/a, ts: n/a, config: "chatom:repair", forbidden: ["fix command"], renames: []}
  - {term: webhook-delivery-attempt, php: WebhookDeliveryAttempt, db: chatom_webhook_deliveries, wire: standard-webhooks, ts: n/a, config: chatom-webhooks, forbidden: [DeliveryAttempt], renames: [{from: DeliveryAttempt, to: WebhookDeliveryAttempt, surfaces: [php, docs]}]}
```

## Verification

From the repository root:

```bash
python3 -c 'import pathlib,re,yaml; p=pathlib.Path("plans/2026.09.26-№1-CHATOM-STABLE-API/root/glossary.md"); m=re.search(r"<!-- chatom-glossary-v1 -->\s*```ya?ml\n(.*?)\n```", p.read_text(), re.S); assert m; d=yaml.safe_load(m.group(1)); assert d["id"] == "chatom-glossary-v1"; assert len(d["terms"]) >= 46; assert all(str(t.get("php", "")).strip() and str(t.get("wire", "")).strip() for t in d["terms"])'
grep -c '^### ' plans/2026.09.26-№1-CHATOM-STABLE-API/root/glossary.md
bash plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P00/scripts/synonym-scan.sh --out /tmp/synonym-counts.tsv
cmp /tmp/synonym-counts.tsv plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P00/synonym-counts.tsv
```
