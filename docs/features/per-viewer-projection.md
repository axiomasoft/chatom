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

`Chatom\Messages\ViewerProjection` builds layer 2. It is a read-only Service-layer evaluator: it persists **nothing**, accepts no `Request`, and the merged page is never cached globally — so one viewer's state can never leak into another's response.

```php
public function forPage(
    iterable $messages,
    Chatable $viewer,
    ?string $panel = null,
    ?string $channelId = null,
): array // message id => viewer_state, sparse
```

The controller calls `forPage()` once for the whole page, then stashes `$map[$messageId] ?? []` onto each `MessageResource`.

## The contract

The projection is bound by five invariants:

- **Sparse.** A message with no viewer state is **omitted** from the map, and each sub-key is present only when it has a value. A viewer who has not reacted, voted or is not a member contributes an empty (`null`) `viewer_state`.
- **Read-time only.** It augments the resource on the way out; it is **never** written to canonical storage. A re-read for a *different* viewer yields that viewer's own projection.
- **No leak between viewers.** Because the overlay is per-request and the merged page is never globally cached, viewer A's `own_reactions` / `vote` / `read` bit never reaches viewer B.
- **O(k), not O(n·k).** Every concern is a **single batched query over the whole page's id set** — never a per-message lazy load. A 50-message page costs one reaction query, plus one query per distinct stateful extension kind on the page, plus at most one shared membership lookup — never one query per message or per node.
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

A per-message boolean: **is this message at or before the viewer's read cursor?** It is derived from the viewer's **one** membership cursor (`last_read_message_id`) resolved once for the page — the channel is fixed per history request, so a single `memberOf()` lookup feeds the whole page.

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

For every **stateful** extension kind present on the page, the projection calls the kind's handler once with all the page's instances and nests the result under the kind's local group name, keyed by instance id:

```json
"poll": { "poll-1": { "voted": true, "option_ids": ["opt-a"] } }
```

State is keyed by **both** `(messageId, instanceId)` — a document-node `instanceId` is unique only *within* a message, so two messages on a page reusing the same node id never cross over.

### Forum adds `can_accept`

The forum extends the shared `capabilities` block with its own `can_accept` bit for a topic's posts, computed through the **same evaluator the accept endpoint enforces** (`ForumTopicAuthorization::canAcceptAnswer`) — never reimplemented inline. It is merged only when the core `capabilities` block already exists (i.e. the viewer is a member), so `viewer_state` stays sparse. See [Forum](/features/forum#show-a-topic).

## The `ProvidesViewerProjection` contract

A stateful extension kind opts into the overlay by having its handler implement `Chatom\Documents\Contracts\ProvidesViewerProjection`:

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

It is **deliberately segregated** from `ExtensionHandler` — a render-only kind (like `chatom.voice-message`) has no viewer state and is never forced to grow a no-op method. The `ViewerProjection` hook groups the page's nodes by kind and calls `projectForViewer()` **only** on handlers that implement the interface.

The one rule that keeps the read path O(k): the method is handed the **whole page's instances at once** and must answer in **one batched query** (`WHERE (message_id, instance_id) ∈ pairs AND viewer = :viewer`) — never a per-instance loop. An instance the viewer never interacted with may be omitted (absence = no state).

::: tip Example: the poll kind
`chatom.poll`'s handler implements `projectForViewer` and returns `{ voted, option_ids }` per instance the viewer voted on — `voted: true` with the chosen `option_ids`. That is the `viewer_state.poll.<instanceId>` block above. The shared tallies ride the message's canonical `data`, never the overlay.
:::

## The extension framework

An extension **kind** is described by one `Chatom\Documents\Data\ExtensionTypeDefinition` — a `final readonly` value object holding cheap, synchronous, app-global facts about a node type. Like `ChannelTypeDefinition` it is **config-cache safe**: every field is a scalar or class-string, hydrated through `fromArray()` from the `chatom.extensions` config block, and guarded at construction so a malformed definition fails fast at boot.

```php
new ExtensionTypeDefinition(
    slug: 'chatom.poll',        // `vendor.kind`, the registry key
    version: 1,
    payload: PollData::class,   // ExtensionPayload contract, or null
    interactive: true,          // opts into an action round-trip
    storage: 'child_table',     // where instance state lives
    referencePolicy: 'snapshot',
    handler: PollHandler::class, // ExtensionHandler, required when interactive
    nodeKind: 'block',
    model: PollExtension::class, // required for child_table, forbidden otherwise
);
```

### Storage modes

The `storage` field decides where a kind's instance state lives:

| Constant | Value | State lives in |
| --- | --- | --- |
| `STORAGE_CHILD_TABLE` | `child_table` | a per-kind typed child table keyed by `instanceId` (requires a `model`). |
| `STORAGE_INLINE` | `inline` | the document node's `attrs` — no row, no join. |
| `STORAGE_ATTACHMENT` | `attachment` | an existing chatom attachment the node points at; the node carries no state of its own. |

`chatom.voice-message` is a `STORAGE_ATTACHMENT` kind (it points at an audio attachment); a stateful, interactive kind like `chatom.poll` is `STORAGE_CHILD_TABLE`. The definition guards the pairing: a `child_table` kind **must** name a child model, and an `inline`/`attachment` kind **must not** (a model on a rowless kind would silently never be used).

### The other fields

| Field | Values | Meaning |
| --- | --- | --- |
| `reference_policy` | `snapshot` \| `reference` \| `both` | how a shared source object is referenced — a frozen copy, a live pointer, or both. |
| `node_kind` | `block` \| `inline` | whether the node sits on its own line or inside a paragraph. |
| `interactive` | `bool` | whether the kind has an action round-trip; when `true`, a `handler` is required. |
| `payload` | class-string \| `null` | the `ExtensionPayload` that validates/hydrates the node's `data` (null for payload-less kinds). |

Registration is config-cache safe by design — a companion package (`axiomasoft/chatom-voice-message`, the poll package) pushes its definition block onto `chatom.extensions` in `register()`, **before** the registry singleton is lazily built, so `ExtensionRegistry::fromConfig` hydrates it exactly like a host-declared kind. A host app that pre-declares the same slug always wins.

## Where it plugs in

The projection runs on the read paths that nest `viewer_state`:

- **Core message history** (`GET channels/{id}/messages`) — `MessageController` calls `ViewerProjection::forPage()` with the fixed `channelId`.
- **Forum topic show** (`GET forum/topics/{slug}`) — the forum controller calls the same `forPage()`, then merges its non-core concerns (the vote `viewer_state.vote`, `can_accept`) alongside it.

## See also

- [Channels & messages](/concepts/channels-and-messages) — the `MessageResource` that carries `viewer_state` and the `MessagePolicy` the capabilities mirror.
- [Voice messages](/features/voice-message) — a render-only `storage:attachment` extension kind.
- [Forum (Q&A)](/features/forum) — the forum's `vote` and `can_accept` additions to the overlay.
- [Realtime broadcasting](/realtime/broadcasting#viewer-scoped-events) — the `viewer.read` and `viewer.extension_state` events that push overlay transitions to a viewer's other sessions.
