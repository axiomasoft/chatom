---
title: Data model reference
description: The chatom database schema — tables, columns, indexes, foreign keys and checks rendered from the schema steps, plus the query-to-index map.
outline: [2, 3]
---

# Data model reference

The schema of every [space](/concepts/spaces) is defined by versioned **schema steps** that ship with the package that owns each table. The tables below are not written by hand: the block between the generated markers is rendered by `php scripts/generate-data-model-doc.php` from what those steps record, and CI fails when it is stale (`--check`). The hand-written text only describes how the generated tables are named and keyed.

Each component is shown once, in its first applicable space, beginning with the default space. Shared components are omitted from later sections; query and index validation still checks every space's physical tables.

How the steps reach your database is described in [Schema lifecycle](/advanced/schema); the commands are in [Commands](/operations/schema).

## Naming and physical tables

A table is named `<table prefix>_<table>`. The default space uses `chatom`, the forum space `chatom_forum`; every other space declares its own prefix, and an optional connection prefix is added in front by Laravel. Two spaces never share a table: isolation is the physical table, never a discriminator column. Each space also owns one `space_state` table that records the id strategy, prefix and table map the space was installed with (see `space-drift` in [Commands](/operations/schema)).

The default space alone also owns `schema_registry`, the table of the `registry` component. It has one row per applied step, written by the generated migration after the step runs and deleted when the step is rolled back: the original space id, the connection of the space, the component and step ids, the component's `depends_on` and the physical `tables` it created in that space, and `applied_at`. A migration name is never taken apart to find these facts (space ids and component ids both contain `_`), and the registry still describes a component after its package is gone, which is how `chatom:schema:status` reports it as `unregistered`. `chatom:schema:sync` adds the rows of steps that were applied before the registry existed. See [Commands](/operations/schema).

## Keys

Audit storage has a separate [sanitized input schema](../../packages/core/resources/contracts/audit-intent.json) defining protected fields, access and retention. Required audit input is immutable in the owning space's `outbox_deliveries.payload`; default-space `audit_records` can share the domain transaction only on the exact same connection. Otherwise delivery is eventual. Audit IDs are stable UUIDs independent of the source row strategy (UUID, ULID or bigint); the built-in adapter enforces equality of canonical content under the unique ID. Actor/target/provenance/tenant data is restricted to configured system sinks, tenant-scoped workers and authorized operators. Retain destination deduplication through the redrive horizon and while redrivable intent exists; host policy governs historical audit retention. No body, note, credentials or moderator snapshot is stored.

The primary key of a space follows its id strategy: `uuid7` (a `uuid` column), `ulid` (`char(26)`) or `bigint` (an auto-increment `bigint`). Columns that point at a row of the same space use the same type.

## Extending data

A package extends the data of core, or of another package, with tables of its own. It never adds columns, indexes, triggers or foreign keys to a table it does not own. The rules below hold for every package, bundled or third-party, and the schema runtime and the repository's architecture tests enforce them.

- **O1. One owner per table.** A table belongs to the schema component that lists it in `tables()`, and a component belongs to one package. Only the owner changes the table's definition, and only the owner writes its rows (another package goes through the owner's operation or port).
- **O2. No `ALTER` of a table you do not own.** Not in the default space and not in your own: shared spaces, uninstall without data loss and later core steps all rely on a table having one author. Add a table, not a column.
- **O3. Extend with a companion table.** The data of a package about a core entity lives in a table whose key is the id of that entity. A 1:1 companion uses the entity id as its primary key (`$schema->reference()` gives the column the type of the space's ids) and a foreign key to the core table with `cascade` on delete, when the row means nothing without its parent. A 1:N companion has its own primary key and an indexed reference. The component names `core`, or the component that owns the target table, in `dependsOn()`.
- **O4. Foreign keys only to your own tables and to tables of `dependsOn()`**, and only inside one space. A foreign key across spaces is not supported.
- **O5. Logical table names are unique across all components**, not only inside one space. A new package prefixes its names with its slug (`poll_votes`, `comment_nodes`). Names that shipped without a prefix (`topics`, `tags`) keep them.
- **O6. Light host data goes into `extra_data`** of channels and messages, validated by a message contributor or a document node. Host data that is queried or indexed is a schema component of the host's own plugin, the same contract a package uses. There is no key-value table for custom attributes.
- **O7. A projection has one writer and one rebuilder.** A denormalized column is written by one component only.
- **O8. Space, package and prefix are separate names.** The Composer name, the plugin id, the space id, the table prefix and the route prefix are independent. A package may suggest a default space id (the forum package suggests `forum`) and the host may rename it in the package's configuration.

### A companion table

The forum package keeps the vote counters of a message in `message_vote_stats`, keyed by the id of the core message. Its component lists the table in `tables()` and names `core` in `dependsOn()`:

```php
$schema->create('message_vote_stats', static function (Blueprint $table) use ($schema): void {
    $schema->reference($table, 'message_id');        // the id type of the space
    $table->primary(['message_id']);                 // 1:1 with messages
    $schema->counter($table, 'up_count', 0);
    $schema->counter($table, 'down_count', 0);
    $schema->index($table, ['wilson'], 'wilson_idx');
    $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');   // core owns messages
});
```

`topics` is the same shape keyed by `channel_id`. The core `messages` and `channels` tables gain no forum column, so removing the forum leaves them exactly as core defined them.

### What is refused

- A step that creates, alters or drops a table its component does not list in `tables()` fails with `SCHEMA_FOREIGN_TABLE [<component>] step <id> touches <table> owned by <owner>`. The owner is `no component` for a table nobody declares. `SpaceSchema::table()` only resolves a name; it grants no write access.
- A foreign key to a table outside the component and its dependencies fails with `SCHEMA_FK_UNDECLARED [<component>] <table> -> <target>: add the owner to dependsOn()`. Name the owner of the target in `dependsOn()` and the step passes.
- Two components that declare the same logical table fail the schema compile with `logical table [<table>] is declared by [<A>] and [<B>]`. A `dependsOn()` that names a component nobody registered fails it with `component [<id>] depends on unknown component [<id>]`.
- In the repository, `tests/Arch/PackageGraphTest.php` fails when `dependsOn()` of a package names a component other than core's, its own, or one of a package that its `composer.json` lists in `require`. `suggest` and `require-dev` do not count.

The first two errors come from the step itself, so they surface the same way when a migration runs and when `chatom:schema:doctor` replays the steps without touching the database.

### Removing a package

Uninstalling a companion component with `chatom:schema:uninstall` drops its own tables only. The core tables keep every column and row, and the foreign key lives on the companion side, so nothing in core refers to it. If the package is removed from Composer first, its tables and rows stay and `chatom:schema:status` reports the component as `unregistered`, from the schema registry; installing the package again makes its steps `applied` again. A component that other applied components depend on cannot be uninstalled before them. See [Schema lifecycle](/advanced/schema) and [Commands](/operations/schema).

## Attachment storage identity

An attachment's blob is identified by `(storage_driver, storage_key)`. `storage_key` is the disk-relative key `chatom/<space>/<channel>/<attachment id>`, not a url. The public `url` column of a finalized attachment is the storage driver's address of that key, derived when the attachment is finalized; the wire `url` does not change.

## JSON columns

Durable agents store minimal accepted trigger input in `outbox_deliveries.payload`.
The source-space `agent_reply_slots` and `agent_reply_changes` journals retain
first-chosen documents and committed outcomes; `authored_revision` on a slot
protects a draft from overwriting manual edits. Content is sensitive message data:
restrict ledger/journal access to the tenant-scoped worker and authorized
operators, apply message content retention policy, and never log documents.
Keep outcomes through the default 30-day delivery redrive horizon and while an
invocation is pending, leased, dead or otherwise redrivable. Message/receipt
pruning must not cascade into committed slots; a purged reply ID remains an
internal outcome, never a reason to publish old content again. No automatic
journal pruner is added. See [durable agent upgrades](../upgrade.md#durable-agents).

JSON columns hold opaque application data that is read as a whole. They are never an order, filter, unique, authorization or retention key. `tests/Arch/SchemaJsonColumnsTest.php` fails when a step adds a JSON column that is not in this list:

| Column | Why it may be JSON |
| --- | --- |
| `channels.settings`, `channels.extra_data`, `messages.extra_data` | opaque application data |
| `messages.content`, `messages.reaction_summary` | document or projection read as a whole |
| `attachments.meta`, `poll_extensions.data` | metadata or node state read as a whole |
| `outbox.payload`, `webhook_deliveries.payload` | event body |
| `outbox_deliveries.payload` | immutable versioned delivery input read as a whole |
| `outbox_deliveries.scope` | captured semantic delivery scope read as a whole |
| `outbox_deliveries.progress` | internal fanout checkpoint read as a whole under lease CAS |
| `agent_reply_slots.initial_content` | first chosen reply document read as a whole |
| `agent_reply_changes.content` | first chosen checkpoint document read as a whole |
| `webhook_endpoints.events`, `data_allowlist`, `scope_allowlist` | filtered in PHP after the endpoints of a space are loaded, not in SQL |
| `space_state.table_map` | drift diagnostics |
| `schema_registry.depends_on`, `schema_registry.tables` | lifecycle metadata of a component, read as a whole |
| `audit_records.target` | audit record body |
| `categories.config`, `topics.seo_meta` | forum settings and SEO data read as a whole |

## Query to index

Which index serves which query. Every row is checked against the generated schema: the table and each index name must exist there.

| Query | Table | Index |
| --- | --- | --- |
| Channel history by position | `messages` | `channel_position_unique` |
| Send idempotency | `messages` | `channel_sender_client_unique` |
| Channels of a user | `members` | `actor_left_at_idx` |
| Channel roster | `members` | `roster_idx`, `channel_actor_unique` |
| Reactions of a message | `reactions` | `message_actor_emoji_unique` |
| Pins of a channel | `pins` | `channel_message_unique` |
| Mentions of a user | `mentions` | `actor_idx` |
| Outbox rows due | `outbox` | `status_available_at_idx` |
| Deliveries to retry or lease | `webhook_deliveries` | `status_next_retry_idx`, `status_lease_idx` |
| Attachment staging cleanup | `attachments` | `state_created_at_idx` |
| Forum hot and top feed | `topics` | `hot_key_idx`, `top_key_idx` |
| Forum search within a channel | `search_document` | `recent_idx` |

The poll package adds `message_instance_unique` on `polls` and `instance_option_idx` on `poll_votes`; they are declared in its schema steps but have no query-plan test yet, so they are not part of the table above.

## Supported databases

PostgreSQL 18 is the primary server and MySQL 9.7 is supported. SQLite runs the same steps for development and tests but cannot attest varchar lengths, so `chatom:schema:doctor` reports those columns as `unverified` there. CHECK constraints are not created on SQLite.

## Generated schema

<!-- generated:data-model -->

### Default space (`chatom_` tables)

#### `chatom_space_state` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `space` | string(64) | no | — |
| `id_strategy` | string(16) | no | — |
| `table_prefix` | string(63) | no | — |
| `table_map` | json | yes | — |
| `fingerprint` | char(64) | no | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `space`.

#### `chatom_channels` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `type` | string(64) | no | — |
| `name` | string(255) | yes | — |
| `title` | string(255) | yes | — |
| `description` | text | yes | — |
| `avatar_url` | string(2048) | yes | — |
| `created_by_type` | string(32) | no | — |
| `created_by_id` | string(64) | no | — |
| `settings` | json | yes | — |
| `extra_data` | json | yes | — |
| `frozen` | boolean | no | `false` |
| `revision` | bigInteger unsigned | no | `1` |
| `next_message_position` | bigInteger unsigned | no | `0` |
| `last_message_id` | uuid | yes | — |
| `last_message_at` | dateTime | yes | — |
| `member_count` | bigInteger unsigned | no | `0` |
| `archived_at` | dateTime | yes | — |
| `locked_at` | dateTime | yes | — |
| `deleted_at` | dateTime | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_channels_type_idx` | `type` | no |
| `chatom_channels_last_message_at_idx` | `last_message_at` | no |
| `chatom_channels_last_message_id_idx` | `last_message_id` | no |

#### `chatom_members` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `channel_id` | uuid | no | — |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `channel_role` | string(32) | no | — |
| `revision` | bigInteger unsigned | no | `1` |
| `joined_at` | dateTime | no | — |
| `left_at` | dateTime | yes | — |
| `muted_until` | dateTime | yes | — |
| `last_read_message_id` | uuid | yes | — |
| `last_read_at` | dateTime | yes | — |
| `last_read_position` | bigInteger unsigned | yes | — |
| `notifications` | boolean | no | `true` |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |
| `notification_join_position` | bigInteger unsigned | no | `0` |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_members_channel_actor_unique` | `channel_id`, `actor_type`, `actor_id` | yes |
| `chatom_members_actor_left_at_idx` | `actor_type`, `actor_id`, `left_at` | no |
| `chatom_members_roster_idx` | `channel_id`, `id` | no |
| `chatom_members_last_read_message_id_idx` | `last_read_message_id` | no |
| `chatom_members_actor_type_active_idx` | `channel_id`, `actor_type`, `left_at`, `id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_members_channel_id_fk` | `channel_id` | `chatom_channels`(`id`) | cascade |

#### `chatom_messages` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `channel_id` | uuid | no | — |
| `position` | bigInteger unsigned | no | — |
| `position_source` | string(16) | no | — |
| `revision` | bigInteger unsigned | no | `1` |
| `sender_type` | string(32) | no | — |
| `sender_id` | string(64) | no | — |
| `type` | string(64) | no | — |
| `content` | json | yes | — |
| `body` | text | yes | — |
| `status` | string(16) | no | — |
| `silent` | boolean | no | `false` |
| `reply_to_id` | uuid | yes | — |
| `parent_id` | uuid | yes | — |
| `thread_root_id` | uuid | yes | — |
| `quoted_message_id` | uuid | yes | — |
| `client_message_id` | string(255) | yes | — |
| `reaction_summary` | json | yes | — |
| `extra_data` | json | yes | — |
| `edited_at` | dateTime | yes | — |
| `deleted_at` | dateTime | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_messages_channel_position_unique` | `channel_id`, `position` | yes |
| `chatom_messages_channel_sender_client_unique` | `channel_id`, `sender_type`, `sender_id`, `client_message_id` | yes |
| `chatom_messages_channel_created_at_idx` | `channel_id`, `created_at` | no |
| `chatom_messages_reply_to_id_idx` | `reply_to_id` | no |
| `chatom_messages_parent_id_idx` | `parent_id` | no |
| `chatom_messages_thread_root_id_idx` | `thread_root_id` | no |
| `chatom_messages_quoted_message_id_idx` | `quoted_message_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_messages_channel_id_fk` | `channel_id` | `chatom_channels`(`id`) | cascade |

#### `chatom_reactions` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `message_id` | uuid | no | — |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `emoji` | string(64) | no | — |
| `created_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_reactions_message_actor_emoji_unique` | `message_id`, `actor_type`, `actor_id`, `emoji` | yes |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_reactions_message_id_fk` | `message_id` | `chatom_messages`(`id`) | cascade |

#### `chatom_pins` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `channel_id` | uuid | no | — |
| `message_id` | uuid | no | — |
| `pinned_by_type` | string(32) | no | — |
| `pinned_by_id` | string(64) | no | — |
| `pinned_at` | dateTime | no | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_pins_channel_message_unique` | `channel_id`, `message_id` | yes |
| `chatom_pins_message_id_idx` | `message_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_pins_channel_id_fk` | `channel_id` | `chatom_channels`(`id`) | cascade |
| `chatom_pins_message_id_fk` | `message_id` | `chatom_messages`(`id`) | cascade |

#### `chatom_mentions` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `message_id` | uuid | no | — |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `created_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_mentions_message_actor_unique` | `message_id`, `actor_type`, `actor_id` | yes |
| `chatom_mentions_actor_idx` | `actor_type`, `actor_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_mentions_message_id_fk` | `message_id` | `chatom_messages`(`id`) | cascade |

#### `chatom_receipts` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `operation` | string(64) | no | — |
| `target_key` | string(255) | no | — |
| `client_key` | string(255) | no | — |
| `fingerprint_version` | tinyInteger unsigned | no | — |
| `fingerprint` | char(64) | no | — |
| `state` | string(16) | no | — |
| `outcome` | string(16) | yes | — |
| `resource_type` | string(64) | yes | — |
| `resource_id` | string(64) | yes | — |
| `delivery_intent_id` | string(64) | yes | — |
| `retention` | string(24) | no | — |
| `attempt` | bigInteger unsigned | no | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: —.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_receipts_receipt_key` | `actor_type`, `actor_id`, `operation`, `target_key`, `client_key` | yes |
| `chatom_receipts_prune_idx` | `state`, `retention`, `updated_at` | no |
| `chatom_receipts_delivery_intent_idx` | `delivery_intent_id` | no |

#### `chatom_outbox` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `event_id` | string(64) | no | — |
| `space` | string(64) | no | — |
| `topic` | string(255) | yes | — |
| `event` | string(128) | no | — |
| `payload` | json | no | — |
| `available_at` | dateTime | no | — |
| `dispatched_at` | dateTime | yes | — |
| `attempts` | bigInteger unsigned | no | `0` |
| `status` | string(24) | no | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_outbox_event_id_unique` | `event_id` | yes |
| `chatom_outbox_status_available_at_idx` | `status`, `available_at` | no |
| `chatom_outbox_prune_idx` | `status`, `dispatched_at`, `id` | no |

#### `chatom_audit_records` — component `audit`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `action` | string(32) | no | — |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `target` | json | no | — |
| `outcome` | string(32) | no | — |
| `correlation_id` | string(64) | yes | — |
| `occurred_at` | dateTime | no | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_audit_records_action_occurred_at_idx` | `action`, `occurred_at` | no |

#### `chatom_attachments` — component `attachments`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `message_id` | uuid | yes | — |
| `channel_id` | uuid | yes | — |
| `actor_type` | string(32) | yes | — |
| `actor_id` | string(64) | yes | — |
| `type` | string(32) | no | — |
| `url` | string(2048) | no | — |
| `size_bytes` | bigInteger unsigned | no | — |
| `name` | string(255) | yes | — |
| `meta` | json | yes | — |
| `state` | string(16) | no | `finalized` |
| `storage_key` | string(1024) | yes | — |
| `storage_driver` | string(64) | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |
| `position` | integer unsigned | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_attachments_message_id_idx` | `message_id` | no |
| `chatom_attachments_channel_id_idx` | `channel_id` | no |
| `chatom_attachments_state_created_at_idx` | `state`, `created_at` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_attachments_message_id_fk` | `message_id` | `chatom_messages`(`id`) | cascade |
| `chatom_attachments_channel_id_fk` | `channel_id` | `chatom_channels`(`id`) | cascade |

#### `chatom_webhook_endpoints` — component `webhooks`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `url` | string(2048) | no | — |
| `events` | json | no | — |
| `data_allowlist` | json | yes | — |
| `signing_secret` | text | no | — |
| `previous_signing_secret` | text | yes | — |
| `secret_version` | bigInteger unsigned | no | `1` |
| `previous_secret_version` | bigInteger unsigned | yes | — |
| `previous_secret_expires_at` | dateTime | yes | — |
| `is_active` | boolean | no | `true` |
| `revision` | bigInteger unsigned | no | `1` |
| `space` | string(64) | no | — |
| `storage_connection` | string(64) | yes | — |
| `delivery_scope` | string(24) | no | `storage` |
| `scope_allowlist` | json | yes | — |
| `allow_cross_scope` | boolean | no | `false` |
| `egress_profile` | string(64) | yes | — |
| `revoked_at` | dateTime | yes | — |
| `last_triggered_at` | dateTime | yes | — |
| `failure_count` | bigInteger unsigned | no | `0` |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_webhook_endpoints_space_active_idx` | `space`, `is_active`, `revoked_at` | no |

#### `chatom_webhook_deliveries` — component `webhooks`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `endpoint_id` | uuid | no | — |
| `event_id` | string(64) | yes | — |
| `destination_revision` | string(64) | yes | — |
| `event` | string(128) | no | — |
| `payload` | json | no | — |
| `status` | string(24) | no | — |
| `attempts` | bigInteger unsigned | no | `0` |
| `next_retry_at` | dateTime | yes | — |
| `last_error` | text | yes | — |
| `lease_token` | string(64) | yes | — |
| `lease_expires_at` | dateTime | yes | — |
| `failure_class` | string(64) | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_webhook_deliveries_event_destination_unique` | `event_id`, `destination_revision` | yes |
| `chatom_webhook_deliveries_endpoint_id_idx` | `endpoint_id` | no |
| `chatom_webhook_deliveries_status_next_retry_idx` | `status`, `next_retry_at` | no |
| `chatom_webhook_deliveries_status_lease_idx` | `status`, `lease_expires_at` | no |
| `chatom_webhook_deliveries_prune_idx` | `status`, `updated_at`, `id` | no |
| `chatom_webhook_deliveries_endpoint_status_idx` | `endpoint_id`, `status`, `created_at` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_webhook_deliveries_endpoint_id_fk` | `endpoint_id` | `chatom_webhook_endpoints`(`id`) | cascade |

#### `chatom_polls` — component `poll`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `message_id` | uuid | no | — |
| `instance_id` | string(64) | no | — |
| `version` | smallInteger | no | `1` |
| `data` | json | yes | — |
| `source_type` | string(64) | yes | — |
| `source_id` | string(64) | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_polls_message_instance_unique` | `message_id`, `instance_id` | yes |
| `chatom_polls_instance_id_idx` | `instance_id` | no |
| `chatom_polls_source_idx` | `source_type`, `source_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_polls_message_id_fk` | `message_id` | `chatom_messages`(`id`) | cascade |

#### `chatom_poll_votes` — component `poll`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `poll_instance_id` | uuid | no | — |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `option_id` | string(64) | no | — |
| `created_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_poll_votes_instance_actor_option_unique` | `poll_instance_id`, `actor_type`, `actor_id`, `option_id` | yes |
| `chatom_poll_votes_instance_option_idx` | `poll_instance_id`, `option_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_poll_votes_poll_instance_id_fk` | `poll_instance_id` | `chatom_polls`(`id`) | cascade |

#### `chatom_schema_registry` — component `registry`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `migration` | string(255) | no | — |
| `space` | string(64) | no | — |
| `connection` | string(64) | no | — |
| `component` | string(24) | no | — |
| `step` | string(255) | no | — |
| `depends_on` | json | no | — |
| `tables` | json | no | — |
| `applied_at` | dateTime | no | — |

Primary key: `migration`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_schema_registry_space_component_idx` | `space`, `component` | no |

#### `chatom_outbox_deliveries` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `delivery_id` | uuid | no | — |
| `source_kind` | string(16) | no | — |
| `source_id` | string(64) | no | — |
| `consumer_key` | string(128) | no | — |
| `destination_key` | string(191) | no | — |
| `originating_space` | string(64) | no | — |
| `source_event_id` | string(64) | yes | — |
| `handler_version` | integer unsigned | no | — |
| `payload` | json | no | — |
| `scope` | json | no | — |
| `content_hash` | char(64) | no | — |
| `progress` | json | yes | — |
| `status` | string(24) | no | — |
| `cancel_requested_at` | dateTime | yes | — |
| `cancel_reason` | string(128) | yes | — |
| `attempts` | integer unsigned | no | `0` |
| `available_at` | dateTime | no | — |
| `lease_token` | uuid | yes | — |
| `leased_until` | dateTime | yes | — |
| `last_error_code` | string(128) | yes | — |
| `last_error_summary` | string(1024) | yes | — |
| `completed_at` | dateTime | yes | — |
| `created_at` | dateTime | no | — |
| `updated_at` | dateTime | no | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_outbox_deliveries_delivery_id_unique` | `delivery_id` | yes |
| `chatom_outbox_deliveries_identity_unique` | `source_kind`, `source_id`, `consumer_key`, `destination_key` | yes |
| `chatom_outbox_deliveries_available_idx` | `status`, `available_at`, `id` | no |
| `chatom_outbox_deliveries_lease_idx` | `status`, `leased_until`, `id` | no |
| `chatom_outbox_deliveries_source_idx` | `source_kind`, `source_id` | no |
| `chatom_outbox_deliveries_prune_idx` | `status`, `updated_at`, `id` | no |

#### `chatom_agent_reply_slots` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `originating_space` | string(64) | no | — |
| `tenant_fingerprint` | char(64) | no | — |
| `invocation_key` | char(64) | no | — |
| `handler_version` | integer unsigned | no | — |
| `slot` | string(128) | no | — |
| `kind` | string(16) | no | — |
| `initial_content` | json | no | — |
| `initial_content_hash` | char(64) | no | — |
| `message_id` | uuid | yes | — |
| `authored_revision` | bigInteger unsigned | yes | — |
| `state` | string(16) | no | — |
| `created_at` | dateTime | no | — |
| `updated_at` | dateTime | no | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_agent_reply_slots_identity_unique` | `invocation_key`, `handler_version`, `slot` | yes |
| `chatom_agent_reply_slots_retention_idx` | `created_at` | no |

#### `chatom_agent_reply_changes` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `slot_id` | uuid | no | — |
| `change_key` | string(128) | no | — |
| `content` | json | no | — |
| `content_hash` | char(64) | no | — |
| `expected_revision` | bigInteger unsigned | no | — |
| `result_revision` | bigInteger unsigned | yes | — |
| `state` | string(16) | no | — |
| `created_at` | dateTime | no | — |
| `updated_at` | dateTime | no | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_agent_reply_changes_identity_unique` | `slot_id`, `change_key` | yes |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_agent_reply_changes_slot_id_fk` | `slot_id` | `chatom_agent_reply_slots`(`id`) | restrict |

#### `chatom_message_hides` — component `core`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `message_id` | uuid | no | — |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `created_at` | dateTime | no | — |

Primary key: —.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_message_hides_message_actor_unique` | `message_id`, `actor_type`, `actor_id` | yes |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_message_hides_message_id_fk` | `message_id` | `chatom_messages`(`id`) | cascade |

### Forum space (`chatom_forum_` tables owned by the `forum` component; the core tables repeat the default space)

#### `chatom_forum_categories` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `parent_id` | uuid | yes | — |
| `slug` | string(255) | no | — |
| `title` | string(255) | no | — |
| `position` | integer | no | `0` |
| `config` | json | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_categories_slug_unique` | `slug` | yes |
| `chatom_forum_categories_parent_id_idx` | `parent_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_categories_parent_id_fk` | `parent_id` | `chatom_forum_categories`(`id`) | set null |

#### `chatom_forum_tags` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `parent_id` | uuid | yes | — |
| `slug` | string(255) | no | — |
| `title` | string(255) | no | — |
| `type` | string(32) | no | `facet` |
| `is_restricted` | boolean | no | `false` |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_tags_slug_unique` | `slug` | yes |
| `chatom_forum_tags_parent_id_idx` | `parent_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_tags_parent_id_fk` | `parent_id` | `chatom_forum_tags`(`id`) | set null |

#### `chatom_forum_tag_groups` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `name` | string(255) | no | — |
| `parent_tag_id` | uuid | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_tag_groups_parent_tag_id_idx` | `parent_tag_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_tag_groups_parent_tag_id_fk` | `parent_tag_id` | `chatom_forum_tags`(`id`) | set null |

#### `chatom_forum_tag_group_members` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `tag_group_id` | uuid | no | — |
| `tag_id` | uuid | no | — |

Primary key: `tag_group_id`, `tag_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_tag_group_members_tag_id_idx` | `tag_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_tag_group_members_tag_group_id_fk` | `tag_group_id` | `chatom_forum_tag_groups`(`id`) | cascade |
| `chatom_forum_tag_group_members_tag_id_fk` | `tag_id` | `chatom_forum_tags`(`id`) | cascade |

#### `chatom_forum_topics` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `channel_id` | uuid | no | — |
| `slug` | string(255) | no | — |
| `first_message_id` | uuid | yes | — |
| `accepted_message_id` | uuid | yes | — |
| `accepted_at` | dateTime | yes | — |
| `accepted_by_member_type` | string(32) | yes | — |
| `accepted_by_member_id` | string(64) | yes | — |
| `forum_mode` | string(32) | no | `flat` |
| `sort_mode` | string(32) | yes | — |
| `view_count` | bigInteger unsigned | no | `0` |
| `pinned_at` | dateTime | yes | — |
| `closed_at` | dateTime | yes | — |
| `category_id` | uuid | yes | — |
| `hot_score` | double | no | `0` |
| `top_score` | double | no | `0` |
| `hot_rank_key` | char(21) | no | `100000000000.00000000` |
| `top_rank_key` | char(21) | no | `100000000000.00000000` |
| `needs_rerank` | boolean | no | `false` |
| `score_updated_at` | dateTime | yes | — |
| `seo_meta` | json | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `channel_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_topics_slug_unique` | `slug` | yes |
| `chatom_forum_topics_hot_idx` | `hot_score`, `channel_id` | no |
| `chatom_forum_topics_top_idx` | `top_score`, `channel_id` | no |
| `chatom_forum_topics_hot_key_idx` | `hot_rank_key`, `channel_id` | no |
| `chatom_forum_topics_top_key_idx` | `top_rank_key`, `channel_id` | no |
| `chatom_forum_topics_needs_rerank_idx` | `needs_rerank` | no |
| `chatom_forum_topics_category_id_idx` | `category_id` | no |
| `chatom_forum_topics_first_message_id_idx` | `first_message_id` | no |
| `chatom_forum_topics_accepted_message_id_idx` | `accepted_message_id` | no |
| `chatom_forum_topics_cat_hot_key_idx` | `category_id`, `hot_rank_key`, `channel_id` | no |
| `chatom_forum_topics_cat_top_key_idx` | `category_id`, `top_rank_key`, `channel_id` | no |
| `chatom_forum_topics_rerank_chan_idx` | `needs_rerank`, `channel_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_topics_channel_id_fk` | `channel_id` | `chatom_forum_channels`(`id`) | cascade |
| `chatom_forum_topics_first_message_id_fk` | `first_message_id` | `chatom_forum_messages`(`id`) | set null |
| `chatom_forum_topics_accepted_message_id_fk` | `accepted_message_id` | `chatom_forum_messages`(`id`) | set null |
| `chatom_forum_topics_category_id_fk` | `category_id` | `chatom_forum_categories`(`id`) | set null |

#### `chatom_forum_topic_tags` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `channel_id` | uuid | no | — |
| `tag_id` | uuid | no | — |

Primary key: `channel_id`, `tag_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_topic_tags_tag_id_idx` | `tag_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_topic_tags_channel_id_fk` | `channel_id` | `chatom_forum_topics`(`channel_id`) | cascade |
| `chatom_forum_topic_tags_tag_id_fk` | `tag_id` | `chatom_forum_tags`(`id`) | cascade |

#### `chatom_forum_category_tag_rules` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `category_id` | uuid | no | — |
| `tag_group_id` | uuid | no | — |
| `required` | boolean | no | `false` |
| `min_count` | integer | yes | — |
| `max_count` | integer | yes | — |
| `exclusive` | boolean | no | `false` |
| `display_order` | integer | no | `0` |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_category_tag_rules_category_id_idx` | `category_id` | no |
| `chatom_forum_category_tag_rules_tag_group_id_idx` | `tag_group_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_category_tag_rules_category_id_fk` | `category_id` | `chatom_forum_categories`(`id`) | cascade |
| `chatom_forum_category_tag_rules_tag_group_id_fk` | `tag_group_id` | `chatom_forum_tag_groups`(`id`) | cascade |

#### `chatom_forum_message_votes` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `message_id` | uuid | no | — |
| `member_type` | string(32) | no | — |
| `member_id` | string(64) | no | — |
| `vote` | smallInteger | no | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `message_id`, `member_type`, `member_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_message_votes_member_message_idx` | `member_type`, `member_id`, `message_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_message_votes_message_id_fk` | `message_id` | `chatom_forum_messages`(`id`) | cascade |

#### `chatom_forum_message_vote_stats` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `message_id` | uuid | no | — |
| `up_count` | bigInteger unsigned | no | `0` |
| `down_count` | bigInteger unsigned | no | `0` |
| `score` | bigInteger | no | `0` |
| `wilson` | double | no | `0` |
| `controversy` | double | yes | — |
| `last_vote_at` | dateTime | yes | — |
| `needs_rerank` | boolean | no | `false` |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `message_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_message_vote_stats_wilson_idx` | `wilson` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_message_vote_stats_message_id_fk` | `message_id` | `chatom_forum_messages`(`id`) | cascade |

#### `chatom_forum_topic_user_state` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `member_type` | string(32) | no | — |
| `member_id` | string(64) | no | — |
| `channel_id` | uuid | no | — |
| `last_seen_post_number` | bigInteger unsigned | no | `0` |
| `last_read_at` | dateTime | yes | — |
| `notification_level` | string(16) | no | `normal` |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |
| `last_seen_message_id` | uuid | yes | — |
| `last_seen_created_at` | dateTime | yes | — |

Primary key: `member_type`, `member_id`, `channel_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_topic_user_state_channel_id_idx` | `channel_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_topic_user_state_channel_id_fk` | `channel_id` | `chatom_forum_channels`(`id`) | cascade |

#### `chatom_forum_subscriptions` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `member_type` | string(32) | no | — |
| `member_id` | string(64) | no | — |
| `target_type` | string(32) | no | — |
| `target_id` | string(64) | no | — |
| `level` | string(16) | no | `normal` |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_subscriptions_member_target_unique` | `member_type`, `member_id`, `target_type`, `target_id` | yes |
| `chatom_forum_subscriptions_target_idx` | `target_type`, `target_id` | no |

#### `chatom_forum_flags` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `message_id` | uuid | no | — |
| `flagger_member_type` | string(32) | no | — |
| `flagger_member_id` | string(64) | no | — |
| `reason` | string(255) | no | — |
| `resolved_at` | dateTime | yes | — |
| `resolved_by_member_type` | string(32) | yes | — |
| `resolved_by_member_id` | string(64) | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_flags_message_flagger_unique` | `message_id`, `flagger_member_type`, `flagger_member_id` | yes |
| `chatom_forum_flags_message_resolved_idx` | `message_id`, `resolved_at` | no |
| `chatom_forum_flags_open_queue_idx` | `resolved_at`, `created_at` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_flags_message_id_fk` | `message_id` | `chatom_forum_messages`(`id`) | cascade |

#### `chatom_forum_moderation` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `id` | uuid | no | — |
| `message_id` | uuid | no | — |
| `action` | string(32) | no | — |
| `reason_code` | string(64) | yes | — |
| `note` | text | yes | — |
| `actor_type` | string(32) | no | — |
| `actor_id` | string(64) | no | — |
| `prev_status` | string(16) | yes | — |
| `new_status` | string(16) | yes | — |
| `created_at` | dateTime | yes | — |

Primary key: `id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_moderation_message_created_idx` | `message_id`, `created_at` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_moderation_message_id_fk` | `message_id` | `chatom_forum_messages`(`id`) | cascade |

#### `chatom_forum_member_trust` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `member_type` | string(32) | no | — |
| `member_id` | string(64) | no | — |
| `level` | smallInteger | no | `0` |
| `posts_read` | bigInteger unsigned | no | `0` |
| `replies` | bigInteger unsigned | no | `0` |
| `likes_received` | bigInteger unsigned | no | `0` |
| `last_recalc_at` | dateTime | yes | — |
| `created_at` | dateTime | yes | — |
| `updated_at` | dateTime | yes | — |

Primary key: `member_type`, `member_id`.

#### `chatom_forum_search_document` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `message_id` | uuid | no | — |
| `channel_id` | uuid | no | — |
| `category_id` | uuid | yes | — |
| `author_type` | string(32) | no | — |
| `author_id` | string(64) | no | — |
| `body_text` | text | no | — |
| `created_at` | dateTime | yes | — |

Primary key: `message_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_search_document_recent_idx` | `channel_id`, `created_at`, `message_id` | no |
| `chatom_forum_search_document_category_idx` | `category_id` | no |
| `chatom_forum_search_document_author_idx` | `author_type`, `author_id` | no |

| Foreign key | Columns | References | On delete |
| --- | --- | --- | --- |
| `chatom_forum_search_document_message_id_fk` | `message_id` | `chatom_forum_messages`(`id`) | cascade |

#### `chatom_forum_search_projection_state` — component `forum`

| Column | Type | Null | Default |
| --- | --- | --- | --- |
| `message_id` | uuid | no | — |
| `destination_id` | string(128) | no | — |
| `channel_id` | uuid | no | — |
| `generation` | bigInteger unsigned | no | `1` |
| `revision` | bigInteger unsigned | no | `0` |
| `content_hash` | string(64) | yes | — |
| `kind` | string(16) | no | `delete` |
| `source_id` | uuid | yes | — |

Primary key: `message_id`, `destination_id`.

| Index | Columns | Unique |
| --- | --- | --- |
| `chatom_forum_search_projection_state_chan_dest_idx` | `channel_id`, `destination_id` | no |

<!-- /generated:data-model -->
