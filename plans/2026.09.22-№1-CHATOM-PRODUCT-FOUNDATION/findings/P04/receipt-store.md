# P04.2 connection-bound receipt store

D19 is now a table and one store on the panel write connection. `message.send`
and `extension.act` still use their current paths (P04.3 and P04.4). N03 stays
known-red.

## Schema

`PanelTablesBuilder` always creates logical `receipts` for a panel boundary.
The default migration is additive: `2024_01_01_000012_create_chatom_receipts_table.php`.
`down()` drops that table only. The message unique `(channel_id, client_message_id)`
stays.

The named unique constraint is `{physical_table}_receipt_key` (or `rk_` plus 16
hex chars when the name would exceed 63 bytes). Columns, in order: `panel_id`,
`actor_namespace`, `actor_id`, `operation`, `target_key`, `client_key`. The
fingerprint is stored beside the key. There is no response body and no
`expires_at`.

A panel that already owns `*_channels` and has no explicit `receipts` entry gets
`{stem}_receipts` at freeze. The forum panel therefore creates `forum_receipts`
instead of a second `chatom_receipts`.

## Store

`ConnectionOperationReceiptStore::execute()` joins an open transaction and
commits only when it opened the transaction. The claim sits in savepoint
`chatom_receipt`. Domain writes sit in the nested savepoint
`chatom_receipt_work`, so a domain failure undoes those writes and marks the
still-locked `in_flight` row `rolled_back`. It does not release the key first.

Only a unique violation of this panel's `receipt_key` rolls back to that
savepoint and reads the winner with `useWritePdo()`. The same version and
digest on a committed row is `replayed`, or `unchanged` when that is the stored
outcome. A different version or digest writes nothing. `rolled_back` with the
same fingerprint starts another `in_flight` attempt. Another unique, foreign-key,
or check failure is rethrown. `25P02` is not an outcome.

Deadlock, serialization failure, lock timeout, and SQLite busy become
`ReceiptContentionException`. Under repeatable read or serializable, a
receipt-key conflict whose winner is still invisible to the snapshot is the
same contention result (`40001`), not a second insert and not a replay.

Isolation is accepted only for `read committed`, `repeatable read`, and
`serializable`, only on PostgreSQL, and only when the store opens the
transaction. SQLite stays on its single-writer profile and throws
`ReceiptIsolationException` if an isolation level is requested.

## Evidence

| Carrier | Result |
|:--|:--|
| SQLite fingerprint, store, schema, forum `forum_receipts`, migration rollback, API snapshot | 68 passed |
| PostgreSQL race, two backends, one committed receipt, no `25P02` | read committed, repeatable read, and serializable passed on `chatom_test` (PostgreSQL 16, `127.0.0.1:55435`) |
| REG-N01 | green. The harness loser re-reads only after `ROLLBACK TO SAVEPOINT chatom_receipt` |
| REG-N02, REG-N03, REG-N04, REG-CH-003, REG-CH-007, REG-CH-008 | still known-red |
| PHPStan level 6 on the receipt namespaces and schema builder | no errors |
| Rector dry-run on those paths | clean |

The race loser is `replayed` or a contention sqlstate in `40001`, `40P01`,
`55P03`. SQLite tests do not claim that race.
