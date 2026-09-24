# P04 source register

Primary-source check for the claims D19 relies on. Discovery in `brief/04-p04.md` is not
evidence. Checked 2026-09-23. Rows marked `[UNVERIFIED]` were not read in this item and
are not copied into the receipt contract.

| ID | Source | Status | What was checked | Use in D19 |
|:--|:--|:--|:--|:--|
| S01 | PostgreSQL 16 [Transactions](https://www.postgresql.org/docs/16/tutorial-transactions.html) | verified | An error aborts the transaction block. `ROLLBACK TO` is the only way to continue that block short of a full `ROLLBACK`. Changes after the savepoint are discarded; earlier changes in the block remain. Nothing is visible to other sessions until `COMMIT`. | Loser readback after a receipt-key violation happens only after `ROLLBACK TO` the savepoint taken before the insert. A follow-up `SELECT` in the aborted block is not a replay. |
| S01-ERR | PostgreSQL 16 [Error Codes](https://www.postgresql.org/docs/16/errcodes-appendix.html) | verified | `23505` is `unique_violation`. `25P02` is `in_failed_sql_transaction`. Class 23 reports the constraint name in the error fields (coverage since 9.3). | Only the panel receipt constraint is the idempotent conflict. Any other integrity error, including another `23505`, propagates. `25P02` is not `replayed`. |
| S03 | Installed `laravel/framework` v13.32.0 `Illuminate\Database\Eloquent\Builder::createOrFirst` and `ManagesTransactions::createTransaction` | verified local | `createOrFirst` runs `create` inside `withSavepointIfNeeded` when a transaction is already open, catches `UniqueConstraintViolationException`, then reads with `useWritePdo()`. A nested `transaction()` creates a savepoint when the grammar supports savepoints. | Mechanism reference for savepoint plus write-PDO readback. Not the idempotency protocol: it does not compare a fingerprint, does not distinguish receipt states, and treats every unique violation as “find the matching row”. |
| S03-URL | Laravel 12 raw `Builder.php` URL in `research/sources.md` | not re-fetched | The installed copy is v13.32.0, not the 12.x blob. | The local methods above are the checked source. The 12.x URL is not a second protocol. |
| SQLITE-CONFLICT | SQLite [ON CONFLICT](https://www.sqlite.org/lang_conflict.html) | verified | Default algorithm is `ABORT`: the statement is backed out, earlier statements in the transaction remain, and the transaction stays active. | A catch-then-select that appears to work on SQLite does not prove the PostgreSQL aborted-transaction path. |
| SQLITE-LOCK | SQLite [lockingv3](https://www.sqlite.org/lockingv3.html) | verified | An `EXCLUSIVE` lock is required to write. Only one `EXCLUSIVE` lock is allowed, and no other lock coexists with it. | Two independent PostgreSQL sessions are the N01 proof. SQLite’s single writer is not that race. |
| S06 | AWS transactional outbox, prior register status D | not re-fetched | — | Not used as a schema. D19 only requires one delivery-intent reference in the same panel transaction as the committed mutation. P06 owns attempts. |
| S07 | AWS Builders Library safe retries | `[UNVERIFIED]` | Prior register status P; direct fetch had already failed. | Not used. No intent-token or retention number is taken from it. |
| S08 | Stripe idempotent requests, prior register status D | not re-fetched | — | Not used. No Stripe retention, status replay, or parameter-mismatch HTTP mapping is adopted. |
| LOCAL-INDEX | `packages/core/src/Schema/PanelTablesBuilder.php` | verified local | Live send unique is `(channel_id, client_message_id)`. | Not the finished key. The documented `(channel_id, sender_id, client_message_id)` in `docs/reference/data-model.md` is not the live index. |
| LOCAL-TTL | `tests/Arch/__snapshots__/api-surface.snapshot.php` | verified local | `chatom.idempotency.ttl` is `600`. | A cache window. Not completion and not the receipt retention horizon. |
| ADR-0002 | `docs/reference/adr/0002-partitioning-and-upgrade-path.md` | read | Message partitioning, if ever enabled, is `PARTITION BY RANGE (id)` on `chatom_messages`. Unique keys on that table must include the partition key. | The receipt table is not the message table and is not partitioned with it. |

N01 and N03 stay `confirmed-static`. This register does not promote them.
