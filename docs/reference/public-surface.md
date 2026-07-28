---
title: Public API surface
description: The frozen BC-covered surface of chatom — the Chatom facade, the Chatom\Contracts\* interfaces and the public data objects — and what changing any of it costs.
outline: [2, 3]
---

# Public API surface

chatom's public surface is everything a consumer application is entitled to depend on: the `Chatom\Facades\Chatom` facade, the interfaces under `Chatom\Contracts\**`, and the public data objects (`Chatom\Data\**`) that appear in those contracts' signatures. Changing the shape of any of it — a method signature, a parameter name, a return type, an added interface method — is a **breaking, major-version change**. Everything else (concrete service classes reached only through the facade, repositories, drivers reached only through the manager, pipeline internals, Eloquent models and query builders) is an implementation detail and carries no such guarantee.

This page documents the surface in its current, frozen form. For how a change to any of these elements is classified (additive/MINOR vs breaking/MAJOR), see [SemVer policy](/reference/semver-policy). For the executable mechanism that catches silent drift in this surface, see [API snapshot](/reference/api-snapshot).

[[toc]]

## What "public surface" means

A public surface guarantee only applies to an element that a consumer can actually reach and that is actively read or emitted somewhere in the codebase — an interface nobody calls, or a facade method nobody resolves, does not get a BC guarantee just because it exists in source. Three kinds of elements make up the frozen surface:

1. **The facade** — `Chatom\Facades\Chatom`, the single entry point a consumer application uses.
2. **The contracts** — the interfaces under `Chatom\Contracts\**`, the swap-seams for storage, drivers and extension points.
3. **The public data objects** — the `Chatom\Data\**` classes that travel through contract and facade signatures (commands like `SendMessageData`, read models like `PushNotificationData`).

::: warning Package boundary
Some contracts and their data objects belong to core; others cross into feature packages (attachments, presence, push, search, delivery) that ship separately. A contract's row below states which side of that boundary it lives on. See [Package structure](/architecture/structure) for the full composer graph and namespace scheme — only core ships today.
:::

## The `Chatom` facade

`Chatom\Facades\Chatom` is the only entry point a consumer application is expected to use directly. It proxies to the root manager (`Chatom\Chatom`), which holds one service instance per domain area.

```php
use Chatom\Facades\Chatom;

Chatom::channels();       // ChannelService
Chatom::messages();       // MessageService
Chatom::reactions();      // ReactionService
Chatom::pins();           // PinService
Chatom::readReceipts();   // ReadReceiptService
Chatom::panel('default'); // Panel
Chatom::panels();         // PanelRegistry
```

| Proxy | Returns | Notes |
|---|---|---|
| `channels(): ChannelService` | `ChannelService` | Channel CRUD, membership, archiving. |
| `messages(): MessageService` | `MessageService` | Send/edit/delete pipeline entry point. |
| `reactions(): ReactionService` | `ReactionService` | Add/remove/summarize reactions. |
| `pins(): PinService` | `PinService` | Pin/unpin, paginate pinned messages. |
| `readReceipts(): ReadReceiptService` | `ReadReceiptService` | Read-cursor tracking. |
| `panel(string $name = 'default'): Panel` | `Panel` | Resolves a named panel; throws `UnknownPanelException` on an unknown name — the throw is part of the contract, not an implementation detail. |
| `panels(): PanelRegistry` | `PanelRegistry` | The panel registry itself; its own surface is documented separately. |

Two capabilities that used to live on the facade — `typing()` and `presence()` — belong to the presence domain and are **not** part of the core facade. When the `chatom-presence` package is not installed, resolving them fails loud with a `MissingChatomPackageException` naming the package to install; there is no silent `null`. Once the package is installed, it exposes its own facade with its own `@method` docblock, governed by the same parity rule as core.

### Freezing rule: services, not interfaces

A proxy method is frozen by **return type of a concrete `final readonly` service class**, not by an interface. Services are orchestration, not a swap-seam: replacing `MessageService` would let a consumer bypass the send pipeline and, with it, channel-type grants, slow-mode and content validation — exactly the guarantees the core promises. Extension happens through the declared seams (pipes, panels, extensions), never by swapping the orchestrator out from under the facade.

Storage is the one place a swap-seam does exist, and that is precisely why repositories are **not** exposed on the facade at all (see below) — the seam is `bind()` in the container, not a facade proxy.

### What the facade deliberately does not expose

Each omission protects an invariant that direct access would break:

- **Repositories** (`Contracts\**Repository`) — a repository is the storage swap-seam, not a consumer-facing path. Exposing it on the facade would invite writes that bypass the send pipeline, and with them the channel-type grants, slow-mode and content validation the pipeline enforces.
- **The pipeline and pipes** (`MessagePipe`, `chatom.pipeline.send_message`) — pipe order and position are declared by the extension-point registry and must be deterministic regardless of which packages are installed; facade access would make order mutable at runtime.
- **Drivers** (`BroadcastDriver`, `PushDriver`, `SearchDriver`, `StorageDriver`, `PresenceStore`) and the manager itself — the driver axis is configuration-driven (`chatom.drivers.*`, config-cache safe); calling a driver directly, bypassing the owning service, would skip transactional guarantees (after-commit dispatch, idempotency).
- **Internal mechanism services** (`SenderAuthorization`, `MessageExtensionResolver`, `ViewerProjection`, `DocumentValidator`, `ExtensionActionService`, `IdStrategyResolver`) — these are internals that change with every behavior change in the core, not consumer-facing capabilities. Some of them do expose a contract *for feature packages* — that is an extension point, not a facade entry.
- **Eloquent models and the query builder** — a model reaches the consumer as a *value* returned by a service; the facade never hands out a query builder, which would make table shape part of the public contract before it is finalized.
- **Panel/type registries for writes beyond `panels()`** — the one supported registration path is FQCN strings in `chatom.panels` config (config-cache safe); there is no second, runtime-only registration path through the facade.

### Docblock/implementation parity rule

**The set of `@method` lines in the facade's docblock is identical to the set of public proxy methods on the root manager** — not just in count, but name-for-name, with matching return type, parameter list, parameter types, parameter **names**, and default values (parameter names are part of the contract, see [SemVer policy](/reference/semver-policy)). There are no exceptions: a manager method that shouldn't appear in the docblock shouldn't be public in the first place — it is either internal or doesn't exist on the manager at all. This rule applies to every package that ships its own facade, not only to core.

This is enforced mechanically, not by code review, at two levels:

1. **A cheap count gate** — number of `@method` lines vs. number of public proxy methods (excluding the constructor). Catches only a count mismatch, not a name/type/signature drift.
2. **A reflection-based parity test** — compares canonicalized signatures (name, return type, parameters with names and defaults) extracted from the manager via `ReflectionClass` against the docblock's `@method` entries, in both directions. The same test also resolves the `chatom` alias and calls every proxy, confirming the facade is actually live.

::: tip Fixing a parity mismatch
A red parity result is fixed by bringing the docblock in line with the implementation **if the proxy is a confirmed public method**, or by removing the proxy **if it is not**. Silently adding a docblock line to make the check pass, without a decision that the method should be public, is not a valid fix.
:::

The facade's proxy signatures and its `@method` docblock are both part of the [API snapshot](/reference/api-snapshot), so a silent drift between them does not survive snapshot regeneration.

## Contracts (`Chatom\Contracts\**`)

Every contract is transport-agnostic and, wherever it addresses a chat entity, works on scalar identifiers (`string|int`) rather than Eloquent models — so an implementation can target any backend. The table below summarizes the frozen catalog by name and purpose; see [Drivers reference](/reference/drivers) for the five driver contracts in full signature detail, and [Events and commands](/reference/events-and-commands) for the data objects the message-oriented contracts pass around.

| Interface | Purpose | Side |
|---|---|---|
| `Chatable` | Minimal actor projection a host model implements to participate in chatom (`getChatomId`, `getChatomName`, `getChatomAvatar`) — chatom is deliberately not an identity system, so it never requires inheriting a chatom user model. | core |
| `ChatAgent` (extends `Chatable`) | Marks an actor as a bot/agent and supplies a `handlerKey()` resolved through the agent handler registry. | core |
| `AgentHandler` | The seam a bot integration implements to answer an incoming message; response travels as a `SendMessageData`, not a raw string, so it goes through the same send path as a human reply. | core |
| `IdStrategy` | Defines the identifier representation for chat tables (`key()`, `reference()`, `actor()`, `cast()`, `modelConcern()`) — the seam behind the id-strategy configuration axis (UUID, ULID, auto-increment bigint). | core |
| `UserResolver` | Resolves an actor from an inbound HTTP request (`resolveFromRequest`). | core |
| `Channels\ChannelRepository` | Channel storage: create/update/delete/find, direct-channel lookup, pagination, archive/unarchive. | core |
| `Channels\ChannelMemberRepository` | Channel membership and read-cursor storage: add/remove member, role changes, mute, membership queries, read-marking — split out from `ChannelRepository` so a consumer replacing channel storage is not forced to also reimplement membership. | core |
| `Drivers\BroadcastDriver` | Realtime fan-out to a channel, a user, or a presence channel; `void` returns are a deliberate "fire-and-forget after commit" guarantee, not an omission. | core (contract) / chatom-delivery (broadcast drivers) |
| `Drivers\PushDriver` | Push notification delivery, single and bulk (`send`, `sendBulk`). | core (contract) / chatom-push |
| `Drivers\SearchDriver` | Full-text indexing and search over messages; `search()` returns message identifiers, not hydrated models — hydration is the caller's job so the contract works for both DB-backed and external search engines. | core (contract) / chatom-search |
| `Drivers\StorageDriver` | File storage: `store()` returns an opaque locator (not necessarily a public URL), `delete()` and `temporaryUrl()` take that locator. | core (contract) / chatom-attachments |
| `Extensions\ExtensionHandler` | Handles an interactive extension action against an extension instance and an acting `Chatable`, returning an array payload. | core |
| `Extensions\ExtensionPayload` | The data-object contract an extension payload implements: static `rules()` (available before hydration), static `fromArray()`, instance `toArray()`. | core |
| `Extensions\ProvidesViewerProjection` | Batched per-viewer projection of extension instances on a page — one call per page render, not one call per instance. | core |
| `Mentions\MentionRepository` | Mention storage: paginated mentions for a user, storing mentions for a sent message. | core |
| `Messages\MessagePipe` | One stage of the send pipeline: `handle(SendMessageData $data, Closure $next): Message`. Rejection is expressed by throwing, not by returning a falsy value. | core |
| `Messages\MessageRepository` | Message storage: create/find/find-by-client-id/update/history/latest-in-channel/unread-count, plus separate author-initiated and moderation-initiated delete transitions. | core |
| `Pins\PinRepository` | Pin storage: pin/unpin (idempotent — a repeat pin is not a new state transition) and paginate pinned messages for a channel. | core |
| `Presence\PresenceStore` | Ephemeral presence storage scoped by a named scope (`online`, `typing:{channelId}`, …): `touch`, `forget`, `has`, batched `hasMany`, `members`, `lastTouchedAt`. Enumeration by key pattern is not part of the contract. | core (contract) / chatom-presence |
| `Reactions\ReactionRepository` | Reaction storage: add/remove (idempotent), reactions for a message, aggregate summary, and a batched per-viewer "my reactions" overlay for a page of messages. | core |

::: warning Attachment contracts move with their domain
`Attachments\AttachmentProbe` and `Attachments\AttachmentStoreRepository` are not part of core — the attachment domain as a whole belongs to the `chatom-attachments` package, and its contracts move with it rather than staying behind as an orphaned core interface.
:::

::: tip Full method signatures
This table summarizes each contract's purpose and package placement, which is the level of detail available consistently across the whole catalog. For the five driver contracts, full method signatures are documented in [Drivers reference](/reference/drivers). Signatures for the remaining contracts follow the same conventions used throughout the codebase — scalar `string|int` identifiers for entities, a trailing `?string $panel = null` on identifier-based methods, `?int $limit = null` defaulting to `chatom.pagination.default_limit` — and are canonicalized exactly in the [API snapshot](/reference/api-snapshot) rather than restated here.
:::

## Public data objects

These `Chatom\Data\**` classes travel through facade and contract signatures and are covered by the same BC guarantee as the contracts that reference them.

| Data object | Role |
|---|---|
| `Messages\SendMessageData` | The command that starts a send: the input to `MessageService::send()`, `MessagePipe::handle()`, and an agent's reply. |
| `Messages\EditMessageData` | The command for editing an existing message. |
| `Messages\PushNotificationData` | The read model passed to `PushDriver::send()`/`sendBulk()`. It stays in core even though the push driver itself ships in `chatom-push`, because a type referenced by a contract that remains a declared driver axis in core stays with that axis rather than forcing core to import from a feature package's namespace. |
| `Channels\CreateChannelData` | The command for creating a channel. |
| `Channels\QueryChannelsData` | The query/filter object for listing channels. |
| `Attachments\AttachmentData` | The value object describing a stored attachment (belongs to the attachments domain; ships with `chatom-attachments`). |
| `Extensions\ImageData`, `Extensions\LinkCardData` | Built-in `ExtensionPayload` implementations for the image and link-card extensions. |

See [Events and commands](/reference/events-and-commands) for how `SendMessageData` and friends flow through the event system, and [REST API reference](/reference/rest-api) for how these map onto request/response bodies.

## See also

- [SemVer policy](/reference/semver-policy) — what counts as a breaking change for each element on this page.
- [API snapshot](/reference/api-snapshot) — the executable, reflection-based test that guards this surface against silent drift.
- [Drivers reference](/reference/drivers) — full signatures for the five driver contracts and the manager that resolves them.
- [REST API reference](/reference/rest-api) — the HTTP surface built on top of these services and data objects.
- [Events and commands](/reference/events-and-commands) — the event payloads that carry these data objects across the send pipeline.
