# P06 downstream delivery, security, and recovery contract

What P07/P09/P10/P12 may rely on from P06, and what they must not infer.
Row detail stays in `findings/P06/evidence-index.md`.

Change control: a different product meaning needs a decision and a delta row here.

## Must not infer

| Row | False reading | Actual guarantee |
|:--|:--|:--|
| INTENT-NOT-DELIVERY | A committed intent was delivered | Commit stores one attempt per eligible destination revision. Local `delivered` is this process observing HTTP success |
| ENQUEUE-NOT-LIVE | A queue job or `afterCommit` dispatch means the work exists | The database due row is the work. Lost enqueue is recovered by the sweep |
| LEASE-NOT-CANCEL | A lease token stops the receiver | The token fences local completion. Duplicate HTTP acceptance is allowed |
| SKIP-NOT-ORDER | `SKIP LOCKED` is delivery order | Skip-locked only avoids blocking. It is not order or exactly-once |
| DELIVERED-NOT-AUTHZ | `delivered` means the current viewer may see the body | Audience is rechecked before send. Later rights do not unsend bytes |
| PAYLOAD-NOT-PERM | A stored payload or receipt authorizes the next attempt | Current endpoint policy and viewer rights are checked at send and at snapshot time |
| CURSOR-NOT-CHECKPOINT | History seek or `last_read_position` is reconnect | Recovery checkpoint is `chatom-recovery.v1.{panel}.{channel}.{unix}` |
| SNAPSHOT-NOT-LOG | The snapshot is an incremental event log | `disposition=replace` or `clear`. Notices older than the boundary are ignored |
| SQLITE-NOT-PG | Package SQLite green is the crash table | CH-303 for P06 is `PostgresOutboxFanoutCrashTest` and `PostgresDeliveryLeaseRaceTest` |
| LEDGER-NOT-HEAD | REG-N02 `known-red` is the live fan-out | P06.2 product evidence is green. The ledger pin is still `06daef9` |

## Identities and outcomes

| Kind | Identity | Terminal local outcomes |
|:--|:--|:--|
| Event / intent | One id for the committed fact (`event_id`) | Fan-out: `absent`, `open`, `fanned`, `committed`/`settled` |
| Destination attempt | `event_id` × destination revision (`endpointId:revision`) | `pending`, `leased`, retryable, `delivered`, `dead`, `suppressed` |
| Endpoint | Revision of URL + secret id + audience | Disable/revoke/rescope suppress pending rows; they do not retarget them |
| Recovery | Opaque checkpoint for that panel/channel snapshot | `replace` or `clear`; `version_mismatch` / `expired` still replace |

Suppression `failure_class` values are the `SuppressionReason` cases. They are
not transport errors and do not advance the attempt counter.

## P07 — HTTP, events, TypeScript

May rely on: family matrix and live `WebhookEvent` names; v1 HMAC canonical bytes;
recovery DTO fields `checkpoint`, `history_continuation`, `viewer.last_read_position`;
`replace`/`clear`; suppression before send; at-least-once duplicates.

Must not infer: public header names, routes, JSON envelope, or TypeScript mapping
(P07.3–P07.5). A socket notice is not the snapshot. A late notice must not restore
a body the snapshot omitted. HMAC v1 is the byte contract; P07 may rename headers.

## P09 — extraction

May rely on: delivery code remaining in `packages/core` until P09 moves it.
Intent/attempt/signature/egress/recovery seams are the extraction units.

Must not infer: P06 already extracted a delivery package. Companion forum tables
may write the core outbox.

## P10 — operations

May rely on: backlog = due attempt rows; lease token + expiry; sweep as retry
owner; `dead` and `suppressed` as countable terminals; prune must not delete
active leased work. Labels may be outcome and `failure_class`, not body, URL,
secret, or actor id (CH-306).

Must not infer: a redrive command, doctor UI, numeric retry/TTL budget, or
lock-wait SLO ships in P06. Redrive may not invent a second identity.

## P12 — release

May rely on: this index, the bans above, D11/D12/D21, and
`migration/deprecation`. Crash/security proofs are the named files and commit
`4d304908e0a9dda2ce48c454df3850c9216a1214`.

Must not infer: the pre-D21 `dispatched`-before-fan-out relay is this contract;
REG-N02 ledger `known-red` without reading P06.2; SQLite is PostgreSQL crash
proof; exactly-once external delivery.

## Event intent versus notice

P07 may treat a durable family notice as best-effort only when snapshot recovery
for that scope works. Core-only emits neither intent nor notice. Presence and
typing are not recovered.

## Rerun

| Proof | Rerun when |
|:--|:--|
| `tests/Feature/EventIntentFanoutTest.php` | Fan-out / unique identity / empty audience change |
| `tests/Feature/Evidence/PostgresOutboxFanoutCrashTest.php` | Claim/fan-out crash window (`DB_CONNECTION=pgsql`) |
| `tests/Feature/DeliveryAttemptTest.php`, `PostgresDeliveryLeaseRaceTest.php` | Lease/CAS/retry owner |
| `tests/Feature/WebhookEndpointSecurityTest.php`, `tests/Unit/WebhookSigningProtocolTest.php` | Audience, HMAC, egress |
| `tests/Feature/RecoverySnapshotTest.php`, `RecoveryAuthorizationTest.php`, `RealtimeRecoveryTraceTest.php` | Snapshot, clear, race |
| REG-N02 ledger | Promote only by editing `known-failures.json` in an item that owns that file |
