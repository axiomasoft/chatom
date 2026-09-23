# P05 ordering, read, and projection contract

**Item:** P05.1
**Date:** 2026-09-23
**Decision:** `decisions/D20.md`
**Affirms:** D10, D14, F07, F08, F13

History display order, the history seek cursor, a viewer's private read
position, and the recovery checkpoint stay four positions (D10). Channel
activity is a fifth, mutable order. This file chooses the mechanism for the
history position and states what each other position stores.

## Positions

| Position | Stored fact | Order key | Monotonicity | Invalid target | Does not mean |
|:--|:--|:--|:--|:--|:--|
| History display | `messages.position` in one channel | `position` ascending. A latest-first page walks that key backward | Commit-assigned positions increase with the committing send | A hidden or deleted message leaves the visible page and keeps its position | `created_at`, id, or UUIDv7 |
| History seek cursor | opaque cursor for one panel, channel, sort, filter generation | the boundary `position` plus message id | client echoes it | another channel, panel, sort, or filter is rejected | a read mark, a sync cursor, or a recovery checkpoint |
| Private read mark | one viewer, one channel | `last_read_position` | forward only | unknown, foreign, deleted, or expired target is `rejected` and does not become the latest message | `last_read_at`, and not "every smaller id was read" |
| Channel activity | `last_message_id`, `last_message_at` | mutable | may change between pages | a deleted latest message is rebuilt from the greatest remaining position | conversation history |
| Recovery checkpoint | P06 scoped snapshot token | snapshot generation for one viewer and one scope | a newer successful snapshot replaces the older one for that scope | a foreign checkpoint is discarded | `messages.position` |

`last_read_at` is the time the mark was confirmed. `last_read_message_id` is
the target identity. Neither is the coverage predicate.

## Allocation

On `message.send`, after the channel `FOR UPDATE` and after the receipt insert
has been accepted:

```text
next_message_position = next_message_position + 1
insert message (position = that value, revision = 1, position_source = commit)
```

`channels.next_message_position` is the last assigned position. Zero means none.
The unique key is `(channel_id, position)`.

Under Read Committed, the next transaction to lock that channel row sees the
committed counter (P05-S02). A rollback removes both the increment and the
insert, so the next commit reuses that value. Among messages with
`position_source = commit`, a later commit has a greater position. That is the
per-channel commit order of those allocating transactions. It is not a global
database commit order.

A replay of the same receipt does not allocate a position (D19).

`created_at`, the message id, and UUIDv7 stay on the row as identity and
metadata. History sort does not use them after the P05.3 reader switch.

## Backfill

Existing rows have no position (P05-S10). The migration, under the channel
lock, assigns `position` by `(created_at, id)` within the channel and sets
`position_source = backfill`. It then sets `next_message_position` to the
greatest assigned position. New sends after that commit receive
`position_source = commit`.

Backfill is a deterministic display order. It is not a recovered commit order.
The no-false-read claim does not apply to `position_source = backfill`.

The live history query still sorts `created_at` then id. That query is the
weaker fallback until P05.3 reads `position`. D20 does not describe the current
query as already commit-ordered.

## Late commit

| Case | What happens | What the viewer observes |
|:--|:--|:--|
| Two sends, second commits later | The waiter allocates the next commit position | The later message sorts after the earlier commit. It is unread unless a later mark covers that position |
| Backfill row | Ordered by the tuple, tagged `backfill` | It may sit at a position that does not match historical commit order. Covering it with a mark is not a no-false-read proof |
| Optimistic uncommitted send | No position until the receipt commits | A local pending row is not a read mark and is not history |
| Rollback after increment | Counter and insert disappear together | The next successful send can receive that position. No other session observed it |

`OB-P01.4-LATE-COMMIT` is satisfied for `position_source = commit` only after
P05.3 runs the two-session harness and the history reader uses `position`.
The performance of the channel lock is not claimed. P05.3 records the wait.

## Private mark

`read.mark` locks the viewer's membership row and no channel row.

| Target | Result |
|:--|:--|
| Position greater than `last_read_position`, message visible to this viewer in this channel | `created`. Store that position and that message id. Set `last_read_at` to the confirmation time. Emit one read fact |
| Equal or lower position | `unchanged`. No fact |
| Unknown id, other channel, deleted, or expired | `rejected`. The stored mark stays. The latest message is not substituted |
| Repeat of the current mark | `unchanged`. No fact |

Coverage for unread is: `position_source = commit` and `position` greater than
the mark, then the visibility filter (silent, own, hidden, deleted). A
backfill row is not counted as unread by this comparison. `unread_count`, when
maintained, is a projection of that query. It is not the mark. `readBy` uses
the same position comparison. It does not compare `last_read_at` with
`created_at`.

A public read receipt is the mark projected to members who may see the channel.
It is not the private watermark and it is not a delivery receipt. A lost
`message.read` event does not move the stored mark backward. Recovery restores
the stored mark.

## Seek cursor

The cursor carries panel, channel, sort, filter generation, boundary position,
and message id. The next page continues at that position. Deletion of the
boundary row does not make the page empty and does not restart at the newest
page, because the position is in the cursor. P07.3 rejects a cursor from
another scope. The cursor is not accepted as `read.mark` input and not as a
recovery checkpoint (`OB-P01.4-SEEK-NOT-SYNC`).

## Activity

`last_message_id` and `last_message_at` are updated in the send transaction
from the committed message, and rebuilt when that message is deleted from the
greatest remaining position. Channel lists may use this pair. They may change
between pages. That feed is live, with duplicate suppression, or it is frozen
to a snapshot epoch. It is not history.

## Recovery

The minimal recovery contract remains a scoped snapshot (D10, F08). The
snapshot token is not `messages.position` and not the seek cursor. P06 owns
retention, fan-out, and any later change feed. An incremental log is not
required here. "Messages after this id" is not recovery.

## Revisions

`messages.revision` starts at 1 on insert. `memberships.revision` and
`channels.revision` start at 1 on insert. An intent-changing update runs:

```text
UPDATE … SET revision = revision + 1, …
 WHERE id = :id AND revision = :expected
```

Zero affected rows with the row still present and a different revision is
`conflict` / `stale_revision`. The row already matching the desired state at
the expected revision is `unchanged` and does not bump. Absent and deleted
stay the disclosure rules in the transition contract.

HTTP `If-Match` and this expected revision are one precondition (D14). P07.3
maps a failed precondition to `412`. A domain `conflict` that is not that
precondition, including `fingerprint_mismatch`, maps to `409`. `invalid_intent`
(last owner, inactive seat, add-with-a-different-role) is a business refusal,
not 409. This item does not add routes.

## Projections

| Projection | Source of truth | Writer | Transaction | Freshness | Dedup | P10 repair |
|:--|:--|:--|:--|:--|:--|:--|
| `messages.position` | channel counter allocation | `message.send` | same as the insert | committed with the message | `(channel_id, position)` | must not renumber and must not relabel `backfill` as `commit` |
| `messages.revision` | the message row | insert and winning CAS update | same as that mutation | committed | the CAS predicate | must not bump a revision to hide a conflict |
| Unread | commit positions greater than the mark, after visibility | query, or `unread_count` if maintained | mark or send transaction when a counter is written | committed | the mark is the only watermark | recompute from positions and the mark; do not write the mark |
| `reaction_summary` | reaction rows | reaction transition | same transaction | committed | reaction natural key | rebuild from rows |
| `member_count` | membership rows with `left_at` null | membership transition | same transaction | committed | one seat | rebuild from active seats |
| `last_message_id`, `last_message_at` | greatest remaining position | send or delete | same transaction | committed, then mutable | not a history key | rebuild from max position |
| Public read receipt | the viewer's mark | `read.mark` | same transaction | committed | one mark per viewer per channel | rebuild from the mark row |
| Recovery snapshot | P06 | P06 | P06 | P06 | one scope | P10 does not treat the snapshot as history |

Repair may rebuild a projection from its source. It does not allocate commit
positions and it does not move a read mark.
