# P05 transition and linearization contract

**Item:** P05.1
**Date:** 2026-09-23
**Decision:** `decisions/D20.md`
**Affirms:** D10, D14, D19, F05, F07, F12

This file freezes the legal transition of every mutating family. It does not
change schema or runtime. PostgreSQL is the race proof. SQLite stays the
single-writer profile from `findings/P02/harness-receipt.md`.

The database owner of every row below is the panel write connection
(`PanelTransaction` on `Panel::connectionName()`). Locked reads and conditional
updates use that connection. A replica is not a linearization point.

Authorization for a write is the row state read after the locks below are held.
A check before `BEGIN` is not the snapshot. P03's authorize-then-persist gap
closes by this rule; P05.2 is the membership proof.

## Lock order

One order. A transaction locks only the levels it needs, and those levels in
this order. Rows of one level are locked by ascending unique key.

| Level | Row | Unique key |
|:--|:--|:--|
| 1 | channel | `channels.id` |
| 2 | membership | `(channel_id, user_id)` |
| 3 | message | `messages.id` |
| 4 | child | reaction `(message_id, user_id, emoji)`; pin `(channel_id, message_id)`; forum ballot after its message |

Every mutation except `read.mark` takes the channel row with `SELECT … FOR
UPDATE` in the outer transaction and holds it until commit or full rollback.
`read.mark` locks only that viewer's membership row. It does not take the
channel lock, so a mark and a send cannot deadlock: the mark never waits for
the channel while holding a lock the send needs.

The channel lock is acquired before the D19 receipt savepoint. A lock taken
after a savepoint would disappear on `ROLLBACK TO` (P05-S01). The position
increment and the message insert commit together or roll back together.

Session-level advisory locks are rejected. They survive rollback (P05-S01).
`nextval` is rejected. It is not rolled back and it is not a commit position
(P05-S04).

## Retry classification

Classify by SQLSTATE on PostgreSQL. Then `ROLLBACK` the outer transaction.
Do not issue another statement in the aborted transaction.

| SQLSTATE | Name | Product result | Next attempt |
|:--|:--|:--|:--|
| `40P01` | `deadlock_detected` | none; the transaction is aborted | Retry the whole command. Bounded. The bound is not chosen here. |
| `40001` | `serialization_failure` | none | Same whole-command retry. Panel isolation stays Read Committed, so this is not the ordering mechanism. |
| `55P03` | `lock_not_available` | none | Whole-command retry only after rollback. It is not `replayed`. |
| `25P02` | `in_failed_sql_transaction` | none | Rollback. It is not a business outcome and it is not `replayed`. |
| `23505` | `unique_violation` | D19 path only when the named receipt constraint lost | Any other unique violation propagates. It is not a blind retry. |

Laravel 13.32.0 retries a concurrency error only when `transaction()` is called
with `attempts > 1`. The default is one attempt. Nested transactions do not
retry. The detector matches `40001` and the text `deadlock detected`, and it
does not match `55P03` (P05-S06). The table above is the policy. The framework
default is not.

No lock-wait budget and no retry count are chosen here. P05.3 measures
contention. Inventing a timeout would violate F13.

## Command transitions

Every row below names one source state, one target state, the authorization snapshot, the linearization point, and the lock levels in the order above. The retry rule for every row is the SQLSTATE table. The predicate is the conflict rule. The repeat result is the no-op. The fact column is the event rule.

`created` emits one domain fact and changes the projections named in the row.
`unchanged` and `replayed` emit nothing and do not bump a revision or a
counter. `conflict` / `stale_revision` writes nothing. A missing required
revision is `invalid_intent` and writes nothing (D14).

Revision families compare the revision the caller read. Natural-key families
compare the desired durable state. HTTP mapping is in the ordering contract;
this table is the domain result.

| Command | Source → target | Snapshot under the lock | Linearization | Predicate | Repeat result | Fact | Projection |
|:--|:--|:--|:--|:--|:--|:--|:--|
| `channel.create` | no row → one channel | caller may create; type key is compiled | insert commit | new channel id | same receipt key replays that id | channel fact on `created` | none yet |
| `channel.direct` | absent pair → one canonical channel; existing pair stays | both actors resolved; direct type allowed | unique insert commit | participant set | `unchanged` | fact only on `created` | none |
| `channel.update` | current columns → patched columns, `revision + 1` | caller may update; revision matches | channel row | `revision = expected`; omitted and null stay distinct | same columns: `unchanged`, no bump | fact only when columns change | channel row |
| `channel.archive` / `unarchive` | archived flag → requested flag | caller may archive; revision matches | channel row | `revision = expected` | same flag: `unchanged` | fact only on change | `archived_at` |
| `channel.delete` | live → deleted marker | caller may delete; revision matches | channel row | `revision = expected` | later retry must not delete a different channel | fact once | deletion marker |
| `membership.add` | no active seat → active seat at the named role | caller may add; target actor resolved; channel not blocking | channel, then that membership | active seat with that role | `unchanged` | member fact only when the seat becomes active | `member_count` from active seats |
| `membership.remove` | active seat → `left_at` set | caller may remove; not the last owner | channel, then that membership | seat is active | already left: `unchanged` | fact only on a real leave | `member_count` |
| `membership.role` | role → requested role, `revision + 1` | caller may change role; revision matches; seat active | channel, then that membership | `revision = expected` | same role: `unchanged`, no bump | fact only on change | role column |
| `membership.mute` / `unmute` | mute bound → requested bound | caller may mute; seat active | channel, then that membership | desired bound | same bound: `unchanged` | fact only on change | `muted_until` |
| `message.send` | no message for this receipt → one message at the next position, `revision = 1` | sender may send; channel accepts sends; final document valid | channel row, then insert | D19 receipt key and fingerprint | same key and fingerprint: `replayed`, no second position | message fact and one delivery intent on `created` | `position`; activity `last_message_*`; reaction summary empty |
| `message.edit` | document → next document, `revision + 1` | caller may edit; revision matches | channel, then message | `revision = expected` | same document: `unchanged`, no bump | edit fact once | body, derived text, extension children |
| `message.delete` | live at that scope → deletion marker, `revision + 1` | caller may delete at that scope; revision matches | channel, then message | `revision = expected` | already deleted at that scope: `unchanged` | delete fact once | deletion marker; position kept |
| `read.mark` | mark position → higher target position | viewer may read; target is in this channel | viewer's membership row | target position is greater than the stored mark | equal or older target: `unchanged` | read fact only on advance | private mark; public receipt is a projection of that mark |
| `reaction.add` / `remove` | emoji absent ↔ present | actor may react | channel, message, then reaction key | desired presence | already in that state: `unchanged` | reaction fact only on change | one reaction row and `reaction_summary` |
| `pin.pin` / `unpin` | pin absent ↔ present | actor may pin | channel, message, then pin key | desired pin | already in that state: `unchanged` | pin fact only on change | one pin row |
| `forum.vote` | ballot → `up`, `down`, or `clear` | voter may vote; forum capability enabled | channel, message, then ballot | desired ballot | same ballot: `unchanged`; it does not clear | vote fact only when the ballot changes | ballot and tally |
| `forum.hide` / `restore` | status → hidden or restored, `revision + 1` | moderator or system actor; revision matches | channel, then message | `revision = expected` | already in the requested status: `unchanged`, no second audit row | moderation fact once | status and one audit row on change |

`membership.add` of an active seat at a different role is `invalid_intent`.
The role command is the role change. `membership.add` of a seat with `left_at`
set clears `left_at`, sets the named role, and is `created` (rejoin of the same
row, not a second seat). The live unique key is `(channel_id, user_id)`.

`membership.remove` or `membership.role` that would leave the channel with
zero owners is `invalid_intent` and writes nothing. The owner count is read
under the channel lock.

A seat that is not active rejects `membership.role` and `membership.mute` with
`invalid_intent`. A foreign channel or a target the caller must not learn
about is `unauthorized` and does not describe the foreign row (F12).

`channel.frozen`, read under the channel lock, returns `frozen` for a mutation
the operation contract already refuses when the channel is frozen. This item
does not add frozen rules.

`message.delete` for everyone and delete-for-self stay the scopes from P04.
Delete-for-self is not a per-viewer hide table. Position is not reused and is
not renumbered when a message is deleted.

## Race timelines

Each pair is two PostgreSQL sessions on the P02 harness. The loser waits on
the lock or loses the conditional predicate. SQLite cannot host the pair.

| Race | First commit | Second session | Observable result | Owner |
|:--|:--|:--|:--|:--|
| add / add | Active seat at role R | Same actor and role R | `unchanged`. One seat. `member_count` matches the active roster | P05.2, CH-007 |
| add / remove | Remove sets `left_at` | Add of that actor | Rejoin: `created`, `left_at` null, one row | P05.2, CH-007 |
| remove / rejoin | Remove commits | Add commits | Same unique seat becomes active again. Count follows active seats, not insert count | P05.2, CH-007 |
| role / remove | Remove commits | Role command | Seat is not active: `invalid_intent`, role unchanged | P05.2 |
| role / remove | Role commits | Remove | Seat ends at the new role. One leave fact | P05.2 |
| last owner | Demotion or remove that keeps one owner | A second demotion or remove that would leave zero | Second command: `invalid_intent`, no write | P05.2 |
| send / send | Position N commits | Other client key waits on the channel lock | Position N+1. History order is position. The later commit is not given an earlier position | P05.3, N10 |
| send / send same key | Receipt commits position N | Same key and fingerprint | `replayed`. No position N+1 | P05.3, D19 |
| edit / edit | Revision matches and becomes K+1 | Same expected revision K | `conflict` / `stale_revision`, no write | P05.3, A10, D14 |
| moderate / edit | Either hide or edit commits revision K+1 | The other still sends revision K | Loser: `stale_revision`, no write and no second audit row | P05.3, P08 |
| react / unreact | Desired presence commits | Opposite desired presence | The later commit applies its desired state. Summary matches the rows. A repeat of the current state is `unchanged` | P05.4 |
| pin / unpin | Desired pin commits | Opposite desired pin | Same desired-state rule as reactions | P05.4 |
| old device / new device | Mark advances to position P | Older target | Stored mark stays P. No second read fact | P05.5, N04, A10 |

## Obligation map

N04, N10, CH-007, and CH-008 stay `confirmed-static` or `known-red` until the
owner item's PostgreSQL proof passes. This document does not promote them.

| Obligation | Stays open until | Contract row |
|:--|:--|:--|
| CH-007 | P05.2 concurrent add/remove/rejoin leaves `member_count` equal to the active roster | membership rows; REG-CH-007 |
| CH-008 | P05.5 `readBy` uses the mark identity, not `last_read_at` against `created_at` | `read.mark`; REG-CH-008 |
| A10 | P05.3 revision CAS and P05.5 forward mark | edit/edit and old/new device |
| N04 | P05.5 reverse marks, foreign channel, unknown id, deleted target, repeat emits no fact | `read.mark` |
| N10 | P05.3 two sessions: the later commit has the greater position, and the mark does not cover it | send/send |

## Support and compatibility

Mode is `migration/deprecation` (`findings/P00/compatibility-mode.md`). P05.2
through P05.5 add columns and change writers in forward migrations. This item
does not ship those migrations. Readers that still sort by `created_at` are
unchanged until P05.3 switches them. Until that switch, the no-false-read
claim is not in force on the live history query.

Package constraint `illuminate/* ^11|^12|^13` is unchanged. The verified lock
SQL is the installed 13.32.0 PostgreSQL grammar. Illuminate 11's compiled lock
SQL is `[UNVERIFIED]`.
