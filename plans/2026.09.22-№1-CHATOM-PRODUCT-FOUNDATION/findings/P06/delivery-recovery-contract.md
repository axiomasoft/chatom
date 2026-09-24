# P06.1 delivery and recovery contract

Contract for P06.2–P06.6, P07.4, P10, and P12. D21 is the decision. This file is the
matrix and the state machines. It does not change runtime, schema, or wire spelling.
Compatibility mode is `migration/deprecation`.

## Event families

Each family has one disposition. A family with no row below is not a delivery family.

| Family | Producer | Transaction | Durability | Audience | Order scope | Event identity | Destination identity | Retry owner | Terminal outcomes | Retention owner | Recovery |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| `message.sent` | `message.send` | Panel domain transaction | Durable intent only when delivery capability is on; otherwise core-only | Eligible endpoint revisions in that panel, plus an optional best-effort notice | Channel commit position is history, not delivery order | One id for the committed message fact | Event id × destination revision | Database due row | `delivered`, retryable, `dead`, `suppressed` | Panel storage; no TTL chosen | Scoped snapshot, then notices after that snapshot |
| `message.edited` | `message.edit` | Same | Same | Same | Same | One id for that revision change | Same | Same | Same | Same | Snapshot shows current revision |
| `message.deleted` | `message.delete` | Same | Same | Same | Same | One id for that delete | Same | Same | Same | Same | Snapshot shows the tombstone; a late notice must not restore the body |
| `channel.created` / `channel.updated` / `channel.archived` | Channel commands | Same | Same | Same | Panel, not a global log | One id per committed transition | Same | Same | Same | Same | Snapshot of the channel row |
| `member.added` / `member.removed` / `member.role_changed` | Membership commands | Same | Same | Same | Channel membership, not message position | One id per committed transition | Same | Same | Same | Same | Snapshot of the seat |
| `messages.read` | Mark-read | Same | Same | Same | Not the read mark | One id for the mark advance | Same | Same | Same | Same | Snapshot of `last_read_position`; the mark is not the sync cursor |
| `reaction.added` / `reaction.removed` | Reaction commands | Same | Same | Same | Desired-state row, not a log order | One id per committed transition | Same | Same | Same | Same | Snapshot of the reaction set |
| `message.pinned` / `message.unpinned` | Pin commands | Same | Same | Same | Desired-state row | One id per committed transition | Same | Same | Same | Same | Snapshot of the pin set |
| `extension.updated` | Extension writer | Same panel transaction as the extension child | Same | Same | Extension child, not message position | One id per committed child change | Same | Same | Same | Same | Snapshot of the extension payload the viewer may see |
| Forum hide / restore | Forum commands | Forum companion transaction on its own tables; a core intent exists only if a core delivery capability is enabled for that fact | Same rule when a core intent is written | Companion must not write a core outbox table; core writes its own intent if it emits one | Not message position | One id per committed moderation transition | Same | Same | Same | Owning package | Snapshot of hidden/restored projection |
| `presence.changed`, `typing.started`, `typing.stopped` | Presence services | None | Ephemeral | Current socket subscribers only | None | A notice id may exist; it is not an intent | None | None | Loss is allowed | None | No snapshot requirement; clients may show nothing after reconnect |
| `message.sending` | In-process pipeline | The domain transaction that has not committed | Not a delivery family | The sender process | None | None | None | None | None | None | Not recovered |

Best-effort realtime, when enabled, may also emit a thin notice for every durable family.
That notice is not a second disposition. It is valid only when snapshot recovery for that
scope works. A broadcast is not acceptance. `core-only` emits neither the intent nor the notice.

## Fan-out states

The intent and its attempt rows share the domain transaction.

| ID | State | Meaning |
|:--|:--|:--|
| F0 | `absent` | No intent. Core-only, or the capability is off, or the transaction rolled back. |
| F1 | `open` | Intent inserted. Eligible destination revisions are still being inserted. Not complete. |
| F2 | `fanned` | Every eligible destination revision has exactly one attempt row. The intent may commit. |
| F3 | `committed` | The transaction committed. Due work is the attempt rows. |
| F4 | `settled` | Every attempt is `delivered`, `dead`, or `suppressed`. This is local settlement, not exactly-once. |

Transitions: `F0→F1` insert intent; `F1→F2` insert each missing attempt; `F2→F3` commit;
`F3→F4` when no attempt is `pending` or retryable. A crash in `F1` rolls the transaction
back, so the recovery path is "run the command again", not "guess missing rows from a
committed dispatched flag". There is no transition that marks the intent complete from `F1`.

## Attempt states

| ID | State | Meaning |
|:--|:--|:--|
| A0 | `pending` | Row exists, no successful local observation, due at or before now. |
| A1 | `leased` | One worker holds the current lease token. |
| A2 | `retryable` | A send failed or the lease expired before local completion. Due at the row's next time. |
| A3 | `delivered` | This process stored a successful HTTP response under the fencing token. |
| A4 | `dead` | The product attempt policy stopped retry. The count is not chosen in P06.1. |
| A5 | `suppressed` | Not sent. Reason is rights or endpoint policy, not a transport error. |

Transitions: `A0→A1` claim with a new token; `A1→A3` local ack of HTTP success with that
token; `A1→A2` transport failure or expired lease; `A2→A1` sweeper claim when due;
`A2→A4` policy stops retry; `A0→A5` or `A1→A5` current rights or endpoint policy refuse
the send. `A3`, `A4`, and `A5` have no exit. A second HTTP acceptance while `A2` is
allowed. The lease does not forbid it.

## Crash windows

| Window | What is durable | Next state |
|:--|:--|:--|
| Before fan-out, transaction open | Nothing committed | Rollback. No destination is due. Command retry may create `F1` again. |
| During fan-out, transaction open | Nothing committed | Rollback. Partial insert is not visible. |
| After commit, before enqueue | Attempt rows in `A0` | Sweeper reads due rows and enqueues a wake-up. Lost enqueue changes nothing. |
| After HTTP success, before local ack | Receiver may have the body; row still `A1` or `A2` | Reclaim after lease expiry, send again, then `A3` on a fenced ack. Duplicate acceptance is allowed. |
| After local ack | `A3` | No retry. |
| Rights revoked before send | Row not sent | `A5` with a reason. The mutation stays committed. |
| Rights revoked after send | Bytes already left | No recall. A later snapshot must not put the content back. |

Enqueue, an after-commit callback, a UUID, a timestamp, `SKIP LOCKED`, and a lease are
not proof of delivery, order, or exactly-once.

## Endpoint, HMAC, egress

A destination revision names the URL, the secret id, and the audience. Changing any of
those creates a new revision. Old attempt rows are not retargeted. The unique key is
event id × destination revision.

The signed input is the event id, the destination revision, a sender timestamp, and the
raw body, in that order, each length-prefixed. The MAC is HMAC-SHA256 with that
revision's secret. P07 chooses header names. The replay window is the receiver's
comparison of the timestamp to its clock; the length is not chosen here. Rotating the
secret creates a new revision. The previous secret is not used for new attempts.

Public HTTPS is the default. Link-local, loopback, private, and other reserved
destinations are refused unless that revision is on the panel's trusted allowlist.
The connected address is checked after DNS, and every redirect is a new check.
A viewer membership does not authorize an integration endpoint.

## Snapshot recovery

On subscribe, the client loads one scoped snapshot and a snapshot boundary. Notices
older than that boundary are ignored. A gap after the boundary loads a new snapshot.
It does not replay the socket from the history seek cursor or from `last_read_position`.

The snapshot covers channel, membership, message create/edit/delete, moderation
visibility, reactions, pins, extension payload, and the viewer projection the current
rights allow. A revoked or deleted row is absent or tombstoned. Applying a thin notice
must not fill a field the snapshot omitted.

## Downstream tests

| ID | Proof | Owner |
|:--|:--|:--|
| N02 | Kill the process after the domain mutation would have committed and before a destination row exists. The contract's transaction does not commit in that window. A committed intent has one attempt per eligible revision. | P06.2 |
| N07 | An endpoint whose storage is not the panel connection is refused unless that revision is allowlisted. A shared outbox on another connection is not the intent. | P06.2 / P06.4 |
| CH-106 | Crash table above has a next state on PostgreSQL 16 with two sessions. A SQLite pass is not the proof. | P06.2 / P06.3 |
| CH-002 | Replaying a committed command does not insert a second intent. | P06.2, using the D19 receipt |
| CH-005 | Intent and attempt rows use the panel connection of the mutation. | P06.2 |
| CH-303 | The existing Postgres job runs the crash windows. No second Postgres workflow. | P06.2 |
| CH-306 | `dead` and `suppressed` are countable without a label that contains the message body or the secret. | P10 |
| A05 | Same as N07. | P06.2 |
| A07 | The families in the matrix share F0–F4 and A0–A5. No new framework is required. | P06.6 |
| A16 | A private address and a redirect to a private address fail closed unless allowlisted. | P06.4 |
| A18 | A body signed without the event id, revision, and timestamp does not verify. A suppressed attempt does not send. | P06.4 |

## Not chosen

No broker, no global order, no event sourcing, no exactly-once transport, no retry
count, no retention TTL, and no wire-field rename.
