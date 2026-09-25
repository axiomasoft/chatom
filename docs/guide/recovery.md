---
title: Recovery
description: Dry-run repair, redrive and restore rehearsal. Mutation is explicit.
release_truth: mixed
---

# Recovery

Cookbook for UX06. Proofs: P10.4 `findings/P10/repair-recovery-evidence.md` and [P10 downstream](https://github.com/axioma-studio/chatom) contract bans.

```sh chatom-claim=REC-REPAIR-DRY
php artisan chatom:repair PRJ-MEMBER-COUNT --panel=default
```

Omit `--apply` for dry-run. The same default applies to `chatom:redrive` and `chatom:restore-rehearse`.

## Exact outcomes

| Command | Default result | Mutating path | Refused |
| --- | --- | --- | --- |
| `chatom:repair {PRJ-*}` | Manifest `chatom-repair-manifest/v1`. Projection tables unchanged | `--apply` with `--panel`, finite `--id`, dry-run `--digest` | `PRJ-POSITION` / `REVISION` / `RECEIPT` / `ATTEMPT` (`verify_only`) |
| `chatom:redrive` | Dry-run identities `event_id\|destination_revision` | `--apply` CAS `dead→pending` or `dead→suppressed` | leased, already `suppressed`, not-dead, missing |
| `chatom:restore-rehearse` | Inventory on a **disposable** `--database=` | none | Live panel connection. Never `migrate:down()` |

Rebuildable `PRJ-*` **catch up from the live source** under the row lock. Apply does not freeze dry-run counters.

Redrive does not mint a second `event_id` and does not unsend HTTP bytes.

Restore rehearsal is not production cutover (P12).

## Packed-artifact limitation

`chatom:repair` / `redrive` / `restore-rehearse` are P10 engine commands. The P11.2 packed zip used for comments did not register `doctor`; do not assume every P09 cell lists these commands until those cells are rerun.
