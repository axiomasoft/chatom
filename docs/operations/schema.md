---
title: Schema commands
---

# Schema commands

Every table chatom owns is created by Laravel migrations: one migration per (space × component × step), named `{timestamp}_chatom_{space}_{component}_{name}`. The migration file is a thin shell — it only names the space, component and step; the schema lives in the step class shipped by the package. The Laravel `migrations` table is the single journal.

- **Default space** — the files are committed inside the packages and loaded with `loadMigrationsFrom()`. Nothing is published.
- **Every other space** — `chatom:schema:sync` writes the files into your application (`database/migrations/chatom`, or `chatom.migrations.path`), which chatom then loads.

After adding a space or a chatom package run both commands, in this order:

```sh
php artisan chatom:schema:sync && php artisan migrate
```

## `chatom:schema:sync`

```
chatom:schema:sync [--space=<id>] [--check] [--json] [-v]
```

Writes the thin migration file of every step of every non-default space (and of external default-space components) that does not have one yet. The default space's own migrations ship in the packages and count as up to date. A file's content is a pure function of the planned step; an existing file is **never overwritten**.

| Option | Effect |
| --- | --- |
| `--space=` | Only this space. |
| `--check` | Write nothing; list the missing files. |
| `--json` | Print `ok`, the `counts` per status (`present`, `written`, `would-write`, `conflict`) and every file. |
| `-v` | Also list the files written. |

By default the command prints one summary line, for example `Wrote 14 migration files, 10 already up to date.` Files that need action are listed above it: `Missing` (with `--check`) and `Changed` (a file with that name exists but its content differs; delete it and sync again unless the edit is intentional). Exit code `1` when `--check` finds a missing file or any file conflicts.

Without `--check` it also reconciles the [schema registry](#the-schema-registry): every step of a registered component that is in the migrations journal but has no registry row gets one, and so does every step the component retired (an old journal keeps those, and without the row the component would not be known once its package is gone). Rows that exist are left as they are, so the command is safe to repeat. It never touches the steps of a component whose package is not registered.

## `chatom:schema:status`

```
chatom:schema:status [--space=<id>] [--json]
```

Lists every expected step with its state:

| State | Meaning |
| --- | --- |
| `applied` | File present and journalled. |
| `pending` | File present, not migrated yet. |
| `missing-file` | Neither file nor journal row — run `chatom:schema:sync`. |
| `applied-without-file` | Journalled, but the file was deleted. |
| `unregistered` | The registry has a row for a component that is not in the compiled schema any more: its package was removed, is in `extra.laravel.dont-discover` or in `chatom.plugins.disabled`. Its space may be gone too (the forum space disappears with the forum package). The row shows the space, connection and tables the registry recorded. Tables and rows stay. |
| `orphaned` | A chatom migration file or journal row that is neither expected by a compiled component nor in the registry (only without `--space`). |
| `missing-object` | `applied`, but a table the step created is gone. |
| `unexpected-object` | `pending`, but the table already exists. |

Exit code `1` for any state other than `applied`, `pending` and `unregistered`. A step that a component retired stays in an old journal without a step to run; while the component is compiled it is not listed and is not `orphaned`, and once the package is gone its registry row makes it part of the `unregistered` component (exit 0).

`migrate` and `chatom:schema:sync` never run, change or drop anything of an `unregistered` component. Registering the package again makes its steps `applied` again: the journal gets no new row and the registry stays as it was.

## `chatom:schema:doctor`

```
chatom:schema:doctor [--space=<id>] [--json]
```

Compares the tables, columns, primary keys, indexes, foreign keys, CHECK constraints, triggers and functions of each space with what its applied steps produce, plus the `space_state` fingerprint and tables named like the space that no step owns. Read-only. Each line is `<kind> <table>.<subject>` with the expected and actual shape; the last line is `chatom:schema:doctor findings=<n>`.

| Kind | Meaning |
| --- | --- |
| `missing-table`, `missing-column`, `missing-index`, `missing-foreign-key`, `missing-object` | Expected by an applied step, absent. |
| `unexpected-table`, `unexpected-column`, `unexpected-index`, `unexpected-foreign-key`, `unexpected-object` | Present, expected by no applied step. |
| `column-type`, `column-nullable`, `column-collation`, `column-auto-increment`, `column-generation`, `primary-key`, `index-shape`, `foreign-key-shape`, `object-definition` | Present, but different. |
| `space-drift` | The recorded `space_state` fingerprint differs from the current space definition. |
| `column-definition-unverified`, `index-definition-unverified`, `foreign-key-definition-unverified`, `object-definition-unverified` | The catalog cannot attest the shape (for example SQLite varchar lengths or foreign-key deferrability, unsupported key modifiers or CHECK expressions). Never counted as clean. |

Exit code `1` on any finding, including unverified ones: `findings=0` means every compared shape was proven. `chatom:doctor` reports the same findings in its `DOC-SCHEMA` slice as `schema.<kind>` (unverified ones as warnings).

The doctor also prints warnings. A warning never changes the exit code; with `--json` it is a row with `"severity": "warning"` and the code in `kind` (findings carry `"severity": "error"`):

| Code | Meaning |
| --- | --- |
| `SCHEMA_COMPONENT_UNREGISTERED [<space>] <component>: package not registered; <n> tables kept (<tables>). Reinstall the package, or run chatom:schema:uninstall --space=<space> --component=<component> --force while it is installed.` | The registry has rows for a component that is not in the compiled schema. Its tables are not reported as `unexpected-table`. |
| `SPACE_TABLE_OVERRIDE_UNKNOWN [<space>] <table>` | A table override of the space (`chatom.spaces.<space>.tables`) names a logical table no compiled component has: the package that owned it is not registered, or the name has a typo. The application still boots. |

## `chatom:schema:repair`

```
chatom:schema:repair --space=<id> --component=<id> --step=<id>
chatom:schema:repair --space=<id> --accept-definition
```

Never creates, alters or drops a database object. The first form writes the journal row (and the registry row) of one step, only when every object the step creates exists exactly as recorded and nothing is unverified. The second form rewrites the `space_state` row after you changed the space definition and renamed the objects by hand, only when `chatom:schema:doctor` finds nothing for that space. Otherwise it exits `1` with `repair_refused` and the differences, and writes nothing. Steps that create no table are not repairable.

## `chatom:schema:uninstall`

```
chatom:schema:uninstall --space=<id> --component=<id> [--force]
```

Destroys data. Runs the `down()` of the component's applied steps in reverse order and removes their journal and registry rows, and the registry rows of the steps the component retired. The component must be compiled (the command needs its step classes), so remove the data of a package while it is still installed. In production and non-interactive runs it requires `--force`; interactively it asks for confirmation. PostgreSQL runs each `down()` in a transaction; on MySQL and SQLite a failure leaves the objects dropped so far.

Refused with exit code `1` and no change while another component of the same space depends on it, whether that component is registered or not: the registry lists the dependents of every installed step.

```
SCHEMA_UNINSTALL_DEPENDENT [<space>] <component> is required by <dependent>
```

Uninstall the dependent first.

## The schema registry

The `registry` component (default space only) owns the `schema_registry` table, one row per applied step: the original space id, the connection of the space, the component and step ids, the component's dependencies and tables, and when the step was applied (see [Data model](/reference/data-model)). The generated migration writes the row after the step runs and deletes it when the step is rolled back, `chatom:schema:repair` writes the row of a step it records, and `chatom:schema:uninstall` deletes the rows of the steps it drops.

The registry is how the commands know a component whose package is gone. A migration name is never taken apart for that: space ids and component ids both contain `_`, so `sales_eu` + `comments` and `sales` + `eu_comments` would read the same.

Before you remove a package, run `chatom:schema:sync` and `migrate` on the current version so that every applied step has its row, and wait until the queue of the package is empty (a job of a removed package is not deserialized).

## What a migration refuses

The runner never repairs state on its own:

- a step whose tables already exist but are not journalled fails with the `schema_conflict` error and names the `chatom:schema:repair` command. After a step fails halfway, PostgreSQL has rolled the whole step back; MySQL and SQLite keep the half-built tables, repair refuses them, and you drop them by hand before migrating again;
- a step after the first fails with `space_definition_drift` when the space's id strategy, table prefix or table map changed since its first `migrate`.

If the configured space id differs from the id stored in the same physical `space_state` table, upgrade and rollback refuse with `schema_conflict`. Restore the original space id in configuration and retain the tables, state row and migration journal. A configuration rename does not migrate stored identity. If a state row was lost, restore it from a verified backup before upgrading; `--accept-definition` does not recover a missing identity.

# Node commands

## `chatom:nodes:upgrade`

```
chatom:nodes:upgrade [--node=<slug>] [--space=<id>...] [--chunk=500] [--dry-run]
```

Reads upgrade a stored node of an older version lazily; this command makes the stored data current. For each node
(`--node`, or every node that has an upgrade chain) it scans the messages of the spaces (`--space`, default all) in
chunks of `--chunk` (1 to 1000), upgrades the nodes of older versions through their chain, checks that the result
decodes into the node's payload, passes its rules and keeps the message size bound (`chatom.messages.max_content_bytes`), and rewrites the message with one
`UPDATE … WHERE id = ? AND revision = ?`. The revision, body and update time of a message are not changed, and a
message that a concurrent edit changed meanwhile is skipped. It prints one line per node:

```
chatom:nodes:upgrade node=acme.badge scanned=3 upgraded=3 conflicts=0 invalid=0
```

| Counter | Meaning |
| --- | --- |
| `scanned` | messages that carry a node of that slug at an older version |
| `upgraded` | messages rewritten (with `--dry-run`: that would be rewritten) |
| `conflicts` | messages skipped because their revision changed under the scan |
| `invalid` | messages left untouched because an upgrader failed, the upgraded data does not decode or the upgraded message exceeds the size bound; the command then exits `1` |

`--dry-run` writes nothing. A node that is not registered, or a space that is not defined, is refused with exit `1`.
