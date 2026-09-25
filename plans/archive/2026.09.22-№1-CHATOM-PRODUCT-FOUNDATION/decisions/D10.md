---
id: D10
date: 2026-09-23
status: accepted
item: P01.4
items: [P01.4, P01.6, P05.1, P05.3, P05.5]
supersedes: []
superseded_by: null
---
# D10 — Separate history, read, and recovery positions

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-016, Q-P01-017, Q-P01-018, Q-P01-019; `foundation.md` F07, UX02; `findings/P01/ordering-read-recovery.md`. RAG:✅ P01-S01 PostgreSQL 16 isolation and P01-S02 sequences, checked 2026-09-23: a snapshot and `nextval` are not a commit position. S12 and S13 are comparisons. S14 is not adopted.

## Решение

History display order, the history seek cursor, a viewer's private read position, and the recovery checkpoint are four different positions. A channel activity or ranking feed is not conversation history. The private mark advances only forward, only for that viewer, and only in that channel. An unknown, foreign, deleted, or expired target does not move the mark and does not mean the latest message. The seek cursor continues one page of one scope. It is not a read watermark and it is not a sync cursor. Recovery is a scoped snapshot. An incremental change log is not required for the minimal core. Strict no-false-read under late commits is not claimed. It needs a commit-compatible per-channel order, or an equivalent proof, which P05 must measure. Until that proof, a stable tuple may order history, and a late commit may appear behind messages the viewer has already seen. That tuple does not mark the late message read. Timestamps, sequence allocation, and UUIDv7 are not commit order.

## Почему

One field cannot be all three positions: F07 separates them, and this item has no equivalence proof. N04 shows the current mark moving backward and an unknown target becoming the latest message. N10 shows a later commit with an earlier tuple landing on the read side of an id watermark. Accepting `(created_at, id)` silently would turn that into a false read. The tuple stays available only as the scored weaker fallback. P01-S01 and P01-S02 block treating a snapshot or a sequence value as commit order. This record affirms the pre-v2 D10 default. P05.1 and P05.3 choose the mechanism with contention evidence. P05.5 proves the monotonic mark. N04 and N10 stay `confirmed-static`.

## Consequences

P05 must not implement display, read, and recovery as one column. P05.5 must reject an unknown or foreign target instead of marking the latest message, and an older device must not rewind the mark. P07.3 must reject a seek cursor from another scope and must not document it as lossless sync. P01.6 treats a single cursor used as history, read, and recovery as drift against this record. No sequence or lock is chosen here.
