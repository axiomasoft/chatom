---
title: Recovery
description: Dry-run repair, redrive and restore rehearsal. Mutation is explicit.
release_truth: mixed
---

# Recovery

Repair, redrive and restore rehearsal. Each command is a dry run unless you pass `--apply`.

```sh chatom-claim=REC-REPAIR-DRY
php artisan chatom:repair PRJ-MEMBER-COUNT --space=default
```

Omit `--apply` for dry-run. The same default applies to `chatom:redrive` and `chatom:restore-rehearse`.

## Exact outcomes

| Command | Default result | Mutating path | Refused |
| --- | --- | --- | --- |
| `chatom:repair {PRJ-*}` | Manifest `chatom-repair-manifest/v1`. Projection tables unchanged | `--apply` with `--space`, finite `--id`, dry-run `--digest` | `PRJ-POSITION` / `REVISION` / `RECEIPT` / `ATTEMPT` (`verify_only`) |
| `chatom:redrive` | Dry-run identities `event_id\|destination_revision` | `--apply` CAS `dead→pending` or `dead→suppressed` | leased, already `suppressed`, not-dead, missing |
| `chatom:restore-rehearse` | Inventory on a **disposable** `--database=` | none | Live space connection. Never `migrate:down()` |

Rebuildable `PRJ-*` **catch up from the live source** under the row lock. Apply does not freeze dry-run counters.

Redrive preserves the CloudEvents `id` (`webhook-id`) and does not unsend HTTP bytes. Receivers deduplicate verified deliveries by `(source, id)` per consumer; a redrive does not create a new domain fact. See [Webhooks & the outbox](/packages/webhooks/outbox-and-relay).

Restore rehearsal is not a production cutover.

## Packed command ownership

`chatom:repair` and `chatom:restore-rehearse` are engine commands.
`chatom:redrive` is registered by `axiomasoft/chatom-webhooks`.
The core smoke test of the packed archive verifies that the repair and doctor commands are registered; the comments reference consumer uses the same archive.
