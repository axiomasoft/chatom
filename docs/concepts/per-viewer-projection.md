---
title: Per-viewer projection
description: The read-time viewer_state overlay — own reactions, per-extension state, a read bit and edit/delete capabilities — computed per viewer, never persisted, in O(k) batched queries; plus the extension framework it plugs into.
outline: [2, 3]
---

# Per-viewer projection

A message is a **shared** record: one canonical row, cacheable, identical for everyone. But some of what a client needs to render is **viewer-specific** — *did I react? did I vote in this poll? have I read this? may I edit or delete it?* chatom answers those without fanning a row out per recipient: it computes a thin **`viewer_state`** overlay at **read time**, per viewer, and nests it into each `MessageResource`.

This page describes that overlay — its contract, exactly what it carries, and the extension framework that lets a new kind opt into it.

[[toc]]

## The two-layer model

Every read splits into two layers:

1. **The shared canonical record** — the message row and its shared aggregates (`reaction_summary`, a poll's tallies, a forum post's vote `score`). Identical for all viewers, safe to cache globally.
2. **The thin per-viewer overlay** — computed at read time from the acting viewer's own rows, never written back. Merged onto the resource as `viewer_state`.

`Chatom\Messages\Contracts\MessageViewerProjection` builds layer 2. It is a read-only Service-layer evaluator: it persists **nothing**, accepts no `Request`, and the merged page is never cached globally — so one viewer's state can never leak into another's response.

```php
public function forPage(
    SpaceId $space,
    ActorRef $viewer,
    array $messages,
    ?ChannelId $singleChannel = null,
): array // message id => ViewerMessageState, sparse
```

The controller calls `forPage()` once for the whole page, then attaches `($map[$messageId]?->data) ?? []` onto each `MessageResource`.

## The contract

The projection is bound by five invariants:

- **Sparse.** A message with no viewer state is **omitted** from the map, and each sub-key is present only when it has a value. A viewer who has not reacted, voted or is not a member contributes an empty (`null`) `viewer_state`.
- **Read-time only.** It augments the resource on the way out; it is **never** written to canonical storage. A re-read for a *different* viewer yields that viewer's own projection.
- **No leak between viewers.** Because the overlay is per-request and the merged page is never globally cached, viewer A's `own_reactions` / `vote` / `read` bit never reaches viewer B.
- **O(k), not O(n·k).** Every concern is a **single batched query over the whole page's id set** — never a per-message lazy load. A 50-message page costs one reaction query, plus one query per distinct stateful extension-node on the page, plus at most one shared membership lookup — never one query per message or per node.
- **Enforcement parity.** The `capabilities` bits mirror the policy **exactly** — the projection is never more liberal than what the write path enforces.

## What `viewer_state` carries

For a message on a channel history page, `viewer_state` may carry any of:

```json
{
  "read": true,
  "capabilities": { "can_edit": true, "can_delete": true },
  "own_reactions": ["👍", "🎉"],
  "poll": {
    "poll-1": { "voted": true, "option_ids": ["opt-a"] }
  }
}
```

### `own_reactions`

The emoji the acting viewer has placed on this message — **one query** (`WHERE message_id IN (…) AND user_id = :viewer`) across the whole page. Absent when the viewer has reacted to nothing.

### `read` — the read overlay

A per-message boolean: **is this message at or before the viewer's watermark?** It is derived from the viewer's **one** membership cursor (`last_read_message_id`) resolved once for the page — the channel is fixed per history request, so a single `memberOf()` lookup feeds the whole page.

A message is `read` when its `created_at` is `<=` the cursor **message's** `created_at` — the **same reference `countUnread` uses**, so the per-message `read` bit and the channel's `unread_count` partition the page identically.

::: tip Why the cursor message, not `last_read_at`
The overlay compares against the cursor message's `created_at`, deliberately **not** `last_read_at` — `markRead()` stamps `last_read_at` with `now()`, which drifts *past* later messages when a partial `upTo` is marked and would disagree with the unread badge. The viewer's own messages and silent messages are omitted (mirroring `countUnread`'s sender/silent exclusion). A never-read viewer reads nothing; a non-member gets no `read` overlay at all.
:::

### `capabilities` — edit / delete

`{ can_edit, can_delete }`, derived at read time from the viewer's membership cursor + the channel type's grant matrix + a per-message ownership check. This **mirrors `MessagePolicy` exactly** and must never drift from it:

| Capability | Rule | Mirrors |
| --- | --- | --- |
| `can_edit` | owns **and** `EditOwnMessage` grant | `MessagePolicy::update()` |
| `can_delete` | `DeleteOwnMessage` (owner) **or** `DeleteAnyMessage` (non-owner) grant | `MessagePolicy::delete()` |

Drift is prevented structurally: the projection calls the **same evaluator** the policy calls (`SenderAuthorization::allows` — the mute check + the role/action matrix). The only inline boolean is the ownership predicate, identical to `MessagePolicy::owns()` (`sender_id === viewer`). The channel type is resolved **once** for the whole history request. When the viewer is not a member (or the page is a standalone resource with no `channelId`), the `capabilities` block is skipped entirely.

::: warning `capabilities` is only populated for a single-channel page
`forPage()` resolves capabilities and the read overlay against **one** `$channelId`. Do not pass a `channelId` for a cross-channel / mixed-type page (a future search resource) — capabilities would be computed against the wrong channel type. On such a page, leave `channelId` null and the two channel-scoped overlays are simply omitted.
:::

### Per-extension state

For every **stateful** extension-node present on the page, the projection calls the kind's handler once with all the page's instances and nests the result under the kind's local group name, keyed by instance id:

```json
"poll": { "poll-1": { "voted": true, "option_ids": ["opt-a"] } }
```

State is keyed by **both** `(messageId, instanceId)` — a document-node `instanceId` is unique only *within* a message, so two messages on a page reusing the same node id never cross over.

### Forum adds `can_accept`

The forum extends the shared `capabilities` block with its own `can_accept` bit for a topic's posts, computed through the **same evaluator the accept endpoint enforces** (`ForumTopicAuthorization::canAcceptAnswer`) — never reimplemented inline. It is merged only when the core `capabilities` block already exists (i.e. the viewer is a member), so `viewer_state` stays sparse. See [Forum](/packages/forum/#show-a-topic).

## The `ProvidesViewerProjection` contract

A stateful extension-node opts into the overlay by having its handler implement `Chatom\Documents\Contracts\ProvidesViewerProjection`:

```php
interface ProvidesViewerProjection
{
    /**
     * @param  array<int, array{messageId: string, instanceId: string}>  $instances
     * @return array<string, array<string, array<string, mixed>>> messageId => instanceId => projection
     */
    public function projectForViewer(string $viewerId, array $instances): array;
}
```

It is **deliberately segregated** from `ExtensionHandlerV2` — a render-only kind (like `chatom.voice-message`) has no viewer state and is never forced to grow a no-op method. The `MessageViewerProjection` service groups the page's nodes by kind and calls `projectForViewer()` **only** on handlers that implement the interface.

The one rule that keeps the read path O(k): the method is handed the **whole page's instances at once** and must answer in **one batched query** (`WHERE (message_id, instance_id) ∈ pairs AND viewer = :viewer`) — never a per-instance loop. An instance the viewer never interacted with may be omitted (absence = no state).

::: tip Example: the poll kind
`chatom.poll`'s handler implements `projectForViewer` and returns `{ voted, option_ids }` per instance the viewer voted on — `voted: true` with the chosen `option_ids`. That is the `viewer_state.poll.<instanceId>` block above. The shared tallies ride the message's canonical `data`, never the overlay.
:::

## The extension framework

An extension **kind** is described by one `Chatom\Documents\NodeDefinition` — a `final readonly` value object holding cheap, synchronous, app-global facts about a node type. Like `ChannelTypeDefinition` it is **config-cache safe**: every field is a scalar, an enum or a class-string. A plugin contributes it with `PluginRegistrar::node()`; the plugin graph compiler validates it at boot, so a malformed definition fails fast with a `NODE_*` code (see [Plugins](/advanced/plugins#nodes)).

```php
NodeDefinition::make('chatom.poll')          // `vendor.kind`, the registry key
    ->version(1)
    ->codec(PollCodec::class)                // NodeCodec: data <-> typed payload, or none
    ->storage(NodeStorage::ChildState, PollExtension::class, 'poll') // where instance state lives
    ->reference(ReferencePolicy::Snapshot)
    ->interactive(PollHandler::class)        // ExtensionHandlerV2: opts into an action round-trip
    ->kind(NodeKind::Block);
```

### Storage modes

The `storage` field decides where a kind's instance state lives:

| `NodeStorage` case | Value | State lives in |
| --- | --- | --- |
| `ChildState` | `child_state` | a per-kind typed child table keyed by `instanceId` (requires a state model and the id of the plugin's schema component). |
| `Inline` | `inline` | the document node's `attrs` — no row, no join. |
| `External` | `external` | data stored elsewhere (e.g. an existing chatom attachment) the node points at; the node carries no state of its own. |

`chatom.voice-message` is an `External` kind (it points at an audio attachment); a stateful, interactive kind like `chatom.poll` is `ChildState`. The plugin graph compiler guards the pairing (`NODE_CHILD_STATE`): a `ChildState` node **must** name a state model and a schema component of its plugin, and any other storage **must not** (a model on a rowless kind would silently never be used).

### The other fields

| Field | Values | Meaning |
| --- | --- | --- |
| `reference` | `ReferencePolicy::Snapshot` \| `Reference` \| `Both` | how a shared source object is referenced — a frozen copy, a live pointer, or both. |
| `kind` | `NodeKind::Block` \| `Inline` | whether the node sits on its own line or inside a paragraph. |
| `handler` | class-string \| `null` | the `ExtensionHandlerV2` that owns the action round-trip; setting it makes the node interactive. |
| `codec` | class-string \| `null` | the `NodeCodec` that decodes the node's `data` into a `MessageNodePayload` (null for payload-less kinds). |
| `upgraders` | `list<class-string>` | one `NodeUpgrader` per past version, applied when stored data is older than `version`. |

Registration is config-cache safe by design — a plugin contributes its nodes in `Plugin::register()`; the compiled plugin graph is part of the definitions cache, and the `NodeRegistry` is built from it, so a node a plugin contributes behaves exactly like a built-in one. A slug cannot be redefined: two contributions of one slug fail the graph compile (`PLUGIN_DUPLICATE_CONTRIBUTION node`).

## Where it plugs in

The projection runs on the read paths that nest `viewer_state`:

- **Core message history** (`GET channels/{id}/messages`) — `MessageController` calls `MessageViewerProjection::forPage()` with the fixed `ChannelId`.
- **Forum topic show** (`GET forum/topics/{slug}`) — the forum controller calls the same `forPage()`, then merges its non-core concerns (the vote `viewer_state.vote`, `can_accept`) alongside it.

## See also

- [Channels & messages](/concepts/channels-and-messages) — the `MessageResource` that carries `viewer_state` and the `MessagePolicy` the capabilities mirror.
- [Voice messages](/packages/voice-message/) — a render-only `storage:attachment` extension-node.
- [Forum (Q&A)](/packages/forum/) — the forum's `vote` and `can_accept` additions to the overlay.
- [Realtime broadcasting](/packages/core/broadcasting#viewer-scoped-events) — the `viewer.read` and `viewer.extension_state` events that push overlay transitions to a viewer's other sessions.
