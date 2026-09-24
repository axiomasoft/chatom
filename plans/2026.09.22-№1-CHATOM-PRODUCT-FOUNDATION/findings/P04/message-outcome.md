# P04.3 message send outcome

`message.send` now claims a D19 receipt after validation and authorization.
One normalized intent creates one message, its mention rows, and one
`message.created:{messageId}` delivery intent. A retry with the same key and
fingerprint loads that committed message and does not run the persist suffix
or after-commit callbacks again. A different fingerprint is
`ReceiptConflictException` and writes nothing. A send with no client key stays
an independent message and writes no receipt.

## Scope

The fingerprint is version 1 of the normalized command: panel, actor namespace
and id, channel, type, body, canonical content when present, attachments in
caller order, mentions, extension-bearing extra data, reply and parent, and
silent. The client key is the receipt key, not part of the digest. Actor
namespace is the Eloquent morph class, or the concrete class otherwise.

The message unique is `(channel_id, sender_id, client_message_id)`. Fresh
installs get it from `PanelTablesBuilder`. Migration `000013` rewrites a
database that still has the channel-wide unique and does nothing when the
three-column unique is already present. NULL client keys stay distinct.

Prefix pipes run before the receipt transaction. The created branch alone runs
`PersistMessage` and the suffix inside `ConnectionOperationReceiptStore`.
`PersistMessage` no longer parses unique violations. `MessageService::send`
dispatches `MessageSent` only for `ReceiptCode::Created`. Channel
`last_message_id` and `member_count` are not written by send.

A domain failure rolls the message, children, and delivery intent back with
the receipt, then commits the `rolled_back` row so the same fingerprint can
be attempted again. The outbox shares that transaction on the test connection.
P06 still owns a split outbox connection.

## Evidence

| Carrier | Result |
|:--|:--|
| Same key, same intent, including a lost response | one message, one mention, one outbox row, one committed `created` receipt; after-commit pipe scheduled once |
| Same key, different body or `silent` | `ReceiptConflictException`; original message and one receipt remain |
| Different keys, same body | two messages, two receipts |
| No client key | two messages, zero receipts |
| Two actors, one channel, one client key | two messages, two receipts |
| Two channels, one actor, one client key | two messages, two receipts |
| Two panels, one channel id, one client key | one message and one receipt on each named connection |
| Failure after persist, then the same intent | zero rows and `rolled_back`, then one committed message |
| Validation or membership failure | no message and no receipt |
| PostgreSQL concurrent duplicate | two backends, one message, one outbox row, one committed receipt, no `25P02`; loser `ok` replay or contention `40001`/`40P01`/`55P03` |
| REG-CH-002, REG-CH-003 | green. REG-N01 stays green from P04.2. REG-N03 stays known-red for P04.4 |
| SQLite outcome, atomicity, pipeline, migration reversibility, panel isolation | passed |
| Public API snapshot | `ReceiptConflictException`; `findByClientMessageId` takes the sender id |
| PHPStan level 6 on the send and receipt paths touched here | no errors |

SQLite does not claim the concurrent race. The race ran on `chatom_test`
(PostgreSQL 16, `127.0.0.1:55435`) via
`tests/Feature/Evidence/PostgresMessageIdempotencyRaceTest.php`.
