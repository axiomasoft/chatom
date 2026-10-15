---
title: Recovery
description: Repair stored projections, redrive dead webhook deliveries and rehearse a restore. Every command is a dry run unless you pass --apply.
---

# Recovery

<!-- source: packages/core/src/Repair/Internal/Console/RepairCommand.php, packages/core/src/Repair/Internal/Console/RestoreRehearseCommand.php, packages/core/src/Telemetry/Enums/ProjectionCode.php, packages/core/modules/webhooks/src/Internal/Console/RedriveCommand.php -->

Three commands fix state after an incident. Each one only reports until you pass `--apply`.

## Repair a projection

chatom stores some derived values next to the source rows: member counts, last activity, reaction summaries,
unread counts, poll tallies and forum ranks. `chatom:repair` recomputes one of them and reports the drift.

```sh chatom-claim=REC-REPAIR-DRY
php artisan chatom:repair PRJ-MEMBER-COUNT --space=default --id=<channel-id>
```

The dry run prints a `chatom-repair-manifest/v1` JSON document with the number of rows checked (`count`), the
number that drifted (`drifted`) and a `digest`. Name the rows with `--id`: without it the command exits with
code 2 and asks for ids, because a repair never covers a whole space unseen (see [Find the ids](#find-the-ids)). To write the fix, repeat the command with
`--apply` and the digest of the dry run, so the apply covers what you reviewed; without the digest it is refused with
`digest_required`:

```sh
php artisan chatom:repair PRJ-MEMBER-COUNT --space=default --id=<channel-id> --apply --digest=<digest>
```

| Option | Meaning |
| --- | --- |
| `--space` | The space to repair (default `default`). |
| `--id` | The channel or message ids to check; repeatable. Required. |
| `--from` | Resume after this id. |
| `--actor` | Operator name recorded in the audit log (default `operator`). |
| `--scan` | List one page of the ids the projection covers instead of checking named ones. Never writes. |
| `--limit` | Ids per scan page (default and cap 500). |
| `--cursor` | The `extra.scan.next_cursor` of the previous page. |

Rebuildable codes: `PRJ-MEMBER-COUNT`, `PRJ-ACTIVITY`, `PRJ-REACTION`, `PRJ-UNREAD`, `PRJ-PUBLIC-READ`,
`PRJ-THREAD-ROOT`, and the package codes `PRJ-POLL-TALLY`, `PRJ-FORUM-VOTE`, `PRJ-FORUM-RANK`, `PRJ-FORUM-SEARCH`.
`PRJ-POSITION`, `PRJ-REVISION`, `PRJ-RECEIPT` and `PRJ-ATTEMPT` are verify-only: they report drift but `--apply`
refuses them, because they cannot be derived from other rows. A repair reads the live source under a row lock, so
writes that happen during the repair are included.

### Find the ids

`--scan` discovers what to check. It prints one page of ids with the manifest and digest of a dry run, reads only
and never audits:

```sh
php artisan chatom:repair PRJ-THREAD-ROOT --space=default --scan --limit=500 --json
php artisan chatom:repair PRJ-THREAD-ROOT --space=default --scan --cursor=<extra.scan.next_cursor>
```

Pages are ordered by id. The first page pins a high-water mark that the cursor carries, so rows written after the
scan began never join it, and `next_cursor` is `null` on the last page. Apply stays explicit: pass the printed ids
with `--id` and the printed `digest`; `--scan --apply` is refused. A projection that cannot list its ids answers
`repair_scan_unsupported` (`PRJ-THREAD-ROOT` is the first that can).

`PRJ-THREAD-ROOT` takes message ids and fills the thread root of replies stored before chatom wrote it: the root is
the top-level message reached through the parent chain, soft-deleted messages included. Top-level messages are
never written. Past 64 levels the stored root of the 64th ancestor is used when it names a top-level message of the
channel, so repair shallower replies first. A reply whose chain cannot be followed (a purged or foreign-channel
ancestor, a loop, a deeper chain without such a root) is listed under `extra.unresolved` with reason
`thread_unresolved`, and `--apply` stops at it; leave its id out to repair the rest.

## Redrive dead webhook deliveries

`chatom:webhooks:redrive` (from `axiomasoft/chatom-webhooks`) lists deliveries that ran out of retries. With `--apply`
it moves them back to `pending` for the relay; `--identity=<event_id>|<destination_revision>` limits it to
chosen deliveries. A redrive sends the same event again with the same CloudEvents `id` (the `webhook-id`
header), so receivers that deduplicate on it process it once. Leased, suppressed and non-dead deliveries are
skipped.

## Rehearse a restore

`chatom:restore-rehearse --database=<connection>` inventories a restored copy of your database on a disposable
connection, so you can check a backup before you need it. It refuses the live connection of the space and never
runs `migrate:down()`. It changes nothing and is not a production cutover.

## Related

- [Diagnosis](/operations/diagnosis) for finding the problem first.
- [Webhooks and the outbox](/packages/webhooks/outbox-and-relay) for the delivery states.
