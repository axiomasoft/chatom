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

## What a migration refuses

The runner never repairs state on its own:

- a step whose tables already exist but are not journalled fails with the `schema_conflict` error and names the `chatom:schema:repair` command;
- a step after the first fails with `space_definition_drift` when the space's id strategy, table prefix or table map changed since its first `migrate`.
