---
title: Diagnosis
description: Read-only chatom:doctor. Exit 0 is not process health.
release_truth: mixed
---

# Diagnosis

Cookbook for UX06. Runtime proofs are P10.3 (`findings/P10/doctor-evidence.md`). This page does not invent exporter, log-body, or SLA claims.

```sh chatom-claim=REC-DOCTOR
php artisan chatom:doctor
php artisan chatom:doctor --format=json --panel=default
```

## What the command is

| Fact | Evidence |
| --- | --- |
| Read-only | Query listener in `DoctorCommandTest` rejects INSERT/UPDATE/DELETE |
| JSON keys | `ok`, `panel`, `generated_at`, `findings[]`, `slices{DOC-*}` |
| Exit 0 | No **error**-severity findings. Warnings (drift, DLQ) still exit 0 |
| Secrets | Signing secrets, URL userinfo, message bodies and drifted row ids are absent |

Slices: `DOC-CONFIG`, `DOC-CONNECT`, `DOC-SCHEMA`, `DOC-INDEX`, `DOC-BACKLOG`, `DOC-DRIFT`, `DOC-WORKER`. Drift is not repair. Repair is [Recovery](./recovery).

## Packed-artifact limitation

The P11.2 Laravel comments receipt used a live engine zip whose command list is `install`, `make-panel`, `panel:migrations`, `prune`, `backfill-message-positions` — **not** `doctor`. Treat `REC-DOCTOR` as a worktree/P10 snapshot claim until P09 reruns packed cells that register `chatom:doctor`. See [Release truth](/reference/release-truth).

Do not paste doctor JSON that contains seeded fixture content into issues.
