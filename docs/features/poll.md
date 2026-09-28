---
title: Polls
description: The axiomasoft/chatom-poll package — an interactive poll extension node with a server-authoritative vote round-trip, live per-option tallies broadcast as extension.updated, and a per-viewer voted overlay carried in viewer_state, never in the shared data.
outline: [2, 3]
---

# Polls

`axiomasoft/chatom-poll` adds an **interactive poll** to chatom: an `extension` node of kind `chatom.poll` that carries a question and its options, collects one ballot per voter through a **server-authoritative** action round-trip, and keeps a live per-option tally. It is the **interactive worked dogfood** of the [extension framework](/features/per-viewer-projection#the-extension-framework) — where `chatom.voice-message` is the render-only, zero-state end of that axis, `chatom.poll` is the stateful, `interactive` end: it owns a handler, a child table and a per-viewer projection.

It adds **no new engine**: a poll *is* a node in a message document, a vote *is* an [extension action](/features/per-viewer-projection), the gate is the `InteractWithExtension` [grant](/concepts/members-and-grants) on the channel, and the live tally rides the message's shared canonical `data`. The one genuinely new thing is the **vote transition** — who may vote, what a re-vote means, and where the per-viewer `voted` bit lives.

[[toc]]

## Installing the package

```bash
composer require axiomasoft/chatom-poll
```

The `Chatom\Poll\PollServiceProvider` is auto-discovered. It:

1. **Registers the `chatom.poll` extension kind** in `register()` by pushing its scalar/FQCN definition block onto `chatom.extensions` — config-cache safe, hydrated by `ExtensionTypeDefinition::fromArray` exactly like any consumer-declared extension. This is what makes the document allowlist accept a `chatom.poll` node, `AttachExtensions` resolve its child model, and `ExtensionActionService` route a `vote` to `PollHandler`. A host app that pre-declares `chatom.poll` in its own config **wins** (an explicit override is never clobbered).
2. **Loads the two migrations** in `boot()` (`loadMigrationsFrom`) — the instance child table and the per-ballot votes table.

The package depends on `chatom/core`; core never depends back.

## The `chatom.poll` extension kind

The kind is declared in `PollServiceProvider::definition()` — scalars and FQCN strings only, hydrated through `ExtensionTypeDefinition::fromArray`:

| Field | Value | Meaning |
| --- | --- | --- |
| `version` | `1` | |
| `payload` | `PollData::class` | validates the node's `data` (question / options / multiselect flag) |
| `interactive` | `true` | opts into an action round-trip — a `handler` is required |
| `storage` | `child_table` (`STORAGE_CHILD_TABLE`) | instance state lives in a per-kind typed child row keyed by `instanceId` |
| `reference_policy` | `snapshot` | the poll config is frozen into the document node when the message is sent |
| `handler` | `PollHandler::class` | owns the `vote` transition and the per-viewer projection |
| `model` | `PollExtension::class` | the child row holding the aggregate `data` |
| `node_kind` | `block` | its own line |

See [the extension framework](/features/per-viewer-projection#the-extension-framework) for what each field means and the guards on the pairing (a `child_table` kind **must** name a `model`).

### The poll node

`PollData` is a hand-rolled `final readonly` DTO (the package stays `illuminate/*`-only, like core). It is the **immutable configuration** frozen into the document node when the poll is sent — the question, its options and whether more than one may be picked:

```json
// a chatom.poll node in a message content document
{
  "type": "extension",
  "attrs": {
    "ext": "chatom.poll",
    "instanceId": "p1",
    "version": 1,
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
The poll **config** (question / options / `allowMultiselect`) lives only in the frozen document node — never in the instance child row. The child row's `data` column is strictly the **aggregate** `{ tallies, totalVotes }`. The handler reads the option allowlist and the multiselect flag from the node, and recomputes the aggregate onto the row. Editing the question after the fact is out of scope in this slice.
:::

## Voting

```
POST {prefix}/messages/{message}/extensions/{instance}/actions   → chatom.extensions.actions
```

The core interactive-extension endpoint (`ExtensionActionController`). It resolves the message space-aware, then delegates the whole transition to `ExtensionActionService`, which **gates the actor** (channel membership **plus the `InteractWithExtension` grant**) and routes a `vote` to `PollHandler` inside one `DB::transaction`. A denied actor gets a **uniform `403`** raised *before* the instance is resolved (no info leak); an unknown node/child row is `404`; a non-interactive kind is `422`.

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
  }
}
```

`voted` is a **single option id** (single-select), a **list of ids** (multiselect), or **`null`** when the actor has not voted. The `tallies` map is **zero-filled** over every declared option in declaration order, so an option with no votes is still present (a stable render order).

## Live tally & broadcast

After the ballot write, `PollHandler` recomputes the aggregate `{ tallies, totalVotes }` and writes it to the instance `data` **only when it actually changed** — the *transition-or-noop* seam `ExtensionActionService`'s `wasChanged()` gate reads. So a no-op re-vote leaves `data` untouched and **fires no event**; a real transition fans `extension.updated` out to the message's channel, **after-commit**, space-aware:

```json
{
  "message_id": "01J...",
  "channel_id": "01J...",
  "instance_id": "p1",
  "type": "chatom.poll",
  "version": 1,
  "data": { "tallies": { "tabs": 3, "spaces": 9 }, "totalVotes": 12 },
  "actor_id": "42",
  "idempotency_key": "01J..."
}
```

::: warning The broadcast carries only the shared aggregate
`extension.updated` carries the **shared** resolved instance `data` — `{ tallies, totalVotes }` — and is **actor-tagged** (`actor_id`, `idempotency_key`) so the optimistic actor recognises its own echo. It **never** carries a per-viewer `voted` bit: that projection is viewer-specific and rides the REST response and the read-path overlay, never a channel-wide fan-out.
:::

Additionally, a viewer-scoped `viewer.extension_state` is fanned to the **actor's own** private user channel carrying the actor's own projected state for this instance (`voted`/`option_ids`), so the actor's **other** sessions reconcile their own bit without a refetch. See [Realtime broadcasting](/realtime/broadcasting#viewer-scoped-events).

## Per-viewer projection

Whether *this viewer* voted — and for which options — is **viewer-specific state**, so it is never stored in the shared `data`. It is computed at read time and nested under `viewer_state.poll.<instanceId>`:

```json
"viewer_state": {
  "poll": {
    "p1": { "voted": true, "option_ids": ["spaces"] }
  }
}
```

`PollHandler` implements `Chatom\Documents\Contracts\ProvidesViewerProjection`, so the [ViewerProjection](/features/per-viewer-projection) hook calls `projectForViewer($viewerId, $instances)` **once** with the whole page's poll instances and nests the result. The contract holds:

- **One batched query, no N+1.** A single join over `chatom_poll_extensions` pulls every option the viewer cast across the page's instances at once (`whereIn message_id × whereIn instance_id`, filtered to the exact requested pairs, `AND user_id = :viewer`).
- **Keyed by `(messageId, instanceId)`.** A document-node `instanceId` is unique only *within* a message, so keying by `instanceId` alone would fabricate one message's vote onto another that reuses the node id. Both dimensions are matched.
- **Sparse.** An instance the viewer never voted on is **omitted** (absence = not voted), so a cached shared message resource never carries one viewer's ballot.

The shared `tallies`/`totalVotes` ride the message's canonical `data`; the overlay carries **only** `{ voted, option_ids }`. See [Per-viewer projection](/features/per-viewer-projection#per-extension-state).

## Schema

Two tables, both keyed by the space's [id strategy](/concepts/spaces) so the keys match the rest of the space schema (`uuid7` \| `ulid` \| `bigint`):

### `chatom_poll_extensions` — the instance child row

Built by **core's** `SpaceTablesBuilder::createExtensionTable` (the migration is a one-liner), so the column shape never drifts from the shared stateful-extension schema: `instance_id`, a `message_id` FK (cascade), a smallint `version`, the aggregate `data` `json` (Laravel `$table->json()`, PostgreSQL `json` not `jsonb`), the cold `source_type`/`source_id` pointer, and the `(space, message_id, instance_id)` idempotency unique. Its `data` holds the denormalized aggregate `{ tallies, totalVotes }` — the exact shape the renderer and the `extension.updated` broadcast carry.

### `chatom_poll_votes` — the per-ballot table

The source of truth the aggregate is recomputed from (modeled on `chatom_reactions`). Its column shape lives in the package's `PollTables` helper:

| Column | Notes |
| --- | --- |
| `id` | per-space id-strategy primary key |
| `poll_instance_id` | FK → `chatom_poll_extensions.id`, **`cascadeOnDelete`** — ballots die with the poll |
| `user_id` | the voter (a `Chatable` key) |
| `option_id` | the chosen `PollData` option id (the tally key), indexed |
| `created_at` | when the ballot was cast — **no `updated_at`** (a ballot is immutable, toggled by delete/insert) |

- **`unique(poll_instance_id, user_id, option_id)`** — one row per option per voter. This *allows* several rows per voter on a multiselect poll; single-select is enforced in `PollHandler` (clear-then-insert), not by the schema.
- **`index(poll_instance_id, option_id)`** — the `GROUP BY option_id` tally recompute.

## Migrations

The package's migrations are **auto-loaded** from the package (`loadMigrationsFrom`) — there is nothing to `vendor:publish`. After installing, run the migrator:

```bash
php artisan migrate
```

The instance-table migration must run **before** the votes-table migration (the file timestamps order them): `poll_instance_id` is a hard FK to `chatom_poll_extensions.id`, so a deleted poll takes its ballots with it.

::: tip Single-space by default
Both migrations pin the **`default`** space (`(new Space)->id('default')`), and `PollExtension` / `PollVote` pin their physical table names. The package ships for a single-space deployment; running the poll on a **non-default** space is not wired in this slice (see [Known limitations](#known-limitations)).
:::

## Known limitations {#known-limitations}

This slice ships the vote round-trip and the live tally. Deliberately **out of scope** for now:

- **No poll closing / expiry.** A poll never locks — there is no "closed" state, no deadline, no result-freeze. Any member with the `InteractWithExtension` grant can vote (or re-vote) indefinitely.
- **No anonymity.** Every ballot records the voter's `user_id` in `chatom_poll_votes`, and the per-viewer projection returns each viewer's own `voted` state. There is no anonymous-poll mode that withholds authorship.
- **Single-space only.** The instance and votes tables are pinned to the `default` space. A multi-space deployment (a poll on a `forum_*` or other space) is not wired — the model/table names and the migration space are fixed, not resolved from the space registry.
- **No question edit.** The poll config is frozen into the document node at send; there is no endpoint to edit the question or the option set after the fact.

## See also

- [Per-viewer projection](/features/per-viewer-projection) — the `viewer_state.poll.<instanceId>` overlay and the extension framework `chatom.poll` plugs into (the stateful, `interactive`, `storage:child_table` end of the axis).
- [Voice messages](/features/voice-message) — the render-only `storage:attachment` extension kind at the other end of the same axis.
- [Members, roles & grants](/concepts/members-and-grants) — the `InteractWithExtension` grant a vote is gated on.
- [Realtime broadcasting](/realtime/broadcasting#viewer-scoped-events) — `extension.updated` (shared tally) and the viewer-scoped `viewer.extension_state` (the actor's own `voted` bit).
