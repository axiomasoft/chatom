# P01.4 ordering, read position and recovery

History display, the seek cursor, a viewer's private read position, and the recovery
checkpoint are different facts. This item names what each one means. It does not choose
a sequence, a lock, or an index. P05 measures contention and chooses the mechanism.

Evidence: `RAG:—` Q-P01-016, Q-P01-017, Q-P01-018, Q-P01-019; `foundation.md` F07, UX02;
`evidence/code-findings.md` N04 and N10; `decisions.md` D10; `findings/P01/operation-contract.md`
`read.mark`. Version-checked external limits, not algorithms: `RAG:✅` P01-S01 PostgreSQL 16
isolation and P01-S02 sequence functions, both checked 2026-09-23. S12 Laravel cursor
pagination and S13 UUIDv7 are `D` comparisons from `research/sources.md`. S14 Matrix sync
is a comparison only and is not adopted. S02's PostgreSQL `current` page is not cited:
P01-S01 is the version that matches CI.

## Positions

These rows are not equivalent. This item offers no proof that one field can stand in for
another, so no artifact may store one value and call it display order, read position, and
recovery at once.

| Position | Owner of the fact | Scope | Monotonicity | Invalid, deleted, or expired | Does not guarantee |
|:--|:--|:--|:--|:--|:--|
| History display order | The channel history query for one Panel, one channel, one sort, and one filter generation | Messages a viewer may see in that history | Stable for one page under the chosen key. Not a commit order | A hidden or deleted message leaves the visible page. It does not renumber the others into a new history | Commit order, read coverage, or a complete log of missed events |
| History seek cursor | The same history query | The next page of that same scope, sort, and filter | Opaque. The client echoes it. It is not compared as a number | A cursor from another channel, panel, sort, or filter is rejected. Deletion of the boundary row must not be reported as the end of history and must not restart at the newest page. How the key survives that deletion is P05/P07 | Lossless sync, read coverage, or recovery of edits and membership |
| Private read position | One viewer, one channel, on that Panel's storage | Only messages that viewer's mark covers | Forward only. A repeat and an older device do not move it backward and do not emit a read fact | Unknown, foreign, deleted, or expired target is `rejected`. It does not become the latest message | That every message with a smaller id or an earlier timestamp was read |
| Recovery checkpoint | The recovery operation for one viewer and one scope | The snapshot that replaces that viewer's local projection of the scope | A newer successful snapshot supersedes an older one for that scope. It is not a history cursor | A stale or foreign checkpoint is discarded. It does not merge into another channel | An incremental change feed. The minimal core does not require one |

`last_read_at` is the time the mark was confirmed. It is not a position in history.
A public read receipt is a projection of an advanced mark for members who may see that
channel. It is not the private watermark, and it is not a delivery receipt. `message.read`
may be lost in transit; the stored mark is what recovery restores. `message.delivered`
stays reserved and is not emitted.

Channel activity and ranking are a separate order. `last_message_at` and a mutable score
may change between pages. That feed is either live, with duplicate suppression and refresh,
or frozen to a snapshot epoch. It is not conversation history, and it is not promised to
stay still while the score changes.

## Required semantics and the weaker fallback

Required now, without a mechanism:

- The four positions stay separate.
- The private mark moves only forward, only for that viewer, only in that channel.
- An unknown or foreign target fails. It does not mean "read everything".
- Recovery is a scoped snapshot reconciliation. "Messages after this id" is not recovery.
- Ranking is not history.

Not claimed. Strict no-false-read under late commits needs a commit-compatible per-channel
order, or an equivalent proof. Lossless recovery from the seek cursor is not claimed.
P05.1 and P05.3 measure contention before either claim can be made. Timestamps, sequence
allocation, and UUIDv7 are generation or allocation facts. P01-S01 and P01-S02 say they
are not a commit position.

Accepted weaker fallback until that proof. History may be ordered by a stable tuple such
as `(created_at, id)`. A transaction that commits later can still carry an earlier tuple
than a message the viewer has already rendered or marked. The late message appears in
history at its tuple place. It stays unread until a later mark covers it under the forward
rule. The tuple does not prove the late message was read. UX02 must show that
reconciliation. Calling the tuple a lossless sync cursor is forbidden.

Current history already sorts `created_at DESC`, then the key (`docs/concepts/channels-and-messages.md`).
That observation is the fallback, not the missing proof.

## What the current code does not satisfy

N04 and N10 stay `confirmed-static`. This item does not patch them.

`ReadReceiptService::markRead` treats any id change as an advance and writes the target
even when it is older. `readBy` treats `last_read_at >= created_at` as coverage. The
read controller can turn an unknown `up_to` into the latest message (N04). The client
`applyMessageRead` replaces `last_read_message_id` and clears unread without a forward
check. `docs/reference/data-model.md` says a mark is a monotonic id predicate. That
sentence is not evidence that the predicate is safe. Unread defined as "id after the
cursor" has the same limit as N10: a late commit with a smaller tuple can sit on the
read side of the mark.

`read.mark` in `operation-contract.md` already returns `unchanged` when the mark does not
advance. This file is that watermark rule.

## Timelines

| Case | What happens | Observable client result | Proof owner |
|:--|:--|:--|:--|
| Concurrent late commit | Message B is rendered. Message A then commits with an earlier tuple | A appears in history at the tuple place. A's unread state follows the mark rule, not "already on screen, so read". No false-read claim | P05.1 / P05.3, N10 |
| Two devices, monotonic read | Device 1 marks message 40. Device 2 then sends a mark for message 10 | The stored mark stays at 40. No second read fact. Device 2 converges to 40 from the next snapshot or from its own rejected mark | P05.5, N04 |
| Deleted target | The client marks a message that was deleted, or names an id from another channel | `rejected`. The mark does not move to the latest message. No read fact | P05.5, N04 |
| Stale seek cursor | The same channel, sort, and filter, after the boundary row was deleted | The following page still continues. The client does not treat the failure as an empty history | P05.3 / P07.3 |
| Foreign cursor | A cursor minted for another channel, panel, sort, or filter | Rejected. No rows from the other scope | P07.3 |

## UX02 — disconnect, retry, recovery

UX02 is a chat send with retry, two devices, and reconnect.

| Step | Trace |
|:--|:--|
| Disconnect during send | The sender keeps the client key from D08. Reconnect retries that key. One message exists if the first attempt committed. The history tuple is not the retry identity |
| Two devices | Device 1's newer mark wins. Device 2's older mark does not rewind it. Each device learns the stored mark from a snapshot if the read event was missed |
| Reconnect | The client loads a scoped snapshot. It does not resume from the history seek cursor and call that sync. A late commit discovered only in the snapshot is shown and is not marked read by the old watermark |

## Downstream obligations

| ID | Owner | Falsifiable evidence |
|:--|:--|:--|
| `OB-P01.4-LATE-COMMIT` | P05.1, P05.3 | Two PostgreSQL sessions. The later commit has the earlier tuple. History shows it. The read mark does not treat it as read unless a later mark covers it. Contention is measured before any no-false-read claim |
| `OB-P01.4-READ-MONOTONIC` | P05.5 | Reverse marks from two devices; foreign channel; unknown id; deleted boundary; repeat emits no fact; `readBy` does not use `created_at`. N04 stays open until this passes |
| `OB-P01.4-SEEK-NOT-SYNC` | P07.3 | A seek cursor from another scope is rejected. A deleted boundary does not end the history. The cursor is not accepted as a recovery checkpoint |

## Not chosen

No sequence, lock order, index, cursor encoding, or page size. No retention duration.
No claim that the current id comparison is commit order.
