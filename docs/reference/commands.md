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

## `chatom:webhooks:egress-profile`

Installed by `axiomasoft/chatom-webhooks`:

```sh
chatom:webhooks:egress-profile <endpoint> [profile] [--clear] [--space=default]
```

Specify a configured egress profile (or `public`), or use `--clear` to restore the
implicit public profile. The endpoint is resolved in the selected space. A private
profile requires `trusted_global` scope with a finite allowlist. Unknown profiles,
missing endpoints and conflicting arguments exit `1` without an assignment. A
successful assignment increments its destination revision and writes an audit record
with actor `system:cli`; the command's shell access provides operator authority.
See [Private egress profiles](/realtime/webhooks#private-egress-profiles).

## `chatom:schema:sync`

```
chatom:schema:sync [--space=<id>] [--check]
```

Writes the thin migration file of every step of every non-default space that does not have one yet. A file's content is a pure function of the planned step; an existing file is **never overwritten**.

| Option | Effect |
| --- | --- |
| `--space=` | Only this space. |
| `--check` | Write nothing; report what would change. |

Each line is `written`, `would-write` or `conflict` (a file with that name exists but its content differs — edit nothing by hand, delete it and sync again). The last line is a JSON count, e.g. `chatom:schema:sync {"written":14}`. Exit code `1` when `--check` finds a file to write or any file conflicts.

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
| `orphaned` | A chatom migration no installed component expects any more (only without `--space`). |
| `missing-object` | `applied`, but a table the step created is gone. |
| `unexpected-object` | `pending`, but the table already exists. |

Exit code `1` for any state other than `applied` and `pending`.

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

## `chatom:schema:repair`

```
chatom:schema:repair --space=<id> --component=<id> --step=<id>
chatom:schema:repair --space=<id> --accept-definition
```

Never creates, alters or drops a database object. The first form writes the journal row of one step, only when every object the step creates exists exactly as recorded and nothing is unverified. The second form rewrites the `space_state` row after you changed the space definition and renamed the objects by hand, only when `chatom:schema:doctor` finds nothing for that space. Otherwise it exits `1` with `repair_refused` and the differences, and writes nothing. Steps that create no table are not repairable.

## `chatom:schema:uninstall`

```
chatom:schema:uninstall --space=<id> --component=<id> [--force]
```

Destroys data. Runs the `down()` of the component's applied steps in reverse order and removes their journal rows. Refused while an applied component depends on it. In production and non-interactive runs it requires `--force`; interactively it asks for confirmation. PostgreSQL runs each `down()` in a transaction; on MySQL and SQLite a failure leaves the objects dropped so far.

## What a migration refuses

The runner never repairs state on its own:

- a step whose tables already exist but are not journalled fails with the `schema_conflict` error and names the `chatom:schema:repair` command. After a step fails halfway, PostgreSQL has rolled the whole step back; MySQL and SQLite keep the half-built tables, repair refuses them, and you drop them by hand before migrating again;
- a step after the first fails with `space_definition_drift` when the space's id strategy, table prefix or table map changed since its first `migrate`.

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
