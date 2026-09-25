# P05 evidence index

Row-addressable index of P05.1–P05.5. Owners are linked. Logs are not copied.
A later phase may rely only on the status in this file.

Environment for the SQLite rows in this session is the package Pest suite on
commit `dc3fc722512e91771f2f7c81699e4089eb16f29a` (worktree HEAD at index time).
The independent execution audit [A04](../execution-audits/A04.md) fixed all eight findings
and reran the full SQLite suite on the resulting worktree. All nine PostgreSQL
race files were rerun on an isolated PostgreSQL 16 test database after their
fixtures and actor gates were repaired (19 tests, 124 assertions).
PostgreSQL race rows stay owned by the named `tests/Feature/Evidence/Postgres*`
proofs. The regression ledger `product_commit` in
`tests/Regression/known-failures.json` is still
`06daef90713236b67ef60731bfb73954d2353f62`. This index does not move that pin.

## Transition canon

| Row | Status | Owner | May rely on | Must not infer |
|:--|:--|:--|:--|:--|
| TRANS-LOCK-CHANNEL | green | `findings/P05/transition-contract.md` | Every mutation except `read.mark` holds the channel `FOR UPDATE` until commit | `read.mark` waits on the channel lock |
| TRANS-LOCK-READ | green | `findings/P05/read-state.md` | `read.mark` locks only the viewer's membership row | A read mark serializes sends |
| TRANS-OUTCOME | green | `findings/P05/transition-contract.md` | Legal transitions are `created`, `unchanged`, `rejected`, `stale_revision`, `invalid_intent` as named per family | `wasRecentlyCreated` or HTTP timing is the protocol |
| TRANS-EVENT | green | `findings/P05/transition-contract.md` | Domain facts fire only on `created` (or the family's real write) | A no-op or losing race emits a fact |
| TRANS-DIRECT | green | `tests/Feature/Evidence/PostgresDirectChannelRaceTest.php` | Two creators blocked after absent-row reads converge on one direct channel | Sequential calls prove unique-key conflict recovery |

## Positions and ordering

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| ORDER-D20 | green | `decisions/D20-commit-position.md` | — | One `next_message_position` per channel; commit sends get `position_source = commit` | `created_at`, id, or UUIDv7 is history order after P05.3 |
| ORDER-HISTORY | green | `findings/P05/message-order-revisions.md` | SQLite + pgsql N10 | History reads `position` descending | Tuple sort is the no-false-read claim |
| ORDER-BACKFILL | green | `findings/P05/ordering-read-contract.md` | migration | Backfill rows use `(created_at, id)` and `position_source = backfill` | Backfill order is commit order |
| ORDER-SEEK | green | `findings/P05/ordering-read-contract.md` | — | Seek cursor stores boundary position + id; not a read mark or recovery token | Cursor substitutes for `read.mark` |
| ORDER-ACTIVITY | green | `findings/P05/ordering-read-contract.md` | — | `last_message_id` / `last_message_at` are mutable activity | Activity order is history |
| ORDER-N10 | green | `tests/Feature/Evidence/PostgresMessageOrderRaceTest.php` | pgsql (A04 rerun) | Concurrent sends commit in position order | SQLite single-writer is N10 |

## Revisions

| Row | Status | Owner | May rely on | Must not infer |
|:--|:--|:--|:--|:--|
| REV-D14 | green | `decisions/D14-expected-revision.md` | Expected revision precondition on edit, delete, channel, role, forum hide/restore | Failed fingerprint is 412; P07.3 maps statuses |
| REV-MSG-CAS | green | `findings/P05/message-order-revisions.md` | `UPDATE … WHERE revision = :expected` on messages | Unconditional save on contested rows |
| REV-MEM-CAS | green | `findings/P05/membership-transitions.md` | `members.revision` on role change | Role change without expected revision |
| REV-A10 | green | `tests/Feature/Evidence/PostgresMessageRevisionRaceTest.php` | pgsql (A04 rerun) | edit/edit stale revision | SQLite is A10 race proof |

## Membership

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| MEM-LINEAR | green | `findings/P05/membership-transitions.md` | SQLite + pgsql | Channel lock → membership row; post-lock policy | Receipt authorizes membership |
| MEM-COUNT | green | `findings/P05/membership-transitions.md` | pgsql CH-007 | `member_count` equals active roster after races | Insert count without `left_at` filter |
| MEM-REJOIN | green | `tests/Feature/Evidence/PostgresMembershipTransitionRaceTest.php` | pgsql | Same `(channel_id, user_id)` seat rejoins with `left_at` null | A second row on rejoin |
| MEM-LAST-OWNER | green | `findings/P05/membership-transitions.md` | SQLite | Second remove/demote with zero owners: `invalid_intent` | Silent success with zero owners |

## Reactions and pins

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| REACT-LOCK | green | `findings/P05/reaction-pin-transitions.md` | — | channel → member → message → reaction key | Summary is authoritative |
| REACT-SUMMARY | green | `findings/P05/reaction-pin-transitions.md` | SQLite + pgsql | `reaction_summary` recomputed in the write transaction | Orphan summary without rows |
| PIN-LOCK | green | `findings/P05/reaction-pin-transitions.md` | — | Same lock stack as reactions; channel+message pin identity | Pin crosses channel/message |
| REACT-RACE | green | `tests/Feature/Evidence/PostgresReactionPinRaceTest.php` | pgsql | One terminal row set per key under contention | SQLite is PostgreSQL race |

## Read state

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| READ-WATERMARK | green | `findings/P05/read-state.md` | SQLite + pgsql | `last_read_position` advances only when candidate position is greater | `last_read_at` is the coverage predicate |
| READ-UNKNOWN | green | `tests/Regression/ReadStateReproducerTest.php` | any | Unknown `up_to` does not become latest (N04) | 404 discloses foreign targets |
| READ-READBY | green | `findings/P05/read-state.md` | any | `readBy` compares member watermark to message position (CH-008) | `last_read_at >= created_at` |
| READ-UNREAD | green | `packages/core/src/Repositories/Messages/EloquentMessageRepository.php` | SQLite | Unread counts commit positions after the mark with visibility filters | Cached `unread_count` without recompute |
| READ-RACE | green | `tests/Feature/Evidence/PostgresReadWatermarkRaceTest.php` | pgsql | Watermark never decreases under declared schedules | SQLite is read race proof |
| READ-N04 | green | `tests/Regression/ReadStateReproducerTest.php` | any | Reverse mark and unknown id outcomes | Marking older id rewinds position |

## Projections

| Row | Status | Owner | P10 repair |
|:--|:--|:--|:--|
| PROJ-POSITION | green | `findings/P05/ordering-read-contract.md` | Rebuild from channel counter rules; never renumber commit rows |
| PROJ-REVISION | green | `findings/P05/ordering-read-contract.md` | Do not bump revision to hide conflict |
| PROJ-MEMBER-COUNT | green | `findings/P05/membership-transitions.md` | Count active seats (`left_at` null) |
| PROJ-REACTION-SUMMARY | green | `findings/P05/reaction-pin-transitions.md` | Group reaction rows by emoji |
| PROJ-UNREAD-COUNT | green | `findings/P05/read-state.md` | Recompute from positions + mark; do not write the mark |
| PROJ-ACTIVITY | green | `findings/P05/ordering-read-contract.md` | Max remaining position after delete |
| PROJ-PUBLIC-READ | green | `findings/P05/read-state.md` | Project from private mark; not a second watermark |

## Obligations

| Row | Obligation | Status | Environment | Owner | Must not infer |
|:--|:--|:--|:--|:--|:--|
| CH-007 | REG-CH-007 | green | pgsql | P05.2 `PostgresMembershipTransitionRaceTest` | SQLite roster proof |
| CH-008 | REG-CH-008 | green | any | P05.5 `ReadStateReproducerTest` | Timestamp readBy |
| A10 | coverage A10 | green | pgsql + any | P05.3 revision race + P05.5 forward mark, A04 rerun | Edit without CAS |
| N04 | REG-N04 | green | any | P05.5 | Latest substituted on bad id |
| N10 | coverage N10 | green | pgsql | P05.3 `PostgresMessageOrderRaceTest`, A04 rerun | Tuple order after commit switch |
| CH-303 | harness | green for named P05 races | pgsql | P02 harness + nine `Postgres*` race files, A04 rerun | SQLite pass is pgsql proof |

## Decisions

| Decision | Agreement |
|:--|:--|
| D10 | Four position concepts separated; recovery snapshot ≠ history position (`ORDER-SEEK`, downstream) |
| D14 | Revision CAS and 412 vs 409 split deferred to P07.3 mapping (`REV-D14`) |
| D20 | Commit position, read watermark, lock order (`ORDER-D20`, `READ-WATERMARK`, `TRANS-LOCK-*`) |
| P00 compatibility | Additive columns: `members.revision`, message `position`/`revision`, `members.last_read_position`. Mode `migration/deprecation` |

## P05.1–P05.5 deliverables

| Item | Status | Primary evidence |
|:--|:--|:--|
| P05.1 | green | `transition-contract.md`, `ordering-read-contract.md`, D20 |
| P05.2 | green | `membership-transitions.md`, CH-007 |
| P05.3 | green | `message-order-revisions.md`, N10, A10, A04 |
| P05.4 | green | `reaction-pin-transitions.md` |
| P05.5 | green | `read-state.md`, N04, CH-008 |

## Freshness

Re-run the named test file after a change to that row's code. Re-run the
PostgreSQL race file before claiming CH-303 for that family. Do not treat the
ledger `product_commit` as this worktree's HEAD.

## Not hidden

N02 stays known-red (P06). HTTP 412/409 mapping stays P07.3. Lock-wait budget
is unmeasured. Illuminate 11 lock SQL is `[UNVERIFIED]`. No red P05 acceptance
row is recorded here as a limitation.
