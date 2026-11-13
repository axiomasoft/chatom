---
title: Schema lifecycle
description: How chatom creates, checks, repairs and removes its tables — steps, sync, status, doctor, repair, uninstall, forward-fix and your own columns.
---

# Schema lifecycle

chatom's tables are created by **schema steps**: small classes, one per table (or table change), shipped by the package that owns the table. A step is never edited after release; a change is a new step. The tables the steps produce are listed in the [data model reference](/reference/data-model).

## From steps to migrations

`php artisan chatom:schema:sync` writes one thin Laravel migration per step and space into your application (`database/migrations/chatom`, or `chatom.migrations.path`). The file only names the space, component and step; the DDL stays in the package. Then `php artisan migrate` runs them in order and Laravel's `migrations` table is the only journal of what ran. Run `sync` again after installing a package or adding a space; `sync --check` fails in CI when a file is missing.

Every space is migrated independently, on its own connection, with its own table prefix. Steps of one space run in the order of their file names; a component that depends on another (for example `poll` on `core`) always sorts after it.

`chatom:install` applies the chosen id strategy to the current process before synchronizing or migrating. Choosing a different strategy requires access to the configured databases: the installer refuses to change an already installed space, before updating `.env`. Keeping the configured strategy and declining migration lets you prepare an install without a database connection.

## Looking at the state

| Command | Question it answers |
| --- | --- |
| `chatom:schema:status` | Which steps are applied, pending, missing a file, or orphaned. |
| `chatom:schema:doctor` | Does the real database match what the applied steps produce. |

`doctor` compares tables, columns, keys, indexes, foreign keys, CHECK constraints and the recorded space definition, and only reads. Shapes the database catalog cannot prove are reported as `unverified` instead of passing; see [Commands](/operations/schema) for the finding kinds.

## When a step fails halfway

On PostgreSQL a step runs in a transaction, so a failure leaves nothing behind and you fix the cause and migrate again. MySQL and SQLite do not roll back DDL: the tables the step already created stay, the step is not journalled, and the next `migrate` stops with `schema_conflict` and names `chatom:schema:repair`.

`chatom:schema:repair` never changes a database object. It records the step in the journal only when every object the step creates exists exactly as recorded and nothing is `unverified`; otherwise it refuses with the differences. After a half-applied step the objects usually do not match, so drop them by hand (they may hold data you want to keep), then run `migrate`.

## Changing a space definition

The id strategy, table prefix and table map of a space are recorded in its `space_state` table on first install. Changing them afterwards makes the next step fail with `space_definition_drift`; chatom does not rename tables for you. Rename the objects yourself, then `chatom:schema:repair --space=<id> --accept-definition` rewrites the record once `doctor` finds nothing for that space.

On PostgreSQL 18, the catalog proof covers the complete V1 baseline, including primary and UNIQUE keys, its CHECK expressions and PostgreSQL generated search columns, functions and triggers. A correctly installed baseline has no findings, and a correct manual rename can pass `--accept-definition`. The proof checks column collation and MySQL unsigned types, constraint validation and enforcement, foreign-key actions and MATCH, index methods and PostgreSQL function and trigger modifiers. The MySQL proof attests those modifiers only for a catalog family the doctor has already proven; any other modifier stays `unverified` and blocks repair. Unknown expressions, unsupported modifiers or missing metadata remain `unverified` and block repair; the proof does not accept arbitrary SQL definitions by text alone.

## Removing a component

`chatom:schema:uninstall --space=<id> --component=<id>` runs the `down()` of the component's applied steps in reverse order and removes their journal rows. It destroys the data of those tables, refuses while an applied component depends on it, and needs `--force` in production and non-interactive runs. Running `migrate` again recreates the tables empty.

Uninstall and migration rollback also verify the recorded space fingerprint before dropping anything. A changed id strategy, prefix or table map refuses the operation and leaves its journal entries in place.

## Forward-fix, not rollback

Released steps are immutable. To change a released table, ship a new step (a later file name) that alters it; do not edit an old step or run `migrate:rollback` against chatom migrations in production.

## Your own columns

Add custom columns to chatom tables in your application's own migrations, with file names that sort after `2026_10_01_*`. `doctor` reports a column no step created as `unexpected-column`; treat that as the expected note for your additions, or keep them in a separate table. Never write to a table owned by another package from your migrations.
