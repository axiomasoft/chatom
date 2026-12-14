---
title: Polls
description: The axiomasoft/chatom-poll package — an interactive poll extension node with a server-authoritative vote round-trip, live per-option tallies broadcast as extension.updated, and a per-viewer voted overlay carried in viewer_state, never in the shared data.
outline: [2, 3]
---
<!-- Generated from packages/poll/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Polls

`axiomasoft/chatom-poll` adds an **interactive poll** to chatom: an `extension` node of kind `chatom.poll` that carries a question and its options, collects one ballot per voter through a **server-authoritative** action round-trip, and keeps a live per-option tally. It is the **interactive worked dogfood** of the [extension framework](/concepts/per-viewer-projection#the-extension-framework) — where `chatom.voice-message` is the render-only, zero-state end of that axis, `chatom.poll` is the stateful, `interactive` end: it owns a handler, a child table and a per-viewer projection.

It adds **no new engine**: a poll *is* a node in a message document, a vote *is* an [action](/concepts/per-viewer-projection), the gate is the `InteractWithExtension` [grant](/concepts/members-and-grants) on the channel, and the live tally rides the message's shared canonical `data`. The one genuinely new thing is the **vote transition** — who may vote, what a re-vote means, and where the per-viewer `voted` bit lives.

[[toc]]

## Installing the package

```bash
composer require axiomasoft/chatom-poll
npm install @axiomasoft/chatom @axiomasoft/chatom-poll
php artisan chatom:schema:sync
php artisan migrate
```

The `Chatom\Poll\PollServiceProvider` is auto-discovered and registers one plugin, `Chatom\Poll\PollPlugin` (`chatom.poll`, see [Plugins](/advanced/plugins)). The plugin:

1. **Declares the `chatom.poll` node** with `PluginRegistrar::node()` — a readonly `NodeDefinition`, config-cache safe. This is what makes the document allowlist accept a `chatom.poll` node, `PersistExtensionNodeState` resolve its child model, and `ExtensionActionService` route a `vote` to `PollHandler`.
2. **Declares the poll schema component** (the instance child table and the per-ballot votes table) and the `PollTallyRebuilder` projection rebuilder.

The provider only loads the two migrations in `boot()` (`loadMigrationsFrom`).

The Composer package depends on `axiomasoft/chatom ^1.0`; core never depends back. The npm package provides `/vue` and `/react` renderers, each with its own `/style.css` export.

## The `chatom.poll` extension-node

The kind is declared in `PollNode::definition()` — one readonly `NodeDefinition`:

| Field | Value | Meaning |
| --- | --- | --- |
| `version` | `1` | |
| `codec` | `PollCodec::class` | hydrates the node's `data` into `PollData` (question / options / multiselect flag), which validates it |
| `interactive` | `PollHandler::class` | opts into an action round-trip and owns the `vote` transition and the per-viewer projection |
| `storage` | `NodeStorage::ChildState` + `PollExtension::class` + schema component `poll` | instance state lives in a per-kind typed child row keyed by `instanceId` |
| `reference` | `ReferencePolicy::Snapshot` | the poll config is frozen into the document node when the message is sent |
| `kind` | `NodeKind::Block` | its own line |

See [the extension framework](/concepts/per-viewer-projection#the-extension-framework) for what each field means and the guards on the pairing (a `child_state` node **must** name a state model and the schema component of its own plugin).

### The poll node

`PollData` is a hand-rolled `final readonly` DTO (no data-object library). It is the **immutable configuration** frozen into the document node when the poll is sent — the question, its options and whether more than one may be picked:

```json
// a chatom.poll node in a message document
{
  "type": "extension",
  "attrs": {
    "ext": "chatom.poll",
    "instanceId": "p1",
    "version": 1,
    "fallbackText": "Poll: Tabs or spaces?",
    "data": {
      "question": "Tabs or spaces?",
      "options": [
        { "id": "tabs", "label": "Tabs" },
        { "id": "spaces", "label": "Spaces" }
      ],
      "allowMultiselect": false
    }
  }
}
```

The node's `data` is validated at the **write boundary** by `DocumentValidator` against `PollData::rules()`; a violation rejects the whole send (`extension_payload_invalid`):

| Field | Rules | Notes |
| --- | --- | --- |
| `question` | `required, string, max:255` | |
| `options` | `required, array, min:2, max:10` | A two-way choice up to a ten-way one. |
| `options.*.id` | `required, string, max:64` | The **durable contract**: the vote `value` and the tally key. It must survive a label edit — so the client sets a stable id, never a positional index. |
| `options.*.label` | `required, string, max:255` | The human label. |
| `allowMultiselect` | `nullable, boolean` | Default `false` (single-select). |

::: warning Option ids must be unique
Two options sharing an `id` would silently merge their tally counts, so a cross-element uniqueness rule rejects duplicate ids (`The poll options must have unique ids.`) — a plain array rule cannot express that, so it is a closure rule.
:::

::: tip The config is frozen; only the aggregate is stored
The poll **config** (question / options / `allowMultiselect`) lives only in the frozen document node — never in the instance child row. The child row's `data` column is the **aggregate** `{ tallies, totalVotes }` plus `closed: true` after action `close`. The handler reads the option allowlist and the multiselect flag from the node, and recomputes the tallies onto the row. Editing the question after the fact is out of scope in this slice.
:::

## Voting

```
POST {prefix}/messages/{message}/nodes/{instance}/actions   → chatom.nodes.actions
POST {prefix}/messages/{message}/nodes/{instance}/actions/replay   → chatom.nodes.actions.replay
```

The core interactive-extension endpoint (`ExtensionActionController`). It resolves the message space-aware, then delegates the whole transition to `ExtensionActionService`, which **gates the actor** (channel membership **plus the `InteractWithExtension` grant**) and routes a `vote` to `PollHandler` inside one `DB::transaction`. An actor who cannot view the message gets `404 message_not_found`, including when the instance exists. A member without the grant gets `403 action_not_allowed`. A non-interactive kind is `422`.

The replay endpoint accepts the same body and returns the current actor projection for an existing committed receipt. It rechecks access and does not cast another vote. A missing receipt or a different actor, node version, action or value cannot start a new action. The SDK uses this endpoint when another update crosses an in-flight action; if confirmation fails, it marks the channel for recovery and a subscribed chat attempts a fresh snapshot. Later broadcasts replace node data with the shared aggregate. A snapshot may not reproduce custom actor-only fields returned solely by an action; a node handler should expose durable viewer-specific state through the viewer projection.

**Body** (`ExtensionActionRequest`):

| Field | Rules | Notes |
| --- | --- | --- |
| `action_id` | `required, string, max:64` | `vote` for a poll ballot. |
| `value` | `nullable` | The chosen **option id** — a **string** (single-select) or an **array** of ids (multiselect). Never a positional index. |
| `idempotency_key` | `required, string, max:128` | A client-supplied key so a retried action never double-applies. The retry is a space receipt, not a cache TTL. It rechecks membership and does not run the handler again. |

```json
// single-select                       // multiselect
{ "action_id": "vote",                 { "action_id": "vote",
  "value": "spaces",                     "value": ["tabs", "spaces"],
  "idempotency_key": "01J..." }          "idempotency_key": "01J..." }
```

### Single-select vs multiselect

`PollHandler` owns the write; the semantics differ by the poll's `allowMultiselect` flag:

| Mode | Rule |
| --- | --- |
| **single-select** (`allowMultiselect: false`) | **Replace.** The actor holds at most one ballot. Voting an option clears any prior ballot for the instance and records the chosen one; **switching** options replaces cleanly. Re-voting the **same** option is a **no-op** (the identical row survives). |
| **multiselect** (`allowMultiselect: true`) | **Toggle.** Each chosen option is flipped independently — cast it if absent, clear it if the actor already holds it. So tapping an option twice undoes it, and the actor may hold several ballots at once. |

The ballots live in `chatom_poll_votes`, one row per `(instance, voter, option)`; the aggregate is **recomputed from those rows** in the same transaction (never incremented), so counters cannot drift.

### Vote errors {#vote-errors}

Beyond the service gate, `PollHandler` re-validates the `value` as **defense-in-depth** — the payload describes content, the handler describes the transition. Each violation is a `422` on the `value` field:

| Condition | Message |
| --- | --- |
| Empty / no option named | `A vote must name at least one poll option.` |
| Two+ options on a single-select poll | `This poll accepts a single option per vote.` |
| An option id not declared by the poll | `Unknown poll option [{id}].` |

### The response — the actor's projection

The response body **is** the source of truth for the actor's own view — the shared aggregate plus **this actor's** ballots:

```json
{
  "data": {
    "instanceId": "p1",
    "tallies": { "tabs": 3, "spaces": 9 },
    "totalVotes": 12,
    "voted": "spaces"
  },
  "event_id": "extension.updated:019..."
}
```

`voted` is a **single option id** (single-select), a **list of ids** (multiselect), or **`null`** when the actor has not voted. The `tallies` map is **zero-filled** over every declared option in declaration order, so an option with no votes is still present (a stable render order).

`event_id` identifies the shared `extension.updated` event created by the committed action; it is `null` when the action made no change. A replay returns the original event ID. Older servers may omit the field.

## Live tally & broadcast

After the ballot write, `PollHandler` recomputes the aggregate `{ tallies, totalVotes }` and writes it to the instance `data` **only when it actually changed** — the *transition-or-noop* seam `ExtensionActionService`'s `wasChanged()` gate reads. So a no-op re-vote leaves `data` untouched and **fires no event**; a real transition fans `chatom.extension.updated` out to the message's channel, **after-commit**, space-aware:

```json
{
  "specversion": "1.0",
  "id": "extension.updated:0191e8c0-...",
  "source": "chatom://my-app/spaces/default",
  "type": "chatom.extension.updated",
  "time": "2026-06-30T10:15:00.000Z",
  "datacontenttype": "application/json",
  "dataschema": "urn:chatom:event:chatom.extension.updated:1",
  "subject": "channels/01J...",
  "chatomspace": "default",
  "chatomactor": "user:42",
  "chatomorigin": "human",
  "data": {
    "message_id": "01J...",
    "channel_id": "01J...",
    "instance_id": "p1",
    "type": "chatom.poll",
    "version": 1,
    "data": { "tallies": { "tabs": 3, "spaces": 9 }, "totalVotes": 12 },
    "actor": { "type": "user", "id": "42" },
    "idempotency_key": "01J..."
  }
}
```

::: warning The broadcast carries only the shared aggregate
`chatom.extension.updated` carries the shared tally at envelope `data.data`. Its `data.actor` is an `ActorRef`; envelope `chatomactor` and `data.idempotency_key` let the optimistic actor recognize its own echo. See [Event wire contract](/reference/events-wire). It **never** carries a per-viewer `voted` bit: that projection is viewer-specific and rides the REST response and the read-path overlay, never a channel-wide fan-out.
:::

Additionally, a viewer-scoped `chatom.viewer.extension_state` is fanned to the **actor's own** private user channel carrying the actor's own projected state for this instance (`voted`/`option_ids`), so the actor's **other** sessions reconcile their own bit without a refetch. See [Realtime broadcasting](/packages/core/broadcasting#viewer-scoped-events).

## Per-viewer projection

Whether *this viewer* voted — and for which options — is **viewer-specific state**, so it is never stored in the shared `data`. It is computed at read time and nested under `viewer_state.poll.<instanceId>`:

```json
"viewer_state": {
  "poll": {
    "p1": { "voted": true, "option_ids": ["spaces"] }
  }
}
```

`PollHandler` implements `Chatom\Documents\Contracts\ProvidesViewerProjection`, so the [MessageViewerProjection](/concepts/per-viewer-projection) hook calls `projectForViewer($viewerId, $instances)` **once** with the whole page's poll instances and nests the result. The contract holds:

- **One batched query, no N+1.** A single join over `chatom_polls` pulls every option the viewer cast across the page's instances at once (`whereIn message_id × whereIn instance_id`, filtered to the exact requested pairs, `AND actor_type = :type AND actor_id = :viewer`).
- **Keyed by `(messageId, instanceId)`.** A document-node `instanceId` is unique only *within* a message, so keying by `instanceId` alone would fabricate one message's vote onto another that reuses the node id. Both dimensions are matched.
- **Sparse.** An instance the viewer never voted on is **omitted** (absence = not voted), so a cached shared message resource never carries one viewer's ballot.

A standalone `projectForViewer` batch may span spaces when its message ids are distinct. Reusing a message id from different spaces is rejected because the public result map has no space dimension. Regular history pages belong to one space.

The shared `tallies`/`totalVotes` ride the message's canonical `data`; the overlay carries **only** `{ voted, option_ids }`. See [Per-viewer projection](/concepts/per-viewer-projection#per-extension-state).

## Schema

Two tables, both keyed by the space's [id strategy](/concepts/spaces) so the keys match the rest of the space schema (`uuid7` \| `ulid` \| `bigint`):

### `chatom_polls` — the instance child row

Created by the immutable poll component step. Rows have `instance_id`, `message_id` with a cascading FK, `version`, `data`, an optional `source_type/source_id` pointer and a `(message_id, instance_id)` unique key. Its `data` holds the denormalized aggregate `{ tallies, totalVotes }` — the exact shape the renderer and the `extension.updated` broadcast carry.

### `chatom_poll_votes` — the per-ballot table

The source of truth the aggregate is recomputed from (modeled on `chatom_reactions`). Its column shape lives in the package's immutable schema steps:

| Column | Notes |
| --- | --- |
| `id` | per-space id-strategy primary key |
| `poll_instance_id` | FK → `chatom_polls.id`, **`cascadeOnDelete`** — ballots die with the poll |
| `actor_type` + `actor_id` | the voter's typed actor key |
| `option_id` | the chosen `PollData` option id (the tally key), indexed |
| `created_at` | when the ballot was cast — **no `updated_at`** (a ballot is immutable, toggled by delete/insert) |

- **`unique(poll_instance_id, actor_type, actor_id, option_id)`** — one row per option per voter. This *allows* several rows per voter on a multiselect poll; single-select is enforced in `PollHandler` (clear-then-insert), not by the schema.
- **`index(poll_instance_id, option_id)`** — the `GROUP BY option_id` tally recompute.

## Migrations

After installation, run `php artisan chatom:schema:sync` followed by `php artisan migrate`. The package loads two default-space migrations; each other storage owner receives the same poll component steps.

Poll models use `forSpace()` to retain the table, connection and key strategy of the operation. Pass scalar space and instance identities to queued jobs; do not serialize poll model instances.

## Known limitations {#known-limitations}

This slice ships the vote round-trip and the live tally. Deliberately **out of scope** for now:

- **No deadline.** Action `close` sets `data.closed`. Any member with `InteractWithExtension` — the same grant as voting — may close. A later vote is rejected. Closing again changes nothing. There is no expiry and no separate result-freeze.
- **No anonymity.** Every ballot records the voter's `actor_type` + `actor_id` in `chatom_poll_votes`, and the per-viewer projection returns each viewer's own `voted` state. There is no anonymous-poll mode that withholds authorship.
- **No question edit.** The poll config is frozen into the document node at send; there is no endpoint to edit the question or the option set after the fact.

## See also

- [Per-viewer projection](/concepts/per-viewer-projection) — the `viewer_state.poll.<instanceId>` overlay and the extension framework `chatom.poll` plugs into (the stateful, `interactive`, `storage:child_table` end of the axis).
- [Voice messages](/packages/voice-message/) — the render-only `storage:attachment` extension-node at the other end of the same axis.
- [Members, roles & grants](/concepts/members-and-grants) — the `InteractWithExtension` grant a vote is gated on.
- [Realtime broadcasting](/packages/core/broadcasting#viewer-scoped-events) — `extension.updated` (shared tally) and the viewer-scoped `viewer.extension_state` (the actor's own `voted` bit).

## Query to index

Which index serves which query, for the tables this package owns. The full list lives in [Query to index](/reference/data-model#query-to-index).

| Query | Table | Index |
| --- | --- | --- |
| Poll instance of a message | `polls` | `message_instance_unique` |
| Votes per poll option | `poll_votes` | `instance_option_idx` |
