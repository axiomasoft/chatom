# P01.3 idempotency and replay

The receipt and retry contract for the operations in `operation-contract.md`. Storage
layout, expiry numbers, savepoints, and HTTP mapping stay with P04 and P07.

Evidence: `RAG:—` Q-P01-012, Q-P01-013, Q-P01-014, Q-P01-015; `foundation.md` F05, F06,
F12, UX02, UX06; `evidence/code-findings.md` N01 and N03; `decisions.md` D08 and D09.
External comparison only: `RAG:✅` P01-S04 Matrix Client-Server API v1.16 transaction id,
checked 2026-09-23. Matrix device-and-endpoint retry identity is not a Chatom requirement.
Stripe's idempotency write-up remains an example in the P01 ledger (S08). It is not a
TTL to copy.

## Key scope

An idempotency key is the tuple:

1. Storage boundary (the resolved Panel, not the raw selector).
2. Actor namespace and Actor id.
3. Operation family (`message.send`, `extension.act`, …).
4. Target (channel, message, instance, or the natural key of the family).
5. Client key, when the family uses one.

The fingerprint is not part of the key. It is compared after the key matches.

| Family | What plays the role of the client key |
|:--|:--|
| `message.send` | Caller-supplied client key. Absent key means the send is not retryable |
| `extension.act` | Caller-supplied client key. Absent key means the action is not retryable |
| `channel.direct` | The sorted Actor pair |
| `membership.add` / `remove`, `reaction.*`, `pin.*`, `forum.vote` | The natural row identity |
| Revisioned updates (`message.edit`, `message.delete`, `channel.update`, role, hide, restore) | Caller-supplied client key when the caller needs retry-after-lost-response. The expected revision is an additional precondition, not a replacement for the key |

Current send storage is the unique index `(channel_id, client_message_id)` in
`PanelTablesBuilder`, and `findByClientMessageId` looks up the same pair. The public
data-model page describes `(channel_id, sender_id, client_message_id)`. F06 requires
the Actor in the scope and says adding the Actor to the existing unique key is its own
migration. This canon keeps the Actor in the scope. Neither the current index nor a
doc-only sender column is the finished key. P04 records that migration as
`OB-P01.3-SEND-KEY-SCOPE` and does not treat a channel-wide client key as isolation
between two Actors.

`extension.act` today claims `(panel, instance_id, actor, idempotency_key)` in cache
and does not include the message id, the action id, or a fingerprint (`ExtensionActionService`).
The canon key includes the operation, the message target, and the action. P04.4 /
P08 own `OB-P01.3-EXT-KEY-SCOPE`. N03 is the proof obligation, not a fixed defect.

## Fingerprint

The fingerprint is a versioned digest of the normalized intent defined for that family
in `operation-contract.md`. It includes defaults, the distinction between omitted and
null, and the order of order-sensitive arrays. It is not a hash of the message body
alone. Unicode and array order are not rewritten in a way that changes meaning and
then hashed as if they were the caller's intent.

| Key match | Fingerprint | Receipt state | Outcome |
|:--|:--|:--|:--|
| No | — | — | New attempt |
| Yes | Same | `committed` | `replayed` or `unchanged` after the visibility check |
| Yes | Same | `in_flight` | `in_flight`; the second caller does not persist |
| Yes | Same | `rolled_back` | New attempt. This is not a replay |
| Yes | Different, or another fingerprint version | any | `conflict` (`fingerprint_mismatch` or `fingerprint_version`); no write |

Different client keys with the same text are two intents. The same client key with a
different intent is a conflict, not last-write and not a silent ignore (Q-P01-015).

A cache `add` may coordinate two workers. It does not mean the attempt committed.
Completion is the committed receipt on the context Connection, in the same transaction
as the mutation (F05, D08). The configured `idempotency.ttl` of 600 seconds is a
current cache window, not an accepted retention horizon. This item sets no TTL number.

## Receipt states

```text
in_flight → committed
in_flight → rolled_back
```

`committed` does not return to `in_flight`. `rolled_back` is not `committed`. A retry
after rollback may insert a new `in_flight` attempt for the same key and fingerprint
because no durable effect survived. A retry that observes `committed` never creates
another child, domain fact, counter, or delivery intent.

The receipt records the operation identity, the fingerprint version, the resource id
on commit, and the outcome tag. It does not have to store the original HTTP body.
P04.1 decides the columns. Until that schema exists, callers must not assume an exact
original response is available (D09, Q-P01-013).

Retention, without a number:

| Situation | Rule |
|:--|:--|
| Committed receipt whose resource still exists | The receipt remains. Forgetting it while the resource remains would turn a retry into a second mutation |
| Rolled-back or abandoned in-flight attempt | The claim must not stay forever as if it were success, and it must not block a legitimate retry of the same intent |
| Soft delete, hide, delete-for-everyone | The resource id remains. Replay of the original create does not restore cleared content. The projection follows the deletion state |
| Purge of the resource | A later retry does not create a new resource under the old key. The caller who may know the target is gone observes `not_found` or a content-free tombstone. Which of those two P04.5 picks; recreate is already forbidden |
| Old fingerprint version after a deploy | `fingerprint_version` conflict, not a silent replay |

## Replay visibility

Before a `replayed` or `unchanged` result returns a projection, the operation checks
the caller's current rights, the target's deletion state, and retention. The check
uses the Viewer, not the idempotency key.

| Current rights | What the caller gets |
|:--|:--|
| May see the resource | The current allowed projection. It may differ from the first response. That difference is not a new mutation |
| May no longer see the resource | `unauthorized` (or a withheld projection). The stored body is not returned. The committed mutation stays |
| Resource purged and the caller may know | `not_found` or a content-free tombstone, per P04.5. Not a new `created` |

An aggregate or shared payload is not substituted for the Viewer projection. The first
extension response today can be the handler's actor projection, while the cache replay
returns the child row's aggregate `data`. That split is N03. The canon is one rule:
replay returns the current projection allowed to this Viewer.

## Retry traces

UX02 is a chat send with retry, two devices, and reconnect. UX06 is a worker crash
and a retry. Neither trace chooses SQL.

| Trace | Steps | Required outcome |
|:--|:--|:--|
| Lost response | Client sends `message.send` with key K and intent F. The server commits. The response is lost. The client sends K+F again | One message, one delivery intent, one message fact. The second result is `replayed` with the current projection. Code `OB-P01.3-REPLAY-PIPES`: today's pipeline must not be the proof, because a duplicate still continues the pipes |
| Concurrent duplicate | Two callers submit K+F before either commits | One `created`, one `replayed` or `in_flight`. Not two messages. N01: the loser must not surface as an aborted-transaction error treated like success. `25P02` is not `replayed` |
| Different payload | The second call uses K and a different fingerprint | `conflict` / `fingerprint_mismatch`. The first resource stays. No second mutation |
| Rollback | The attempt fails before commit. Children and the delivery intent are absent. The client retries K+F | A new attempt may `created`. It must not be reported as `replayed` of a row that does not exist |
| Revoked visibility | The send committed for Actor A. A's membership is then removed. A retries K+F | The message stays committed. The retry does not create a second message and does not return the body. Outcome is the disclosure rule, not `created` |
| Worker crash after commit, before the caller is told | UX06. The receipt is `committed`. A later worker or client retry observes it | No second domain transition. Transport retry of an already-written delivery intent is allowed and is not a second intent. P06 owns the transport |
| Extension crash after the cache claim and before commit | N03 shape | The claim is not completion. After rollback the same key and fingerprint may run again. A replay must not return another viewer's aggregate as this viewer's result |

N01 and N03 are not marked fixed. Their status remains `confirmed-static`. P02.3 holds
the known-red reproducer. P04.2 (N01) and P04.4 / P08 (N03) own the repair proof.

## Current trees that are not the contract

| Observed | Canon | Owner |
|:--|:--|:--|
| Send unique index omits the sender; lookup matches that index | Actor is inside the key scope | P04, `OB-P01.3-SEND-KEY-SCOPE` |
| `PersistMessage` catches a unique violation and reads again inside the aborted transaction | Loser outcome is `replayed` or `conflict` via a path that can still read. Mechanism is P04.2. N01 | P04.2 |
| Duplicate send still calls `$next` | Replay does not re-enter side-effect stages | P04.3, `OB-P01.3-REPLAY-PIPES` |
| Extension `Cache::add` before `DB::transaction`; no fingerprint; replay returns aggregate `data` | Receipt states are distinct; fingerprint is required; replay returns the current Viewer projection | P04.4 / P08, N03 |
| Forum vote treats the same value as toggle-off | Same desired ballot is `unchanged` | P08 |
| Forum hide of a hidden post is a validation error | `unchanged`, no second audit row | P08 |
| `idempotency.ttl` 600 | No accepted TTL | P04.1 |
