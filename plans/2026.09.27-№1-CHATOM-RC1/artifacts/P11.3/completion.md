# P11.3 — Completion notes

Query-plan regression tests. Executor: anthropic/claude-sonnet-5-5/high, session `5f886fa1-1bb8-4501-afe6-6561126ec93e`, 2026-10-06.

## Checks

| Check | Result |
|:--|:--|
| V1 PostgreSQL 17 `tests/Performance` | exit 0 — 38 passed, 11 skipped (MySQL-only); 17 rows of the catalog served, negative control fires |
| V2 MySQL 8.4 `tests/Performance/QueryPlan` | see the final report (run via `scripts/db-test-env.sh`) |
| V3 SQLite `tests/Performance` | exit 0 — 21 passed, 28 skipped (PG/MySQL cases, reasons from `TestDatabaseGuard`); the parity tests ran |
| V4 | `PostgresPlanTest.php` removed; Pint, PHPStan clean |

## What was built

- `tests/Support/Performance/PlanAssert.php` — `pgUsable` and `mysqlChoice`, recursive plan walk, complete plan in the failure message.
- `tests/Performance/QueryPlan/catalog.php` (+ `PlanCatalog.php`) — 17 entries: the 13 rows of "Query to index" (one entry per index) and QRY-UNREAD. Every probe is the real owner call captured by `QueryProbe`
  (outbox claim, relay retries and attachment sweep run inside a transaction that is rolled back). Physical names come from `StorageSettings`/the forum models and `SchemaNames::identifier`.
- `PostgresIndexUsabilityTest`, `MysqlIndexChoiceTest`, `QueryIndexParityTest` (docs ⇄ catalog, both directions; pending/skip rules), `NegativeControlTest` (drops `chatom_messages_channel_position_unique` in a transaction and expects `Expected order access via …`).
- `tests/Performance/PostgresPlanTest.php` deleted (it only checked "some node has `Index` in its name").

## Deviation from D26 §9.1 (assertion semantics, not weakened)

Natural choice is meaningless on DS-CI-CORE (40–160 rows per table: costs are within noise and a sibling index wins). Both drivers therefore assert **"the index can serve the query"**:

- PostgreSQL: `enable_seqscan = off` first; if the planner still prefers a sibling index, every other index of that table is switched off (`pg_index.indisvalid = false`, rolled back with the transaction) and the plan is read again.
  An `order` row additionally fails when the plan contains a `Sort`; a `filter` row needs an `Index Cond` on the index.
- MySQL: the optimizer's natural choice first, then the same SQL with `FORCE INDEX`; `access_type` must not be `ALL`/`index`.

Unchanged: an index that only orders a join, or that the query cannot use at all, fails both passes (the three pending rows below). A natural-choice check on the `ref` tier stays with the P11.5 nightly (`make -C bench explain TIER=ref` prints it).
Observed at DS-CI-CORE size: for "Channel roster" PostgreSQL prefers `chatom_members_pkey` over `roster_idx`, for the membership lookup `chatom_members_user_left_at_idx` over `channel_user_unique` — both are *usable* (second pass), the natural choice at scale is to be confirmed on `ref`.
`pg_index` is updated inside the test transaction, which needs a superuser role (the disposable test servers and the CI service use `POSTGRES_USER`, a superuser).

## `pending: P11.4` rows (input for P11.4; asserts are not weakened)

| Row | Index | Why it is pending |
|:--|:--|:--|
| Channel history by time | `messages.channel_created_at_idx` | no owner query reads messages by `created_at` (F-P11-03); P11.4 drops the index (with a write benchmark) or adds the owner, then removes the row |
| Forum search | `search_document.recent_idx` | the owner filters `search_vector @@ plainto_tsquery(..)` and orders by `(created_at, message_id)` across all channels; `recent_idx` starts with `channel_id`, so the plan is `Limit → Sort → Hash Join` and never orders through the index |
| QRY-UNREAD (not a docs row) | `messages.channel_position_unique` | `totalUnreadForUser` joins members × messages with a Merge Join on `channel_id` and compares `position` in the Join Filter: the index only orders the join, there is no `Index Cond` on position, so the count reads every unread row (hotspot H3) |

`QueryIndexParityTest` keeps P11.4 honest: a pending text must start with `P11.4: `, a row without an owner must be pending, and every pending row is skipped only in the PostgreSQL test (never silently dropped from the catalog).

## Environment notes

- The PostgreSQL harness fix of P11.1 (`tests/TestCase.php`, orphaned functions after `migrate:fresh`) is what lets these tests run more than once per process.
- MySQL tests need ~19 s each (a fresh `migrate:fresh` per test on MySQL 8.4); the whole MySQL run takes about 12 minutes.
