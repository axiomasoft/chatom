# P10.2 performance evidence

D25: no number here is an invented millisecond SLO. Query-count ceilings use the archived relative formula **ceil(median × 1.5)** on a repeated series of the same integer count. SQLite is never PostgreSQL plan or contention proof.

## Environment pin

| Field | SQLite profile (default Pest) | PostgreSQL profile (disposable) |
|:--|:--|:--|
| Base commit | `bf1710d70ec221d29238fe91e82c3dfeea0ca37a` + this item's working tree | same |
| PHP | 8.4.1 | 8.4.1 |
| Laravel | 13.33.0 (testbench) | 13.33.0 |
| Driver | sqlite `:memory:` | postgres:16 `chatom_test` on `127.0.0.1:15432` |
| Package profile | `chatom-full-testbench` (core + forum + poll + search + delivery providers) | same |
| ID strategy | `chatom.ids.default` = uuid7 | same |
| Dataset | `DS-CI-CORE` | `DS-CI-CORE` |
| Warm-up | first capture discarded only where a series is taken (n=5 channel-list) | same |
| Sample window | n=5 identical query counts for QRY-CHANNEL-LIST; n=1 structural counts for other QRY-* | EXPLAIN once per owner after seed |
| Topology | single PHP process | two independent PostgreSQL backends for contention |

`DS-CI-CORE` is a CI-scale named shape (40 list channels, 120 hot messages, 80 roster members, 40 forum topics). It is not a 10M-row stand and not a production SLO.

## Query-count series and ceilings

Measured integer counts are stable across the five channel-list repeats (no jitter). Formula ceiling = ceil(median × 1.5).

| ID | Median count | Formula ceiling | Frozen bound in tests | Notes |
|:--|--:|--:|--:|:--|
| QRY-CHANNEL-LIST | 1 | 2 | ≤ 2 | exists, not pluck; count unchanged when memberships grow +20 |
| QRY-HISTORY-FIRST | ≤ 3 | 5 | ≤ 3 | independent of channel depth at fixed page size |
| QRY-HISTORY-DEEP | ≤ 2× first | 5 | ≤ 2× first | keyset cursor, not OFFSET |
| QRY-UNREAD | 1 | 2 | = 1 | one join; 4 vs 12 channels still 1 statement |
| QRY-MEMBERSHIP | 1 | 2 | ≤ 2 | page of 20 from roster of 80 |
| QRY-EXT-VIEWER | ≤ 6 | 9 | flat 2-vs-8 messages, ≤ 6 | A15; Resources still do no I/O |
| QRY-REACTION | 1 | 2 | = 1 | batched `whereIn` |
| QRY-PIN | ≤ 3 | 5 | ≤ 3 | pins + eager messages |
| QRY-FORUM-FEED | ≤ 3 | 5 | ≤ 3 | `hot_rank_key` |
| QRY-FORUM-SEARCH | ≤ 3 | 5 | ≤ 3 | portable recent sort |
| QRY-POLL-VIEWER | 1 | 2 | = 1 | one join for page instances |
| QRY-OUTBOX-DUE | 1 | 2 | = 1 | due-row read |
| QRY-ID-STRATEGY | same as history/list | same | suite uuid7 | ulid/bigint: P09 cells, not a second time series |
| QRY-JSON-FILTER | n/a | n/a | absence | no containment filter on query owners |

No wall-clock millisecond budget is published. LOAD-01/02/05/12 remain without an ms cap until a named latency series exists on a pinned topology.

## PostgreSQL plans (DS-CI-CORE)

Recorded 2026-09-25 on postgres:16, `EXPLAIN (ANALYZE false, BUFFERS, FORMAT JSON)`:

| ID | Node types |
|:--|:--|
| QRY-CHANNEL-LIST | Limit, Sort, Nested Loop, Index Scan, Seq Scan |
| QRY-HISTORY-FIRST | Limit, Incremental Sort, Index Scan |
| QRY-UNREAD | Aggregate, Nested Loop, Index Scan, Index Scan |
| QRY-MEMBERSHIP | Limit, Sort or Index-backed ordered scan after `chatom_members_roster_idx` |

Seq Scan on channels at 40 rows is planner choice at this cardinality, not a missing membership index. The EXISTS side is Index Scan on `(user_id, left_at)`. Tests assert each owner plan contains an Index* node.

## Contention (independent sessions)

Requires `DB_CONNECTION=pgsql` and committed rows (`DatabaseMigrations` in `PostgresContentionTest`). SQLite skipped.

| Scenario | Session A | Session B | Recorded |
|:--|:--|:--|:--|
| OPS-SEND channel lock | `SELECT … FROM chatom_channels WHERE id = ? FOR UPDATE` | same, `lock_timeout = 200ms` | B fails with lock timeout (wait/block) |
| QRY-HISTORY under that lock | holds channel row | `SELECT` history by `channel_id` ordered by position | B does not wait — history is not the channel lock |
| QRY-OUTBOX-DUE | `FOR UPDATE SKIP LOCKED` on all due rows | same | B does not wait; claim set empty (skip, not block) |

Page-boundary duplicate/skip under insert remains E-CORRECTNESS (P04/P05). This item records the lock behaviour, not a new order invariant.

## LOAD/LG formula application

Adopted/amended rows whose **subject is query count** (LOAD-08, LG-08, CH-107) now have a baseline and a formula ceiling. Adopted rows whose **subject is millisecond tail** (LOAD-01, LOAD-02, LOAD-05, archived 10 ms / 100 ms / 1%) stay without an absolute cap. LOAD-15/16/17 partitioning and L2 promotion stay deferred. LOAD-14 partial `deleted_at` index stays deferred (history already hits `(channel_id, position)`).

## Harness

- `tests/Performance/` (phpunit suite `Performance`, `composer test:performance`)
- `tests/Feature/MembershipQueryShapeTest.php` (sqlite CH-107 / unread N+1 negative)
- `tests/Support/Performance/{QueryProbe,QueryBudget,EnvironmentManifest}.php`
- `tests/Fixtures/Performance/PerformanceDataset.php`

N+1 negative controls: channel-list count does not grow with memberships; unread count stays 1 as memberships grow; viewer projection count does not grow with page size at fixed kinds.
