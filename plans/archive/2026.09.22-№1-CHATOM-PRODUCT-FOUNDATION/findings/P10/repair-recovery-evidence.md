# P10.4 repair, redrive and restore evidence

**Item:** P10.4  
**Date:** 2026-09-25  
**Affirms:** D25 E-REPAIR / E-RESTORE, D21 redrive identity, A06 projection matrix, A24 AUD-REPAIR / AUD-REDRIVE

## Commands

| Command | Default | Mutating flag |
|:--|:--|:--|
| `php artisan chatom:repair {PRJ-*} {--panel=} {--id=*} {--from=} {--digest=} {--actor=}` | dry-run manifest `chatom-repair-manifest/v1` | `--apply` |
| `php artisan chatom:redrive {--identity=*} {--actor=}` | dry-run identities `event_id\|destination_revision` | `--apply` |
| `php artisan chatom:restore-rehearse {--database=} {--panel=}` | inventory only | none; refuses the live panel connection |

Dry-run writes A24 on the application connection and does not write projection tables. Apply requires a finite `--id` range and the dry-run digest. Resume uses `--from` as the last completed pk; the digest stays the original range. A checkpoint outside that range is refused before any projection write.

## Projection matrix (A06 / D25)

| PRJ-* | Apply | Concurrency | Proof |
|:--|:--|:--|:--|
| PRJ-POSITION / REVISION / RECEIPT / ATTEMPT | refuse `verify_only` | n/a | `ProjectionRepairTest` |
| PRJ-MEMBER-COUNT | recount active seats | catch-up from live memberships | same; join between dry-run and apply |
| PRJ-ACTIVITY | max remaining commit position | catch-up | same |
| PRJ-REACTION | group reaction rows | catch-up | same |
| PRJ-UNREAD | recompute `unread_count` | catch-up; mark unchanged | same |
| PRJ-PUBLIC-READ | lock marks, write nothing | n/a | same |
| PRJ-FORUM-VOTE | recompute stats from ballots | catch-up; default panel refused | `CompanionRepairTest` |
| PRJ-FORUM-RANK | keys from stored scores | catch-up; scores not invented | same |
| PRJ-FORUM-SEARCH | document from forum post | catch-up; missing post drops doc | same |
| PRJ-POLL-TALLY | aggregate from ballots | catch-up; `closed` kept; no `voted` | same |

Cross-panel: companion rebuilders set `wrong_panel` when the operator panel is not the owning panel. Source rows (memberships, ballots, posts, messages) are not rewritten.

## Redrive (D21)

Identity is `event_id|destination_revision` (pipe, because both halves contain colons). CAS `dead → pending` (attempts=0) or `dead → suppressed` when `DeliveryGate` denies. Refused: missing, leased, suppressed, not-dead. No second `event_id`. Proof: `tests/Feature/Repair/DlqRedriveTest.php`.

## Restore (E-RESTORE)

`RestoreRehearsal` inventories a named disposable connection and refuses the panel connection. It never calls `migrate:down()`. Production cutover remains P12. Proof: `tests/Feature/Repair/RestoreRehearseTest.php`.

## Audit

AUD-REPAIR / AUD-REDRIVE persist allow-listed target keys only (`projection`, `panel_id`, `range_digest`, `checkpoint`, `event_id`, `destination_revision`, `count`, `reason_code`). Bodies, payloads, and secrets are absent. Correlation is the operator action id (`SIG-CORR`).

## Rerun

`vendor/bin/pest tests/Feature/Repair` after changing rebuilders, `DlqRedrive`, restore, or A24 target keys. `composer test:api-snapshot` after public contract/enum/command changes.
