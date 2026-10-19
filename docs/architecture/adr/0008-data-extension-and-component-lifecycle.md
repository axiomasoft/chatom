---
title: "ADR-0008: Data extension and component lifecycle"
description: Table ownership, companion tables, schema registry and safe component removal.
outline: [2, 3]
---

# ADR-0008: Data extension and component lifecycle

## Status

Accepted, 2026-10-19. Target architecture for 1.0; registry-backed lifecycle and its guards are established during extraction.

## Context

Spaces already isolate tables using a connection, prefix, table map and ID strategy (`bigint`, `ulid` or `uuid7`), frozen in `space_state` after the first migration. A `SchemaComponent` declares a stable `id()`, owned `tables()`, append-only `steps()`, `dependsOn()` and a pure `appliesTo(SchemaSpace)`. Steps use `SpaceSchema` without configuration or container access. Existing forum tables already extend core through companion tables; the database model needs enforcement and lifecycle tracking rather than replacement.

A removed provider can also remove its space from the compiled graph while leaving its data intact. Migration wrapper names cannot recover that identity: underscores make component/space boundaries ambiguous and a space slug loses the original ID. A schema registry is the source of lifecycle identity.

## Decision

### Ownership rules

- **O1 — One table owner.** A table belongs to its creating component, declared in `tables()`; a component belongs to one package through `extra.chatom.owns.schema-components`. Only that owner changes DDL or writes rows, including writes requested through the owner's operation or port.
- **O2 — No ALTER of foreign tables.** A package adds no columns, indexes, triggers or foreign keys inside another component's tables, in either default or custom spaces.
- **O3 — Extend with companion tables.** Package data about a core entity lives in a package-owned table. For 1:1 data, use the core entity ID as primary key with the space's key type via `$schema->reference()`. For 1:N data, use an own primary key plus an indexed reference. Declare the referenced component in `dependsOn()`. Cascade on delete only when the companion row has no meaning without its parent.
- **O4 — Foreign keys follow `dependsOn()`.** References stay within one space and target only declared dependency components. Cross-space foreign keys and cross-space transactions are unsupported.
- **O5 — Logical table names are globally unique.** `SchemaCompiler` checks all registered components, not just components in one space. New package tables use a package prefix, such as `comment_nodes` or `poll_votes`. Existing names such as forum's `topics` and `tags` stay unchanged.
- **O6 — Lightweight host data uses `extra_data` JSON.** Channels/messages can carry validated host data through `MessageContributor` or document nodes, without EAV. Host data needing queries or indexes uses a host plugin's own schema component through the same SPI.
- **O7 — One projection writer and a rebuilder.** Each projection has one writer and a `ProjectionRebuilder`; each denormalized field also has one writer.
- **O8 — Space is not package.** Composer name, plugin ID, space ID, table prefix and route prefix are independent. A package may supply a default space, such as `forum`, which the host may rename through package configuration.

### Companion-table example

The future comments package illustrates a 1:1 extension of messages in the same space. Its component declares `dependsOn() = ['core']`:

```php
$schema->create('comment_nodes', static function (Blueprint $table) use ($schema): void {
    $schema->reference($table, 'message_id');
    $table->primary('message_id');
    $schema->reference($table, 'root_id');
    $table->string('path', 180);
    $table->unsignedTinyInteger('depth');
    $schema->counter($table, 'reply_count', 0);
    $schema->time($table, 'last_reply_at');
    $schema->index($table, ['root_id', 'path'], 'root_path_idx');
    $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
});
```

The materialized path concatenates zero-padded, 20-digit message-position segments, with no separators and only digits. A root has depth 0 and one segment; depth is at most 8, so nine segments fit `varchar(180)`. This is a target design example; comments is a future package. It attaches behavior to configured channel types and applies its component by the `comments` capability, without owning forum's channel type.

Future adoption by an existing forum installation does not change the historical forum component's dependencies. If forum needs tables over comments, it adds `forum_comments`, depending on `core`, `comments` and `forum`, with a first step later than both feature components. The comments-owned `CommentTreeRebuilder` backfills comments data; forum never writes those tables. Forum's public API can remain unchanged, permitting a minor release.

### Registration and activation

Composer installation makes the provider available; Laravel auto-discovery calls its `register()`, which registers the plugin through `Plugins::add()`. Availability inside a space is controlled by capabilities. A host can disable discovery through `extra.laravel.dont-discover` or disable the plugin through the existing `chatom.plugins.disabled` key. Data remains intact in both cases.

The target removes `Plugins::module()`, `activeModules()`, `offered()`, `ModuleActivation`, `chatom.modules` and `chatom:install --modules`. Distribution modules no longer remain in core. Extraction temporarily retains the old activation path until all extracted providers switch together; the final lifecycle below is the 1.0 contract.

### Schema registry

Core's `registry` component applies only to the default space. Its first step is `2026_10_20_000001_create_schema_registry`, creating logical table `schema_registry`:

| Column | Type | Meaning |
| --- | --- | --- |
| `migration` | string(255), primary key | Wrapper name matching the journal row |
| `space` | string(64) | Original space ID, not its slug |
| `connection` | string(64) | Space connection when applied |
| `component` | string(24) | Component ID |
| `step` | string(255) | Step ID |
| `depends_on` | JSON | Component dependencies when applied |
| `tables` | JSON | Physical table names in this space |
| `applied_at` | timestamp | Application time |

After successful step execution, `StepMigration::up()` upserts the row on the default-space connection; `down()` removes it. `chatom:schema:sync` idempotently reconciles already-applied steps of compiled components from each space's journal. Before removing any package, run `chatom:schema:sync` and `migrate` on version 1.0, and drain that package's queue; removed job classes cannot be deserialized.

### Component lifecycle

Package installation and schema installation are separate:

| State | Meaning and observable behavior |
| --- | --- |
| Installed package | Composer makes the provider autoloadable; installation alone does not apply schema steps |
| Registered package | Laravel auto-discovery registers the plugin through `Plugins::add()`; it participates in the compiled graph unless globally disabled, and schema may still be pending |
| Active in a space | The space enables the feature's capability; its operations and stages can run in that space |
| `pending` | A compiled component has unapplied steps; existing status behavior is retained |
| Installed component: `applied` | A compiled step is in its space's journal; status exits 0 |
| `unregistered` | Registry row's `(space, component)` has no compiled owner, because the package was removed or disabled; status exits 0 and tables remain |
| Uninstalled | Explicit uninstall removes component tables and registry rows while the package is installed and registered; code may then be removed |

`unregistered` replaces `installed-inactive`. Space, connection and physical table names come from the registry even when the space itself is absent from the graph. Doctor emits `SCHEMA_COMPONENT_UNREGISTERED [<space>] <component>: package not registered; <n> tables kept (<tables>). Reinstall the package, or run chatom:schema:uninstall --space=<space> --component=<component> --force while it is installed.`

`migrate` and `chatom:schema:sync` do not modify unregistered components. Re-registering without uninstall returns the component to `applied`, without new journal entries or registry changes. Disabling a package, removing code and removing data are three separate operations; `composer remove` never deletes data.

Explicit removal uses the existing `chatom:schema:uninstall --space=<space> --component=<component> --force`. It requires a compiled component and its step classes. Existing behavior without `--force` remains; no dry-run is promised. Uninstall is rejected with `SCHEMA_UNINSTALL_DEPENDENT [<space>] <component> is required by <dependent>` whenever registry rows in the same space depend on the component, whether those dependents are registered or not. Uninstall dependents first.

Unknown host table overrides in `chatom.spaces.<space>.tables` produce doctor warning `SPACE_TABLE_OVERRIDE_UNKNOWN [<space>] <table>` rather than preventing boot after a package is unregistered. `missing-file` and `applied-without-file` retain existing behavior. A Chatom wrapper/journal entry in neither the expected plan nor registry is `orphaned`, retaining exit 1.

### Schema freeze

Before 1.0, only new append-only steps in owned components are permitted: new tables, nullable columns and indexes. Existing steps are immutable, including for installations that already ran `schema:sync`; `down()` is for development or explicit uninstall.

After 1.0, a minor release may add a table, nullable column, index or new step. Renaming, dropping, changing a type, changing a step ID or changing the meaning of a JSON field requires a major release. Package relocation creates no schema step and adds zero journal rows; the separately introduced registry is an explicit core schema addition.

## Consequences

Shared spaces remain safe to compose and remove. Companion tables avoid collisions with future core migrations and prevent optional packages from altering large foreign tables. The registry preserves ownership after code disappears and prevents destructive removal while a registered or unregistered dependent still needs a component.

Compiler checks, companion-table policy tests and extraction rehearsals enforce these rules. Existing forum tables, identities and steps are retained.

## Alternatives considered

- **Single package with modules:** rejected as a delivery boundary under ADR-0006; optional data still needs an explicit owner and lifecycle.
- **11 packages incl. drivers:** rejected because drivers without their own artifacts belong in core; package count does not solve schema ownership.
- **ALTER foreign tables or parse wrapper names:** rejected because foreign DDL makes safe uninstall and shared-space composition unreliable, and wrapper names do not uniquely encode original identities.
