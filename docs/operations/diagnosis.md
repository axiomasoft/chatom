---
title: Diagnosis
description: Read-only chatom:doctor. Exit 0 is not process health.
---

# Diagnosis

How to read the report of `chatom:doctor`. This page does not describe exporters, log bodies or SLAs; for the signals and alerts, see [Monitoring](/operations/monitoring).

```sh chatom-claim=REC-DOCTOR
php artisan chatom:doctor
php artisan chatom:doctor --format=json --space=default
```

## What the command does

- **Read-only.** Doctor never writes; run it in CI, in a deploy hook or against production.
- **Exit code.** `0` when there is no finding of severity `error`. Warnings (drift, a dead-letter backlog)
  still exit `0`, so `0` means "configured correctly", not "the workers are healthy".
- **JSON.** `--format=json` prints `ok`, `space`, `generated_at` and `findings[]`. Each finding has `code`,
  `severity` (`info`, `warning`, `error`), `slice`, `message` and `remediation`.
- **No secrets.** Signing secrets, URL credentials, message bodies and row ids are never printed.

Findings are grouped in slices: `DOC-CONFIG`, `DOC-CONNECT`, `DOC-SCHEMA`, `DOC-INDEX`, `DOC-BACKLOG`,
`DOC-DRIFT`, `DOC-STORED` and `DOC-WORKER`. Doctor reports drift but does not repair it; see [Recovery](/operations/recovery).

::: info SQLite
SQLite does not expose full column, index and foreign key definitions, so on SQLite doctor reports each of
them as a `schema.*-definition-unverified` warning. They are expected on a development database. Run doctor
against PostgreSQL or MySQL to verify the schema.
:::

## When the database is unreachable

If the space connection fails, doctor reports `DOC-CONNECT-001`, skips the database checks and still prints
the JSON output and the config and worker diagnostics.

Do not paste doctor JSON that contains seeded fixture content into issues.
