---
id: D20
date: 2026-09-23
status: accepted
item: P05.1
items: [P05.1, P05.2, P05.3, P05.4, P05.5, P06.1, P07.3]
supersedes: []
superseded_by: null
---
# D20 — Commit position per channel

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P05/transition-contract.md`; `findings/P05/ordering-read-contract.md`; `research/P05-source-register.md`. Affirms `decisions/D10.md` and `decisions/D14.md`. Compatibility mode `migration/deprecation` from `findings/P00/compatibility-mode.md`.

## Решение

A channel has one database-owned message position. `message.send` locks the channel row in the outer transaction, then increments `next_message_position` and inserts the message with that position and `revision = 1` in the same transaction. Messages allocated this way are `position_source = commit`. Their position order is the commit order of those allocating transactions for that channel. History display uses `position`. The seek cursor, the private read mark, channel activity, and the P06 recovery checkpoint store different facts.

The private mark stores `last_read_position` and advances only to a greater position of a message in that channel. Unknown, foreign, deleted, and expired targets do not move it. Unread and `readBy` compare commit positions, then apply visibility. They do not compare `last_read_at` with `created_at`.

Rows that already exist are backfilled under the channel lock by `(created_at, id)` and tagged `position_source = backfill`. That order is display order only. The no-false-read claim covers `position_source = commit` after P05.3's reader switch and two-session measurement. It does not cover backfill, and it is not claimed for the live `created_at` sort.

Expected revision stays the D14 precondition for edit, delete, channel update, archive, unarchive, channel delete, membership role, and forum hide/restore. P07.3 maps a failed `If-Match` or failed expected revision to HTTP 412. A domain `conflict` that is not that precondition, including `fingerprint_mismatch`, maps to 409. Lock order, retry SQLSTATEs, and the legal transitions are in `findings/P05/transition-contract.md`.

## Почему

D10 left the commit-compatible mechanism to P05 and kept `(created_at, id)` as the weaker fallback. N10 is that fallback: a later commit can carry an earlier tuple and land on the read side of an id or timestamp watermark. Assigning the position while the channel lock is held until commit closes that window for new messages, because the next locker sees the committed counter (PostgreSQL 16 Read Committed, P05-S02) and a rollback drops the increment with the insert (P05-S01).

A sequence does not. `nextval` is not rolled back (P01-S02 / P05-S04). UUIDv7 does not. RFC 9562 §5.7 stores generation time, not the commit. A session advisory lock does not. It can survive rollback (P05-S01). Switching the panel to Serializable is not required and is not selected; `40001` remains a whole-command retry if it appears.

Last-write-wins stays rejected for the D14 families. RFC 9110 makes a failed `If-Match` a precondition failure and allows 412; this record selects 412 for that one failure and leaves other domain conflicts at 409 so the two results do not share a status.

The channel lock is not free. This record does not set a wait budget or a retry count. P05.3 measures the wait before any performance claim. SQLite's single writer is not that measurement.

## Consequences

P05.2 linearizes membership under the channel lock, including rejoin of the same `(channel_id, user_id)` seat and the last-owner refusal. CH-007 stays `known-red` until that passes. P05.3 adds `position`, `position_source`, and `revision`, switches the history reader, and runs the two-session late-commit proof. N10 stays open until that passes. P05.4 converges reactions and pins by desired state under the same lock order. P05.5 stores the forward mark and stops `readBy` from using `last_read_at`. N04 and CH-008 stay `known-red` until that passes.

P06 must not use `messages.position` or the seek cursor as the recovery checkpoint. P07.3 maps 412 and 409 as above and rejects a foreign seek cursor. P10 may rebuild projections from their sources and must not renumber positions or move a mark. No runtime file changes in P05.1.
