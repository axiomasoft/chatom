---
title: Data model reference
description: The complete core database schema — every table, column, index, relationship, ID strategy and the panel/id-strategy dimensions that shape it.
outline: [2, 3]
---

# Data model reference

This page documents the **actual, current schema** of chatom's core tables — six tables plus the generic extension child-table shape — as implemented after the schema-freeze. It is a REFERENCE page: precise column-by-column facts, not a narrative of how the schema got here. For the storage/behaviour split, see [Panels](/concepts/panels); for the decision record behind the layout and the partitioning strategy, see the [package structure ADR](/reference/adr/0001-package-structure-canon) and the [partitioning ADR](/reference/adr/0002-partitioning-and-upgrade-path).

::: tip Scope
chatom's core is exactly **six tables**: `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_pins`, `chatom_mentions`. A seventh *shape* — the generic extension child-table (`TBL-EXT`) — belongs to the core column-for-column, but the physical table itself is created by an extension package, not the core. Attachments and delivery (outbox/webhooks) live in separate packages and are referenced here only where the core defines an integration seam for them.
:::

## Naming and physical tables

Physical table names default to `chatom_<entity>` (`chatom.table_names.<entity>`, config-driven). A [panel](/concepts/panels) with its own table prefix follows the pattern `<prefix>_<entity>`; the default prefix for a non-default panel is `chatom_<panel-id>` (for the `default` panel: `chatom`), so every table belonging to the package is discoverable by the `chatom` / `chatom_<id>` prefix, and the concrete entity is identified by its trailing segment (`channels`, `messages`, …).

Two panels are never allowed to share one physical set of tables — isolation is achieved by the physical table, not by a discriminator column. Registering two panels that resolve to the same table set is a configuration error and fails fast at boot.

## Column reference

### channels — `chatom_channels`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | key (`uuid` / `char(26)` / `bigint`, per [ID strategy](#id-strategy-and-primary-keys)) | no | — | Primary key; the only way to address a channel over the REST contract. |
| `panel` | string | no | `default` | Self-description of the row — lets code that receives a bare model (policy, broadcast, extension resolver) recover which panel it belongs to. Not an isolation mechanism (see above); the physical table already gives isolation. |
| `type` | string | no | — | Key into the `ChannelTypeDefinition` registry — drives role grants, limits and enabled features for the channel. |
| `name` | string | yes | — | Machine name of the channel. |
| `title` | string | yes | — | Human-readable title. |
| `created_by` | actor (`uuid` / `char(26)` / `bigint`) | no | — | Author of the channel. No FK — actor columns never carry one; the acting entity's table belongs to the host application ([`Chatable`](/concepts/members-and-grants) contract, not a chatom table). |
| `settings` | json | yes | — | Per-channel overrides on top of `ChannelTypeDefinition`, read by the core. |
| `extra_data` | json | yes | — | Consumer/feature-package escape hatch, enabled per panel by the `extra_data` flag. The core never reads this column or makes any decision from its contents. |
| `frozen` | bool | no | `false` | `true` means the member set is immutable. Written by the core (e.g. direct channels are frozen on creation); enforcement of the invariant on membership changes is a package obligation still being closed out. |
| `last_message_id` | reference (`uuid` / `char(26)` / `bigint`) | yes | — | Denormalized pointer to the channel's last message. Written by a guarded `UPDATE` in the same transaction as message insertion; read by the unread badge (`last_message_id > members.last_read_message_id`). May point at a soft-deleted message — the tombstone survives deletion. |
| `last_message_at` | timestamp | **no** | filled at insert time | Drives the channel-list feed order. `NOT NULL` — cursor pagination cannot key on a nullable column. |
| `member_count` | uint | no | `0` | Denormalized active-member counter, maintained by an atomic increment/decrement clamped at zero on every membership change (not on message send). |
| `archived_at` | timestamp | yes | — | Soft archive state. |
| `deleted_at` | timestamp | yes | — | Soft delete (tombstone) — see [Tombstones](#tombstones-and-deletion). |
| `host_type` | string | yes | — | Together with `host_id`, binds a channel to an arbitrary host entity (e.g. a CRM task). Both nullable — a channel without a host leaves them empty. No FK: the host's table belongs to the consumer. |
| `host_id` | string | yes | — | Second half of the host binding, above. |
| `participants_hash` | string | yes | — | Deterministic fold of the sorted, deduplicated actor-id set of a **direct** channel; used for idempotent get-or-create instead of a computed channel id. `NULL` for non-direct channels. |
| `created_at` | timestamp | **no** | — | `NOT NULL` — every row must have a position in history; several feed keys tie-break on it implicitly via `id`. |
| `updated_at` | timestamp | yes | — | Not part of any key. |

Columns intentionally **not present**: `description`, `avatar_url` (never read anywhere; the host application owns channel metadata beyond `settings`/`extra_data`), `locked_at` (superseded by the feature-layer's own closed-topic state).

### members — `chatom_members`

No `panel` discriminator column — a membership row is only ever reached through a panel-scoped channel or actor context, so it doesn't need to self-describe.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | key | no | — | Primary key. The natural pair `(channel_id, actor_id)` is unique but does not become the PK — a composite PK is a breaking-change hazard for future partitioning. |
| `channel_id` | reference | no | — | FK to `channels`, cascade on delete. |
| `actor_id` | actor | no | — | The member (any [`Chatable`](/concepts/members-and-grants) — human or bot). No FK. |
| `member_role` | string | no | — | Backed by `MemberRole`. |
| `joined_at` | timestamp | no | — | Set on join; a re-join after leaving **reuses** the same row rather than inserting a new one, so history (courser, notification setting) is preserved. |
| `left_at` | timestamp | yes | — | Soft leave — filtered by `whereNull('left_at')` throughout the repository. |
| `muted_until` | timestamp | yes | — | Mute expiry, read at send-authorization time. |
| `last_read_message_id` | reference | yes | — | Read cursor — the single source of truth for "unread" (no FK: it must survive partitioning of `messages`, where a cascade would wipe the cursor along with the message). |
| `last_read_at` | timestamp | yes | — | Convenience timestamp derived from the cursor; not a source of truth. |
| `notifications` | bool | no | `true` | Per-member, per-channel notification toggle. |
| `created_at` | timestamp | **no** | — | `NOT NULL`. |
| `updated_at` | timestamp | yes | — | — |

Not present: `unread_count` — there is no cheap writer for a per-member counter that doesn't fan out on every message (see [Unread model](#unread-model)), so it isn't stored.

### messages — `chatom_messages`

The only write-heavy core table and the sole partitioning candidate — see the [partitioning ADR](/reference/adr/0002-partitioning-and-upgrade-path).

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | key | no | — | Primary key and candidate feed cursor key. Deliberately single-column — see [ID strategy](#id-strategy-and-primary-keys). |
| `panel` | string | no | `default` | Self-description — read by policy, service and broadcast when only a bare message model is available. |
| `channel_id` | reference | no | — | FK to `channels`, cascade on delete. Leading column of every history query. |
| `sender_id` | actor | no | — | Author. No FK. |
| `type` | string | no | — | `MessageType` discriminator (regular / system / ephemeral). Preserved even on a deleted message so the tombstone keeps its original nature. |
| `content` | json | yes | — | The content document — a tree of nodes validated against the registered extension-node types. Carrier of the extension mechanism. |
| `body` | text | yes | — | Derived plain-text projection of `content`, read by search, notifications and fallback rendering. Not a source of truth — recomputed from `content`. |
| `status` | string | no | — | Visibility axis (`sent`, `hidden`, `pending`) — moderation state, distinct from any per-recipient delivery/read concept. |
| `silent` | bool | no | `false` | Send-without-notification flag for this particular message. |
| `reply_to_id` | reference | yes | — | The message being replied to — the only self-reference column with a full read/write cycle. |
| `thread_root_id` | reference | yes | — | Root of the (flat) thread — required to answer "the whole thread" without a recursive walk of `reply_to_id`. |
| `client_message_id` | string | yes | — | Client-supplied idempotency key for send — see [Idempotency](#idempotency-and-concurrency). |
| `reaction_summary` | json | yes | — | Denormalized aggregate of reactions, recomputed under a row lock on real reaction transitions. |
| `extra_data` | json | yes | — | Consumer escape hatch, same rules as on `channels`. |
| `content_scheme` | string | no | `plain` | Discriminator for content opacity (e.g. future encryption). Any value other than `plain` means the core treats the content as opaque and skips derived operations (plain-text projection, filters, search). |
| `edited_at` | timestamp | yes | — | Moment of last edit; no edit history is stored (see [Known limitations](#known-limitations)). |
| `deleted_at` | timestamp | yes | — | Soft delete — see [Tombstones](#tombstones-and-deletion). |
| `deleted_by` | actor | yes | — | Who deleted the message (observability for the two deletion transitions below). |
| `deletion_kind` | string | yes | — | Distinguishes an author-initiated delete from a moderator-initiated one; the public `DeleteScope` values (`self`/`everyone`) are unchanged — this column makes the transition observable in storage. |
| `created_at` | timestamp | **no** | — | `NOT NULL` — the leading feed index sorts on it via `id`. |
| `updated_at` | timestamp | yes | — | — |

Not present: `parent_id` (undifferentiated duplicate of `reply_to_id`), `quoted_message_id` (a raw cross-channel reference would leak visibility — a quote is expressed as a content-document node instead), `reply_count` (computed, see [Denormalization](#denormalization-and-maintenance)).

### reactions — `chatom_reactions`

No `updated_at` — a reaction is placed or removed, never edited.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | key | no | — | Surrogate PK; `(message_id, actor_id, emoji)` is unique but not the PK. |
| `message_id` | reference | no | — | FK to `messages`, cascade on delete. |
| `actor_id` | actor | no | — | Who reacted. |
| `emoji` | string | no | — | The reaction symbol, stored as a plain string (not a dictionary key — the emoji set is not part of the package's public surface). |
| `created_at` | timestamp | **no** | — | `NOT NULL` — needed for the reactions feed. |

### pins — `chatom_pins`

No `timestamps()` — `pinned_at` plays that role.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | key | no | — | Surrogate PK; `(channel_id, message_id)` is unique. |
| `channel_id` | reference | no | — | The pinning channel. |
| `message_id` | reference | no | — | The pinned message; FK cascade. A pin is its own row rather than a flag on the message — a flag would make every pin a write to the hot `messages` table. |
| `pinned_by` | actor | no | — | Who pinned it. |
| `pinned_at` | timestamp | no | — | Moment of pinning — also the pin-list order key. |

### mentions — `chatom_mentions`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | key | no | — | Surrogate PK; `(message_id, actor_id)` is unique. |
| `message_id` | reference | no | — | FK to `messages`, cascade on delete. |
| `actor_id` | actor | no | — | The mentioned actor (human or bot). |
| `created_at` | timestamp | **no** | — | `NOT NULL` — the mention inbox is a cursor-paginated feed keyed on it. |

### Extension child-table shape — `TBL-EXT`

The generic, typed child-table an extension package creates via `createExtensionTable()`. The physical table is owned by the extension package; the **column shape** below is owned by the core and frozen alongside the six tables above.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | key | no | — | Primary key, using the same ID strategy as the owning panel. |
| `panel` | string | no | `default` | Self-description, read by the extension resolver and writer. |
| `instance_id` | string | no | — | Address of one node occurrence inside a message's content document — distinguishes two nodes of the same extension type in one message. |
| `message_id` | reference | no | — | Typed FK to the panel's `messages` table (cascade) — deliberately a mono-FK, not a polymorphic relation. |
| `version` | smallint | no | `1` | Schema version of the node at write time, so the extension can evolve its stored shape without guessing. |
| `data` | json | yes | — | Mutable, denormalized extension-instance state (e.g. a poll's vote tally). |
| `source_type` | string | yes | — | Optional cold pointer to the consumer's own model, under a `reference` policy. No FK — points outside the package's schema. |
| `source_id` | string | yes | — | Second half of the pointer above; stored as a string because the consumer model's key form is unknown. |
| `created_at` | timestamp | **no** | — | `NOT NULL`. |
| `updated_at` | timestamp | yes | — | Read by the extension's own handler on state changes. |

## ID strategy and primary keys

The key strategy is subject to consumer config (`chatom.ids.default`) and comes in three branches, all with a **single-column primary key** on every core table:

| Branch | PK type | Monotonic | Default | Notes |
| --- | --- | --- | --- | --- |
| `uuid7` | `uuid` | yes (timestamp in high bits, byte-wise comparison) | **yes** | Monotonic, globally unique without coordination, and gives partitioning temporal locality — the value range of `id` *is* a time range. |
| `ulid` | `char(26)` | yes (lexicographic order matches time order) | no | Requires the key column to declare a **deterministic collation** (`collate "C"` on PostgreSQL, binary on MySQL/SQLite) — string comparison order otherwise depends on locale/library version, which is unsafe for partition boundaries. |
| `bigint` | `bigserial`/identity | yes (sequence order) | no | No temporal locality — partition boundaries are sequence ranges, not time ranges. |

Composite primary keys are never used in the core schema; adding a column to a PK after release is treated as a breaking migration.

**Direct channels.** A direct channel's identifier is *not* computed from the participant set. Instead, `participants_hash` (a deterministic fold of the sorted, deduplicated actor-id set) carries the deduplication concern behind a unique index, and `id` is issued normally by the panel's ID strategy. This makes direct channels available on all three ID-strategy branches and keeps the id-derivation algorithm out of the public contract.

**Host binding.** `channels.host_type` + `channels.host_id` (both nullable, no FK) let a channel attach to an arbitrary host record (e.g. a CRM task); resolution is idempotent through a unique index on `(host_type, host_id, type)` — the channel `type` is part of the key because one host record can carry a *set* of channels (discussion, questions, internal).

## Indexes

Target index set — the full one-to-one mapping between historical/actual indexes and this set lives in the archived plan; only the current, intended form is reproduced here.

| Table | Form | Serves |
| --- | --- | --- |
| `chatom_channels` | `(last_message_at DESC, id DESC)` | channel-list feed |
| `chatom_channels` | `(type, last_message_at DESC, id DESC)` | channel-list feed filtered by type |
| `chatom_channels` | unique `(host_type, host_id, type)` | idempotent "channel for this host record" resolution (also covers the reverse lookup by leading-prefix) |
| `chatom_channels` | unique `(participants_hash)` | direct-channel deduplication |
| `chatom_members` | `(actor_id, left_at)` | active memberships of an actor |
| `chatom_members` | unique `(channel_id, actor_id)` | one membership row per actor per channel |
| `chatom_messages` | `(channel_id, id DESC)` | channel feed, last message, unread range-count, cascade delete |
| `chatom_messages` | `(thread_root_id, id)` | thread feed and reply-count aggregate |
| `chatom_messages` | unique `(channel_id, sender_id, client_message_id)` | send idempotency (`S6`) |
| `chatom_pins` | `(channel_id, id DESC)` | pin-list feed |
| `chatom_pins` | `(message_id)` | cascade delete of a message's pins |
| `chatom_pins` | unique `(channel_id, message_id)` | one pin per message per channel |
| `chatom_reactions` | unique `(message_id, actor_id, emoji)` | one reaction per actor/emoji per message; also covers the reactions feed and cascade |
| `chatom_mentions` | `(actor_id, id DESC)` | mention inbox |
| `chatom_mentions` | unique `(message_id, actor_id)` | one mention per actor per message; also covers cascade |
| `TBL-EXT` | unique `(message_id, instance_id)` | extension instance address; also serves as the index for extension state lookups |

Indexes objectively lead with the container column (`channel_id`, `message_id`, `actor_id`, `thread_root_id`) — never with `panel`, since isolation is physical, not column-based. All core indexes are **full** (never partial): the package supports PostgreSQL, MySQL and SQLite identically, and MySQL has no partial-index syntax — a partial index would make the query plan diverge by driver.

## Keyset pagination keys

All seven core feeds are cursor-paginated (`cursorPaginate`); the end of a feed is *only* signalled by a `null` cursor, never by comparing the returned item count to the page limit.

| Feed | Key | Tie-breaker | Notes |
| --- | --- | --- | --- |
| Channel feed | `id` | none — unique | — |
| Channel list (per member) | `(last_message_at, id)` | `id` | `last_message_at` is mutable — see [known limitations](#known-limitations) for the no-gap-guarantee caveat |
| Thread feed | `id` | none | scoped by `thread_root_id` |
| Reactions of a message | `id` | none | scoped by `message_id` |
| Mention inbox | `id` | none | scoped by `actor_id` |
| Pins of a channel | `id` | none | scoped by `channel_id` |
| Channel search | `id` | none | scoped by `channel_id` plus the search predicate |

`id` works as a cursor key on all three ID-strategy branches because it is `NOT NULL`, globally unique, and monotonic by insertion order — no second column is needed except for the channel list, whose order key (last activity) is mutable by nature.

## Denormalization and maintenance

Denormalized fields are never a source of truth — each is recomputable from the rows it summarizes, and each has a named recovery command.

| Field | Source of truth | Write form | On the hot send path? |
| --- | --- | --- | --- |
| `channels.last_message_at` | last message's `created_at` | monotonic guarded `UPDATE`, last statement of the send transaction | yes |
| `channels.last_message_id` | last message's `id` | same statement as above | yes |
| `channels.member_count` | active membership rows | atomic increment/decrement on membership change | no |
| `messages.reply_count` | not stored | computed per feed page by one batch aggregate (`GROUP BY thread_root_id`) | n/a |
| `messages.reaction_summary` | reaction rows | recomputed under a row lock on a real reaction transition | no (locks the message row, not the channel) |
| `members.unread_count` | not stored | recovering it would require a fan-out write on every message (forbidden) | n/a |
| `messages.body` | `content` of the same row | recomputed in the same `INSERT`/`UPDATE` | yes, but zero cross-row contention |
| `channels.participants_hash` | direct channel's member set | written once at direct-channel creation; immutable after | no |

The `chatom:reconcile` artisan command recovers any of the stored denormalized fields (`--field=last-message|member-count|reaction-summary|body|participants-hash`) from their source rows. It exists as a repair tool for after an incident or a data migration — the package makes no promise about it running on a schedule.

## Unread model

Three levels, each answering a different question with a different mechanism and cost:

| Level | Question | Mechanism | Cost |
| --- | --- | --- | --- |
| Badge | "is there anything unread in this channel" | comparison `channels.last_message_id > members.last_read_message_id` over rows the channel list already loaded | zero extra queries |
| Exact count, one channel | "how many, exactly, here" | range count over the channel feed from the read cursor | one indexed count, on explicit client request |
| Total across all channels | "how many, everywhere" | not answered by the core | — |

The read **cursor** (`members.last_read_message_id`) is the only source of truth; any stored counter is a cache at best, and the core does not maintain one because the only cheap write form (per-member increment on every message) is a forbidden fan-out.

## Tombstones and deletion

Soft-deleting a channel or message preserves a **frame** that keeps history and thread links intact: `id`, `panel`, `channel_id`, `sender_id`, `type`, `created_at`, `reply_to_id`, `thread_root_id`, `client_message_id`, plus the deletion markers themselves. What is cleared is content — `content`, `body`, `extra_data`, and the derived `reaction_summary`.

Two deletion transitions are distinguished in storage (`deleted_by`, `deletion_kind`), corresponding to the same public `DeleteScope` values (`self` = author-initiated, `everyone` = moderator-initiated) — the enum's values are unchanged, only their observability in the database changed. Per-viewer "hide only for me" semantics are **not** stored in the core (it would require a seventh table); such a feature is expected to live in a separate package with its own child table.

## Idempotency and concurrency

| Operation | Key | Uniqueness scope | Behaviour on repeat |
| --- | --- | --- | --- |
| Send message | `client_message_id` (client-supplied) | `(channel_id, sender_id, client_message_id)` | Returns the existing message. The sender is part of the scope so that two different actors can independently reuse the same client-chosen key without colliding on each other's message. |
| React / unreact | natural key of the row | `(message_id, actor_id, emoji)` | Naturally idempotent. |
| Pin / unpin | natural key of the row | `(channel_id, message_id)` | Naturally idempotent. |
| Join channel | natural key of the row | `(channel_id, actor_id)` | Naturally idempotent — rejoin reuses the row. |
| Mark as read | monotonic predicate on `id` | — | Naturally idempotent; a stale ack never moves the cursor backwards. |
| Extension action | client-supplied `idempotency_key` | `(panel, instance_id, actor_id, idempotency_key)` in a **shared** cache store | Returns the existing result within the configured TTL. |
| Create direct channel | `participants_hash` | `(participants_hash)` | Returns the existing channel; the loser of a creation race rolls back entirely and re-reads the winner. |
| Resolve channel for host record | `(host_type, host_id)` + channel type | `(host_type, host_id, type)` | Returns the existing channel. |

The idempotency-action cache store must be a genuinely **shared** store in production (`database` and `file` qualify; `array`/`null` do not) — the core fails fast at boot in production if the resolved store isn't shared, and only warns in other environments.

Concurrency guarantees follow one of: an atomic single-statement `UPDATE`, a unique index plus conflict handling, `SELECT … FOR UPDATE`, or an optimistic compare-and-set on a status column — never an advisory lock (none are introduced in the core; every scenario is expressible as a lock on the row it actually protects).

## Outbox and delivery (companion package)

The delivery queue (`chatom_outbox` and the webhook-delivery journal) lives in a separate package (`chatom-webhooks`/delivery layer), not the core — but its protocol is worth summarizing here because the core's transactional boundary depends on it: the outbox row is written **inside** the send transaction (so a rollback of the message also rolls back the queued event), while broadcasting, push and webhook dispatch itself happen strictly **after commit**.

Key properties of the delivery protocol:

- **Single owner of retry** — a lease (`claim_id`, `claimed_at`, `lease_until`) makes exactly one relay tick own a queued row at a time; the Laravel queue's own `$tries`/`backoff`/`release()` must never be a second retry source.
- **`at-least-once`, not `exactly-once`** — the relay can crash between publish and finalize; receivers must dedupe on a stable `event_id` derived from the fact, not a random value.
- **Backoff** is `equal jitter` over a bounded exponent, moved only on lease return, never while a row is actively claimed.
- **Dead-letter** is a terminal `status = 'dead'` in the same table, not a separate table; recovery is an explicit `replay` command — nothing auto-resurrects a dead row.
- **Gate**: a queue row is written only if at least one active, subscribed endpoint of the same panel exists, closing (fail-open on cache miss) most of the growth a chat with delivery disabled would otherwise pay for.
- The core works correctly with **no delivery package installed at all** — no outbox row, no queue table, no reader of either exists in that configuration.

## Partitioning readiness

The schema is designed to be partition-ready without shipping partitioning: see the [partitioning ADR](/reference/adr/0002-partitioning-and-upgrade-path) for the full upgrade path, proof, and portability matrix across PostgreSQL, MySQL and SQLite.

## Migration contract for panels

Panel tables are **generated** into the consumer's own migration tree (not published from the package's `vendor/` migrations), and the split of ownership is asymmetric: the package owns the core-schema columns documented above; everything else on a panel table belongs to the consumer.

Key rules:

- Physical panel-table names follow `<prefix>_<entity>` from a closed set of entity names; the prefix must satisfy `^[a-z][a-z0-9_]{0,39}$`.
- Every index, unique key and foreign key on a panel table is **explicitly named** — no reliance on Laravel's autogenerated name, whose length depends on unrelated schema decisions and can silently truncate on PostgreSQL or fail outright on MySQL.
- A package delta migration touches **all** registered panels, never only the default one.
- Every migration file creates exactly one table (DDL is only transactional on PostgreSQL among the three supported databases).
- A package migration never guards table creation with an existence check — a name collision must fail loudly, not silently adopt a foreign table.
- Any column the package adds after the first tag carries a `chatom_` prefix, so it can never collide with a consumer's own column.
- A released migration is never edited; fixes are shipped as a subsequent migration.

A post-migration self-check command, `chatom:doctor`, verifies (among other things) that every registered panel's tables exist and aren't shared with another panel, that its column set matches the declared schema, that identifier lengths stay under database limits, and that no consumer-defined unique index sits on package-owned columns.

## Known limitations

- **Retention is not promised.** Neither `DROP PARTITION` (which would remove tombstones) nor a retention window is offered by the core; only point-wise `DELETE` and, once partitioned, cheap `DETACH` of an old range.
- **Delivery is `at-least-once`**, never `exactly-once`, and delivery order is not guaranteed.
- **The channel-list cursor can skip, but never duplicate.** A channel that receives new activity after the cursor has passed its old position won't reappear in that pagination pass; realtime events are expected to fill the gap.
- **Message edit history is not stored** — only `edited_at` and an edit event; the previous revision cannot be recovered.
- **No full-text search index ships in the core** — search falls back to a `LIKE` scan over the channel feed; a real search index is the `chatom-search` package's responsibility.
- **Total unread count across all of an actor's channels is not answered by the core** — only the per-channel exact count and the zero-cost badge.
- **Per-viewer "hide for me" deletion is not stored.**

## See also

- [Panels (embeddable modules)](/concepts/panels) — the storage/isolation axis this schema is generated under.
- [Channels and messages](/concepts/channels-and-messages) — behavioural concepts built on top of this schema.
- [Members and grants](/concepts/members-and-grants) — the `Chatable`/actor contract referenced throughout.
- [Drivers reference](/reference/drivers) — the infrastructure seams (storage, broadcast, presence) that sit alongside this schema.
- [ADR-0001: package structure canon](/reference/adr/0001-package-structure-canon)
- [ADR-0002: partitioning and upgrade path](/reference/adr/0002-partitioning-and-upgrade-path)
