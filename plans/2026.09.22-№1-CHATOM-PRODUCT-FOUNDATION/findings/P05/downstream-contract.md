# P05 downstream transition contract

What P06–P12 may rely on from P05, and what they must not infer.
Row detail stays in `findings/P05/evidence-index.md`.

Change control: a different product meaning needs a decision and a delta row here.

## Must not infer

| Row | False reading | Actual guarantee |
|:--|:--|:--|
| ORDER-NOT-TUPLE | History sort by `created_at` is commit order | After P05.3, display uses `position`. Backfill rows are tuple-ordered only |
| ORDER-NOT-GLOBAL | Message position is global commit time | Position is per-channel commit order for `position_source = commit` |
| SEEK-NOT-MARK | History seek cursor is a read watermark | Cursor is pagination scope; `read.mark` uses `last_read_position` |
| SEEK-NOT-RECOVERY | Seek cursor or message position is P06 checkpoint | Recovery token is P06 scoped snapshot (D10) |
| READ-NOT-TIME | `last_read_at` means the message was read | Coverage uses `last_read_position` vs message `position` |
| READ-NOT-LATEST | Any failed mark advances to latest | Unknown/foreign/deleted targets are rejected without substitution |
| PROJ-NOT-SOURCE | `reaction_summary` or `unread_count` is authoritative | Rebuild from reaction rows or position query (`PROJ-*` rows) |
| RCPT-NOT-AUTHZ | A committed receipt implies current membership | P04 replay rechecks ACL; P05 membership can revoke after commit |
| SQLITE-NOT-PG | SQLite package green is PostgreSQL race proof | CH-303 for P05 is the named `Postgres*RaceTest` files |

## P06 — delivery

May rely on: committed `messages.position` and domain facts emitted only on
real transitions (`TRANS-EVENT`). Delivery intent identity still comes from P04.

Must not infer: `messages.position` or the seek cursor as recovery checkpoint
(`SEEK-NOT-RECOVERY`). A `MessagesRead` event is not durable delivery. N02
remains open.

## P07 — HTTP and client contract

May rely on: `stale_revision` / `invalid_intent` domain outcomes from P05 writers;
private mark monotonicity (N04 green); readBy position semantics (CH-008 green).

Must not infer: HTTP 412 vs 409 mapping (P07.3). Wire payloads for marks and
race outcomes are not frozen here. `If-Match` mapping is decision D14 + P07.3.

## P08 — companions

May rely on: message `revision` CAS on edit and forum hide (`REV-MSG-CAS`);
membership linearization before companion writes that need an active seat.

Must not infer: forum hide gained a new receipt in P05. Reaction/pin rows are
core-owned tables. Moderation visibility rules beyond delete/hide are not
re-proved.

## P10 — operations

May rely on: projection repair rows in `findings/P05/ordering-read-contract.md`
and `PROJ-*` in the evidence index. Repair recomputes summaries, counts, and
activity from sources.

Must not infer: an operational repair command ships in P05. Repair does not
renumber commit positions or move read marks (`PROJ-POSITION`, `READ-WATERMARK`).

## P12 — release

May rely on: this index, downstream bans, additive migrations (P00
`migration/deprecation`), and green REG rows for N04, CH-007, CH-008 in the
ledger.

Must not infer: PostgreSQL races ran because SQLite passed; ledger
`product_commit` equals current HEAD; lock-wait SLO is claimed.

## Event facts

P06 and P07 may treat P05 transition facts (`MessagesRead`, reaction/pin
events, membership events) as committed only when the owning service emitted
after `created`. Replay of idempotent commands does not emit duplicate facts
(P04 + P05).
