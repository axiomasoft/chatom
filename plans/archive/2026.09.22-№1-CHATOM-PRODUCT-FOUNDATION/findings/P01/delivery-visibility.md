# P01.4 delivery and visibility

A committed mutation, a realtime event, and a durable delivery attempt are different
promises. The minimal core works with none of the last two. This item names the tiers.
It does not choose a broker, a queue table, or an event JSON shape.

Evidence: `RAG:—` Q-P01-020, Q-P01-021, Q-P01-022, Q-P01-023, Q-P01-024; `foundation.md`
F08, F09, F12, UX02, UX06; `evidence/code-findings.md` N02 and N08; C08;
`decisions.md` D11 and D12; D09 for replay. External comparisons, not protocols to copy:
S06 transactional outbox and S11 Stripe webhooks are `D` in `research/sources.md`. S21
OWASP authorization is `D` for server-side checks. S15 and S16 stay unused.

## Event identity

| Fact | Identity | Order it may claim | Dedup |
|:--|:--|:--|:--|
| Domain transition | One fact per committed `created` outcome (P01.3). A replay emits none | The domain order P05 proves. Not network arrival | The receipt. A second fact is a defect |
| Realtime notice | The domain fact id, when a notice is sent | Arrival order is not domain order | The client dedupes by that id. A duplicate is normal |
| Durable attempt | Event id × destination | Attempt order is not domain order | The same pair is one intent. A retry is the same intent, not a second mutation |
| Recovery snapshot | Viewer, scope, and snapshot generation | Supersedes older local state for that scope | Replaces; it does not append a second authority |

A missed, delayed, duplicated, or reordered notice is an expected transport result.
The client's local store is a projection. Resync deletes stale and revoked rows. A late
notice does not put a deleted or revoked row back.

## Tiers

Names are capabilities, not Laravel drivers. Reverb, Pusher, a Redis subscriber, and the
database relay are implementations that may sit behind a tier. They are not the tier.

| Tier | Acceptance | Durability | Retry and dedup | Recovery | Failure the caller can see |
|:--|:--|:--|:--|:--|:--|
| `core-only` | The domain transaction commits. No broker and no socket are required | The committed rows on the panel connection. No event log is required | Command retry is D08. There is no fan-out to dedup | The next HTTP or PHP read is the snapshot | The command outcome: `created`, `replayed`, `unchanged`, `conflict`, `rejected`, or `in_flight`. Silence on a socket is not a failure of this tier |
| `best-effort-realtime` | Still the domain commit. A broadcast is not acceptance and is not a receipt | None for the notice. The `null` driver may drop every notice | Duplicates and gaps are allowed. The client dedupes by event id | Required. This tier is valid only when scoped snapshot recovery works. A client that has no recovery path must not enable it | Disconnect or a detected gap means "realtime missed", not "delivered". The domain mutation is still committed |
| `durable-delivery` | One delivery intent stored with the mutation, on that connection, only when the capability is enabled | The intent survives the process. Transport is at-least-once | Stable event id × destination. Bounded retry, then a dead state. External exactly-once is not promised | The intent is findable without a queue wake-up. N02's window between claim and fan-out must not drop a destination | `retrying`, `dead`, or `suppressed` are distinct. A completed HTTP attempt is not proof the receiver applied it once |

C08 stands: one domain transition is not one network delivery. Exactly-once fan-out is
forbidden as a promise.

Presence and typing stay ephemeral. Loss is allowed. They do not require a durable
intent. No TTL number is set here.

Retention of intents, snapshots, and dead letters is not numbered. P06 chooses a horizon
from a product measurement. This item does not borrow one.

## Revocation

Authorization at command time decides the mutation. A later loss of rights does not roll
it back. Content shown after that, including replay (D09), uses the viewer's rights at
projection time.

| Moment | Rule |
|:--|:--|
| Command commits | The mutation stands |
| Rights removed before a delivery attempt is sent | That attempt ends `suppressed` with a reason. The reason is distinguishable from success and from a transport failure. The wire code is P07 |
| Bytes already left the process | They are not recalled. Suppression does not mean "unsend" |
| Snapshot after revocation | The content is absent |
| Late notice after revocation or delete | Ignored for that row. It must not reinsert the body |
| Replay of the original command | Current projection only. Not a second mutation and not the original body |

A trusted integration endpoint has its own audience. It is not a viewer's content
projection and it is not authorized by the viewer's membership alone. P06.4 names that
scope.

## Timelines

| Case | What happens | Observable client result | Proof owner |
|:--|:--|:--|:--|
| HTTP snapshot, then a thin late `message.created` | The snapshot has full fields. The notice has nulls for fields it does not carry | Known fields stay. The notice must not overwrite them with null or false. If the merge cannot do that, the client keeps the snapshot row and waits for recovery | P07.5, N08 |
| Missed edit or delete | The notice is lost. Reconnect loads a snapshot | The snapshot's revision or deletion wins. A later copy of the old notice does not restore the previous body | P06.5, P07.5, N08 |
| Revocation before delivery | The send committed. Membership ends before fan-out | The sender still has the committed outcome. The revoked viewer does not receive the body. A snapshot no longer contains it. Already-sent bytes stay sent | P06.4, P07.4 |
| Duplicate and delayed notices | The same event id arrives twice, or a delete arrives before its create | One row. A delete without a row stays deleted when the create arrives late | P07.5 |
| Worker crash | The domain committed. The process dies before the caller is told, or after a delivery claim | UX06 below. No second domain row. A destination the fan-out had not created is still recoverable | P06.2, N02 |

The current client merge is `{ ...existing, ...message }` (`clients/client/src/store.ts`),
and `message.created` fills missing fields with null (`clients/client/src/realtime.ts`).
That is N08. It is not fixed here.

`docs/realtime/broadcasting.md` sends notices after commit and calls them best-effort.
`docs/realtime/webhooks.md` stages an intent in the send transaction. Both match these
tiers only up to N02: a claim that commits `dispatched` before fan-out exists can still
lose a destination. The sweep of existing delivery rows does not recreate a row fan-out
never inserted.

## UX02 — disconnect, retry, recovery

| Step | Trace |
|:--|:--|
| Disconnect | In-flight notices are gone. The client does not treat the socket gap as a failed send |
| Retry | The send retries by the D08 client key. Realtime dedup is a separate id |
| Recovery | Reconnect replaces the scope from a snapshot, then applies only notices the snapshot does not already cover |

## UX06 — worker crash, transport down, retry, recovery

UX06 is a worker crash, an unavailable transport, a retry, and recovery.

| Step | Trace |
|:--|:--|
| Crash after the domain commit, before the caller is told | The receipt is `committed`. A retry observes it. No second message and no second delivery intent |
| Crash after a delivery claim, before every destination row exists | N02. Recovery creates the missing destination rows. It does not replay the domain mutation. Finding the work does not depend on a queue entry that was never written |
| Transport down | Attempts retry inside a bound, then `dead`. The caller can tell `dead` from `suppressed` and from "still retrying" |
| Recovery | A later worker continues the same intent. The receiver dedupes. The product does not promise the receiver applied the call once |

## Downstream obligations

| ID | Owner | Falsifiable evidence |
|:--|:--|:--|
| `OB-P01.4-CORE-WITHOUT-REALTIME` | P06.1 | Core-only send, read, and history with the realtime capability absent and with no broker process |
| `OB-P01.4-REALTIME-NEEDS-RECOVERY` | P06.5, P07.5 | Best-effort enabled, socket dropped, snapshot restores edit, delete, and membership. A build that enables realtime without that path fails |
| `OB-P01.4-CLAIM-WINDOW` | P06.2 | Crash after claim and before fan-out; crash after the first destination; no lost endpoint; no second domain mutation. N02 stays open until this passes |
| `OB-P01.4-THIN-EVENT` | P07.5 | Snapshot fields survive a later thin notice. Duplicate, delayed, and delete-before-create traces. N08 stays open until this passes |
| `OB-P01.4-SUPPRESS` | P06.4, P07.4 | Revoke before send of the attempt. Outcome is `suppressed`. A late event and a new snapshot do not restore the body. An attempt that already left is not described as unsent |

## Not chosen

No broker, no outbox schema, no lease design, no event JSON, no retention number, and
no exactly-once promise.
