---
title: Diagnosis
description: Read-only chatom:doctor. Exit 0 is not process health.
release_truth: mixed
---

# Diagnosis

How to read the report of `chatom:doctor`. This page does not describe exporters, log bodies or SLAs; for the signals and alerts, see [Monitoring](/operations/monitoring).

```sh chatom-claim=REC-DOCTOR
php artisan chatom:doctor
php artisan chatom:doctor --format=json --space=default
```

## What the command is

| Fact | Evidence |
| --- | --- |
| Read-only | Query listener in `DoctorCommandTest` rejects INSERT/UPDATE/DELETE |
| JSON keys | `ok`, `space`, `generated_at`, `findings[]`, `slices{DOC-*}` |
| Exit 0 | No **error**-severity findings. Warnings (drift, DLQ) still exit 0 |
| Secrets | Signing secrets, URL userinfo, message bodies and drifted row ids are absent |

Slices: `DOC-CONFIG`, `DOC-CONNECT`, `DOC-SCHEMA`, `DOC-INDEX`, `DOC-BACKLOG`, `DOC-DRIFT`, `DOC-WORKER`. Drift is not repair. Repair is [Recovery](/operations/recovery).

## Packed command evidence

The core smoke test of the packed archive checks that `chatom:doctor` is registered, and the comments reference consumer installs the same archive. If the space
connection fails, doctor reports `DOC-CONNECT-001` and skips database slices
while keeping JSON output and config/worker diagnostics. See [Release truth](/reference/release-truth).

Do not paste doctor JSON that contains seeded fixture content into issues.
