# P04.1 command coverage

One disposition for each mutating family in `findings/P01/operation-contract.md`.
Queries, presence, typing, attachment bytes, and delivery attempts are outside the
receipt table. The schema and conflict rules are `findings/P04/receipt-contract.md`
and `decisions/D19-receipt-contract.md`.

Transaction owner for every row that writes conversation state is the panel
connection on `OperationContext` (`PanelTransaction`). The application default
connection and a read replica are not that owner. A global outbox connection is
not ACID with the panel write (D06).

## Receipt-backed

A caller key binds one normalized intent. No key means the call is not retryable:
validation and the revision check still run, and no receipt row is written.
The fingerprint is version 1 of the family intent in the receipt contract.
Completion is the committed receipt in the same panel transaction as the mutation.

| Family | Target | Client key | Children and event intent | Integration owner |
|:--|:--|:--|:--|:--|
| `message.send` | `channel:{id}` | Caller key. Absent: a new message, not a retry | Message, atomic children, one delivery intent when delivery is enabled | P04.3. N01 path and the table itself: P04.2 |
| `message.edit` | `message:{id}` | Caller key when the caller needs lost-response retry | One content transition, child reconcile, one edit fact, one intent if enabled | Revision CAS is P05. The receipt call is the D19 protocol from P04.2. P04.5 rechecks the projection |
| `message.delete` | `message:{id}` | Same as edit | One deletion marker for that scope, one delete fact, one intent if enabled | Same split as edit |
| `channel.create` | `panel:{id}` when the caller supplies a key | Caller key. The host triple below is a different family | One channel row, one channel fact | P04.2 protocol when a key is present. No key: a new channel |
| `channel.update` | `channel:{id}` | Caller key for lost-response retry | Patched columns and one new revision, fact only when columns change | D14 revision stays. Receipt call uses P04.2 when a key is present |
| `channel.archive` / `channel.unarchive` | `channel:{id}` | Caller key for lost-response retry | The archived flag, fact only on change | Same |
| `channel.delete` | `channel:{id}` | Caller key for lost-response retry | The deletion marker, fact once | Same |
| `membership.role` | `membership:{channel}:{actor namespace}:{actor id}` | Caller key for lost-response retry | The role, fact only on change | P05.2 writes the role. A keyed retry uses the P04.2 receipt |
| `extension.act` | `message:{id}:instance:{instance}:action:{action}` | Caller key. Absent: not retryable | The child transition and one extension fact on a real transition | P04.4. N03 stays open until that item |
| `forum.hide` / `forum.restore` | `message:{id}` | Caller key for lost-response retry | Status, one audit row on a real change, flag resolution on hide | P08 writes the moderation. A keyed retry uses the P04.2 receipt. A second hide of a hidden post is `unchanged` and writes no second audit row |

## Natural

The row identity is the idempotency key. The desired state is compared with the
stored row. There is no client key and no receipt row. A repeat of the same desired
state is `unchanged` and emits no fact. A different desired state is a new desired
state for that identity, not `fingerprint_mismatch`.

| Family | Natural key | Transaction owner | Owner |
|:--|:--|:--|:--|
| `channel.direct` | Sorted Actor pair, stored as `participants_hash` | Panel connection | Current channel write. Not a receipt |
| `channel.host` | `(host_type, host_id, type)` | Panel connection | Current channel write. Not `channel.create` |
| `membership.add` / `membership.remove` | `(channel, actor)` | Panel connection | P05.2. Re-add of the same role and a repeat leave are `unchanged` |
| `membership.mute` / `membership.unmute` | `(channel, actor)` plus the desired mute bound | Panel connection | P05.2 |
| `reaction.add` / `reaction.remove` | `(message, actor, emoji)` | Panel connection | P05.4. Re-add and re-remove are `unchanged` |
| `pin.pin` / `pin.unpin` | `(channel, message)` | Panel connection | P05.4 |
| `read.mark` | The Actor's mark in that channel. It moves only forward | Panel connection | P05.5. N04 stays open. A repeat or a stale target does not move the mark |
| `forum.vote` | `(message, voter membership)` plus the desired ballot `up`, `down`, or `clear` | Panel connection | P08. The same desired ballot is `unchanged`. It does not clear the ballot |

## Not a receipt and not a natural command

| Surface | Disposition | Owner |
|:--|:--|:--|
| `channel.find`, `channel.query`, `message.history`, `read.unread`, `read.by`, `reaction.summary`, `pin.list` | Query. No receipt | The read path that already authorizes the scope |
| Presence and typing | Ephemeral. Loss is allowed. No durable intent | Existing presence store. D11 |
| Attachment upload | Bytes and orphan cleanup. The send intent names references; the commit is `message.send` | P08 |
| Outbox claim, fan-out, webhook attempt | Delivery attempt. Not a second domain mutation | P06. N02 stays open |

## Obligations that stay open

| ID | Here | Later owner | Still true |
|:--|:--|:--|:--|
| N01 / REG-N01 | The loser path is savepoint, then readback of the named receipt constraint on the write connection | P04.2 | `confirmed-static` / known-red. `25P02` is not success |
| N03 / REG-N03 | `extension.act` uses this receipt, not `Cache::add` | P04.4 | `confirmed-static` / known-red |
| CH-002 / REG-CH-002 | Sequential same-key same-body send already stores one message and one outbox row | P04.3 | Green for that sequential case only. It is not the concurrent proof and not the pipe-replay proof |
| CH-003 / REG-CH-003 | Same key and a different intent is `conflict` and writes nothing | P04.3 | Known-red. Today's send replays a different body |
| CH-005 | Receipts use the panel connection already required by P03.3 | P04.2 | Already green. This item does not re-prove it |
| A23 | Known-red rows stay red until the owner item | P02.5 harness | This item adds no test that turns a red row green |
| `OB-P01.3-SEND-KEY-SCOPE` | The receipt key includes the Actor. The live unique `(channel_id, client_message_id)` stays until P04.3 | P04.3 | A channel-wide client key is not isolation between Actors |
| `OB-P01.3-REPLAY-PIPES` | Replay does not re-enter send side-effect stages | P04.3 | Not proved by the current pipeline |
| `OB-P01.3-EXT-KEY-SCOPE` | Extension key includes message, instance, and action | P04.4 | The cache key does not |

`idempotency.ttl` 600 is not a disposition. UX05 does not add a second receipt for
companion overrides: a companion does not write this table (D01).
