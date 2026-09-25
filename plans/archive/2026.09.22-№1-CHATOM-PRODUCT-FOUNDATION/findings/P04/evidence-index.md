# P04 evidence index

Row-addressable index of P04.1–P04.5. Owners are linked. Logs are not copied.
A later phase may rely only on the status in this file. The P04.1 coverage note
that N03 and CH-003 were still open is the pre-implementation record; the rows
below are the disposition after P04.2–P04.5.

Environment for the SQLite rows in this session is the package Pest suite.
PostgreSQL race rows stay owned by the P04.2–P04.4 proofs named here. The
regression ledger `product_commit` is still `06daef90713236b67ef60731bfb73954d2353f62`.
This index does not move that pin.

## Commands

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| CMD-SEND | green | `findings/P04/message-outcome.md` | SQLite + PostgreSQL race | Keyed `message.send` is one receipt on the panel connection | A missing client key is retryable |
| CMD-EXT | green | `findings/P04/extension-action-outcome.md` | SQLite + PostgreSQL race | Keyed `extension.act` is one receipt; replay skips the handler | Cache TTL completes the action |
| CMD-EDIT | specified | `findings/P04/command-coverage.md` | — | The store can hold `message.edit` when a caller key exists | `MessageService::edit` is lost-response safe. It takes no client key |
| CMD-DELETE | specified | `findings/P04/replay-lifecycle.md` | SQLite | Delete and purge update retention on the `message.send` receipt and clear or remove content | Delete creates a `message.delete` receipt. Per-viewer hide is stored |
| CMD-CHANNEL-KEYED | specified | `findings/P04/command-coverage.md` | — | Keyed channel create/update/archive/delete use the P04.2 store when a key is passed | Those services claim a receipt today |
| CMD-ROLE | specified | `findings/P04/command-coverage.md` | — | Keyed `membership.role` is a P05.2 write plus the P04.2 receipt when a key is passed | P04 proved role races |
| CMD-FORUM | specified | `findings/P04/command-coverage.md` | — | Keyed hide/restore is P08 plus the receipt when a key is passed. A second hide is `unchanged` | P04 proved forum moderation |
| CMD-NATURAL | specified | `findings/P04/command-coverage.md` | — | Direct, host, membership add/remove/mute, reaction, pin, read mark, and forum vote have no receipt row | A repeat of those commands was re-proved in P04 |
| CMD-NOT-COMMAND | green | `findings/P04/command-coverage.md` | — | Queries, presence, typing, attachment bytes, and delivery attempts are outside the receipt table | A query or a webhook attempt is a domain command |

## Receipt, fingerprint, savepoint

| Row | Status | Owner | May rely on | Must not infer |
|:--|:--|:--|:--|:--|
| RCPT-KEY | green | `findings/P04/receipt-contract.md` | Unique key is panel, actor namespace, actor id, operation, target, client key. Fingerprint is not in the key | Unique key means equal intent |
| RCPT-FP | green | `findings/P04/replay-lifecycle.md` | Version 1 is the only supported algorithm. Same version and digest replay. Any other version conflicts and does not rewrite the row | An unknown version is replayed or starts a new attempt |
| RCPT-STATE | green | `findings/P04/receipt-store.md` | `in_flight` → `committed` or `rolled_back`. Committed does not return to in-flight. Rolled back plus the same fingerprint is a new attempt | `in_flight` is success. `25P02` is replay |
| RCPT-SAVE | green | `tests/Feature/Evidence/PostgresOperationReceiptRaceTest.php` | Claim savepoint `chatom_receipt`, domain savepoint `chatom_receipt_work`, winner read on the write PDO. Only this panel's `receipt_key` is replay | Another unique violation is replay |
| RCPT-BODY | green | `decisions/D09.md` | No response body and no `expires_at` on the row | The original HTTP body is available |
| RCPT-RETAIN | green | `findings/P04/replay-lifecycle.md` | No TTL. Prune deletes no receipt. `idempotency.ttl` is not the horizon | A short TTL frees the key |

## Send, extension, replay

| Row | Status | Owner | May rely on | Must not infer |
|:--|:--|:--|:--|:--|
| SEND-ONCE | green | `tests/Feature/MessageIdempotencyOutcomeTest.php` | Same key and intent: one message, one of each owned child, one delivery intent id | Replay runs child pipes or after-commit again |
| SEND-CONFLICT | green | `tests/Feature/MessageIdempotencyOutcomeTest.php` | Different intent on the same key conflicts and writes nothing | Conflict creates a second message |
| SEND-ACTOR | green | `tests/Feature/OperationReplayAuthorizationTest.php` | Another actor with the same client key is a different receipt | Actor is outside the key |
| SEND-PANEL | green | `tests/Feature/PanelConnectionIsolationTest.php` | Another panel with the same client key is another connection and another receipt | One panel read returns the other panel's body |
| EXT-ONCE | green | `tests/Feature/ExtensionActionIdempotencyTest.php` | One handler transition and one `ExtensionUpdated` for a real change | Replay emits another fact |
| EXT-RACE | green | `tests/Feature/Evidence/PostgresExtensionActionRaceTest.php` | PostgreSQL same-intent race: one increment, one receipt | SQLite is that race |
| REPLAY-ACL | green | `findings/P04/replay-lifecycle.md` | Removed membership: no body, no second write | A receipt authorizes the current viewer |
| REPLAY-DELETE | green | `findings/P04/replay-lifecycle.md` | Soft delete and both delete scopes return a content-free frame. Purge is `not_found` and keeps the key | Purge restores or recreates the message |
| REPLAY-EXT | green | `tests/Feature/OperationReplayAuthorizationTest.php` | Extension replay rechecks membership and does not project a deleted message | The handler runs again on replay |

## Obligations

| Row | Obligation | Status | Environment | Owner | Must not infer |
|:--|:--|:--|:--|:--|:--|
| N01 | REG-N01 | green | pgsql | P04.2 `PostgresOperationReceiptRaceTest` | `25P02` or a SQLite unique abort is the concurrent proof |
| N03 | REG-N03 | green | any | P04.4 | A cache `add` before commit is completion |
| CH-002 | REG-CH-002 | green | any | P04.3 | Sequential replay is the PostgreSQL race |
| CH-003 | REG-CH-003 | green | any | P04.3 | A different body is replayed |
| CH-005 | REG-CH-005 | green | any | P03.3, used by the receipt store | `database.default` is the panel transaction |
| CH-303 | harness | green for named P04 races | pgsql | `findings/P02/harness-receipt.md` plus the three `tests/Feature/Evidence/Postgres*RaceTest.php` files | A SQLite pass is PostgreSQL race proof |
| CH-306 | diagnostics | contract | — | P10.3 owns doctor UI. P04.5 owns `ReceiptDiagnostics` labels `operation` and `outcome` only | Client keys, actor ids, or fingerprints are metric labels. A doctor command exists |

## Decisions

| Decision | Agreement |
|:--|:--|
| D08 | Key includes storage boundary, actor, operation, target, and client key. Same key, different fingerprint is conflict. `RCPT-KEY`, `SEND-CONFLICT` |
| D09 | Replay is the current allowed projection. No stored body. Revocation withholds the body. `REPLAY-ACL`, `REPLAY-DELETE` |
| D19 | States, savepoint, version 1, no TTL, no response column. `RCPT-STATE`, `RCPT-FP`, `RCPT-RETAIN` |
| P00 compatibility | Receipt table is additive. Mode stays `migration/deprecation` (`findings/P00/compatibility-mode.md`). Rolling the receipt migration back drops that table only |

## Freshness

Re-run the named test file after a change to that row's code. Re-run the PostgreSQL race file before claiming CH-303 for that family. Do not treat the ledger `product_commit` as this worktree's HEAD.

## Not hidden

N02, N04, N08, and N10 stay known-red outside P04. HTTP status for receipt codes is P07.3. Keyed edit, channel, role, and forum commands are `specified`, not green. No red P04 acceptance row is recorded here as a limitation.
