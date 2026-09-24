# P04 downstream command contract

What P05–P12 may rely on from P04, and what they must not infer.
Row detail stays in `findings/P04/evidence-index.md`.

Change control: a different product meaning needs a decision and a delta row here.

## Must not infer

| Row | False reading | Actual guarantee |
|:--|:--|:--|
| RCPT-NOT-INTENT | Unique key equals intent | The fingerprint is beside the key. A different digest or version is conflict and writes nothing |
| RCPT-NOT-CACHE | A cache claim is completion | Completion is the committed receipt in the panel transaction. N03 is green on that rule |
| RCPT-NOT-ACCESS | A receipt is permission to read | Replay rechecks current membership. A removed member does not receive the body |
| RCPT-NOT-DELIVERY | After-commit or one intent id is durable external delivery | The receipt stores at most one delivery-intent id. P06 owns transport, retry, and loss |
| RCPT-NOT-SQLITE | A SQLite pass is a PostgreSQL race | SQLite is the single-writer profile. CH-303 for P04 is the named PostgreSQL race tests |
| RCPT-NOT-EXACTLY-ONCE | One domain mutation is one external delivery | Domain outcome is created, unchanged, or replayed. External delivery is at-least-once and is not promised here |

## P05 — transitions, membership, reads

May rely on: `CMD-SEND` resource id and receipt key; `RCPT-STATE`; `REPLAY-ACL`; `CMD-DELETE` retention on the send receipt.

Must not infer: edit and role commands already claim receipts (`CMD-EDIT`, `CMD-ROLE` are specified). Read-mark monotonicity (N04) is not a P04 result. Delete-for-self is not a per-viewer hide table.

P05 owns revision CAS, membership races, and read cursors. A keyed role or edit retry, when P05 adds a client key, uses the existing store. It does not invent a second idempotency table.

## P06 — delivery

May rely on: one `delivery_intent_id` on a committed send or extension receipt when delivery is enabled (`SEND-ONCE`, `EXT-ONCE`). Replay does not create a second intent id.

Must not infer: the intent was delivered, the outbox row was dispatched, or a crash after commit produced exactly one external effect (`RCPT-NOT-DELIVERY`, `RCPT-NOT-EXACTLY-ONCE`). N02 stays open. Receipt retention is not webhook `--days`.

## P07 — HTTP and client contract

May rely on: product codes `created`, `unchanged`, `replayed`, `fingerprint_mismatch`, `fingerprint_version`, `in_flight`. Purge replay is not-found. A content-free frame is the soft-deleted projection. Conflict writes nothing.

Must not infer: HTTP status, error envelope, or a stored original response. Those belong to P07.3. A receipt code is not an authorization result (`RCPT-NOT-ACCESS`).

## P08 — companions

May rely on: `CMD-EXT` for interactive actions; `CMD-FORUM` and `CMD-NATURAL` forum vote as specified, not re-proved. Extension replay returns the actor projection only while the message is visible.

Must not infer: forum hide/restore or votes gained a receipt in P04. Attachment bytes are a command. A companion may write the receipt table (it may not).

## P10 — operations

May rely on: `chatom:prune` deletes settled webhook rows and deletes no receipts. `ReceiptDiagnostics` horizon is `none`. Labels are `operation` (`message.send`, `extension.act`, or `other`) and outcome (`created`, `unchanged`, or null).

Must not infer: a metrics backend, a doctor UI, or high-cardinality labels (CH-306). `idempotency.ttl` is a retention control.

## P12 — release

May rely on: this index, the downstream bans above, and P00 `migration/deprecation`. The receipt migration is additive.

Must not infer: the regression ledger commit moved, every specified command family is implemented, or PostgreSQL races were re-run because a SQLite suite passed.

## Event intent

P05 and P06 may treat `delivery_intent_id` as the identity of the intent written in the same transaction as the mutation. They may not treat it as a delivered event. Replay of `message.send` or `extension.act` does not allocate another id.
