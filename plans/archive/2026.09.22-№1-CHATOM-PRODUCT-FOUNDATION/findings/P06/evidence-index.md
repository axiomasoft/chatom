# P06 evidence index

Row-addressable index of P06.1–P06.5. Owners are linked. Logs are not copied.
A later phase may rely only on the status in this file.

Environment for SQLite rows is the package Pest suite on commit
`4d304908e0a9dda2ce48c454df3850c9216a1214` (worktree HEAD at index time).
PostgreSQL crash and lease rows stay owned by the named
`tests/Feature/Evidence/Postgres*` proofs on isolated `chatom_test`.
The regression ledger `product_commit` in
`tests/Regression/known-failures.json` is still
`06daef90713236b67ef60731bfb73954d2353f62`. This index does not move that pin.

Live webhook event names are `WebhookEvent` cases (`message.created`,
`message.updated`, `message.read`, …). D21 family labels (`message.sent`,
`message.edited`, `messages.read`) are the same families. P07 owns public
spelling.

## Event families

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| EVENT-MESSAGE | green | `findings/P06/delivery-recovery-contract.md` | SQLite + pgsql fan-out | `message.created` / `updated` / `deleted` share one intent seam when webhooks are on | A broadcast is acceptance |
| EVENT-CHANNEL | green | `findings/P06/delivery-recovery-contract.md` | same seam | Channel create/update/archive use the same F0–F4 / A0–A5 machines | Panel-global order |
| EVENT-MEMBER | green | `findings/P06/delivery-recovery-contract.md` | same seam | Member add/remove/role_changed have one id per committed transition | Membership order is message position |
| EVENT-READ | green | `findings/P06/delivery-recovery-contract.md` | same seam | `message.read` is a mark-advance fact | The mark is a sync cursor |
| EVENT-REACT-PIN | green | `findings/P06/delivery-recovery-contract.md` | same seam | Reaction and pin desired-state transitions share the seam | Row order is a log |
| EVENT-EXTENSION | green | `findings/P06/delivery-recovery-contract.md` | same seam | `extension.updated` is one child change | Replay emits a second intent |
| EVENT-FORUM | specified | `findings/P06/delivery-recovery-contract.md` | companion | Forum hide/restore writes a core intent only if that capability is on | Companion writes the core outbox |
| EVENT-EPHEMERAL | green | `findings/P06/delivery-recovery-contract.md` | none | `presence.*` / `typing.*` have no intent | Reconnect restores typing |
| EVENT-SENDING | green | `findings/P06/delivery-recovery-contract.md` | none | `message.sending` is not a delivery family | In-process state is recovered |

## Fan-out

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| FANOUT-TX | green | `findings/P06/intent-fanout.md` | SQLite + pgsql | Intent and destination rows share the panel transaction | `dispatched` before rows is this contract |
| FANOUT-ID | green | `findings/P06/intent-fanout.md` | pgsql unique | Identity is event id × `endpointId:revision` | A second stage of the same event id inserts another intent |
| FANOUT-EMPTY | green | `findings/P06/intent-fanout.md` | SQLite | No eligible endpoint settles the intent | Empty audience stays pending |
| FANOUT-SCOPE | green | `findings/P06/intent-fanout.md` | SQLite | Cross-connection storage is skipped unless `allow_cross_scope` | Default connection is the panel |
| FANOUT-WAKE | green | `findings/P06/intent-fanout.md` | SQLite | `DeliverWebhook` is enqueued only after commit | Enqueue is the durable record |
| FANOUT-SKIP | green | `decisions/D21.md` | pgsql | `SKIP LOCKED` avoids worker blocking | Skip-locked is order or exactly-once |

## Attempts

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| DELIVERY-LEASE | green | `findings/P06/delivery-attempts.md` | SQLite + pgsql | Claim writes a fresh token; HTTP runs outside the lock | The lease cancels the receiver |
| DELIVERY-CAS | green | `findings/P06/delivery-attempts.md` | pgsql | Success/retry/dead CAS on id + `leased` + token | A stale token overwrites a new claim |
| DELIVERY-RETRY | green | `findings/P06/delivery-attempts.md` | SQLite | Relay sweep is the only retry owner | A job release is the retry ledger |
| DELIVERY-DEAD | green | `findings/P06/delivery-attempts.md` | SQLite | Policy-exhausted attempts are `dead` | `dead` is exactly-once failure |
| DELIVERY-SUPPRESS | green | `findings/P06/endpoint-security.md` | SQLite | `suppressed` is terminal and not a transport failure | Suppression unsend bytes already left |
| DELIVERY-LEASE-CFG | green | `findings/P06/delivery-attempts.md` | any | `lease_seconds` must exceed `timeout` | A short lease is valid |

## Endpoints

| Row | Status | Owner | May rely on | Must not infer |
|:--|:--|:--|:--|:--|
| ENDPOINT-AUDIENCE | green | `findings/P06/endpoint-security.md` | Recheck enabled/scope/revision/subscription before HTTP | Stored payload is perpetual permission |
| ENDPOINT-SCOPE | green | `findings/P06/endpoint-security.md` | Scopes are `storage`, `panel`, `trusted_global`; trusted-global needs a finite panel allowlist | A viewer membership authorizes an integration |
| ENDPOINT-REVISION | green | `findings/P06/endpoint-security.md` | URL/secret/audience change is a new revision; old rows are not retargeted | Disable recalls delivered bytes |

## Signature and egress

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| SEC-HMAC | green | `findings/P06/endpoint-security.md` | unit + feature | v1 HMAC covers version marker, key version, timestamp, delivery id, event id, destination revision, exact body | HMAC of body alone verifies. D21's four-field floor is the live canonical |
| SEC-REPLAY | green | `findings/P06/endpoint-security.md` | unit | Wrong/expired timestamp, seen delivery id, and wrong key fail | P06 chose the public replay-window duration |
| SEC-SECRET | green | `findings/P06/endpoint-security.md` | feature | Secrets are encrypted and hidden; previous secret dies at `previous_secret_expires_at` | Viewer-private keys ride `data_allowlist` |
| SEC-EGRESS | green | `findings/P06/endpoint-security.md` | feature, no socket | DNS-injected HTTPS-only egress; private/reserved/mixed/rebinding/userinfo/non-443 denied unless trusted-private | A SQLite pass is a live DNS proof |
| SEC-REDIRECT | green | `findings/P06/endpoint-security.md` | feature, no socket | Redirects are not auto-followed; each hop is rechecked; hop limit suppresses | Redirect success is delivery |

Current header names (`X-Chatom-Signature` and companions) are transport. P07 owns the public envelope.

## Recovery

| Row | Status | Owner | Environment | May rely on | Must not infer |
|:--|:--|:--|:--|:--|:--|
| RECOVERY-REPLACE | green | `findings/P06/realtime-recovery.md` | SQLite | `disposition=replace` installs the scoped snapshot | A socket event is the snapshot |
| RECOVERY-CLEAR | green | `findings/P06/realtime-recovery.md` | SQLite | `clear` drops revoked, missing, or foreign-panel local state | Clear unsends a webhook |
| RECOVERY-FIELDS | green | `findings/P06/realtime-recovery.md` | SQLite | `checkpoint`, `history_continuation`, and `last_read_position` are distinct | Seek cursor or read mark is the checkpoint |
| RECOVERY-RACE | green | `findings/P06/realtime-recovery.md` | SQLite traces | Subscribe, buffer, snapshot, then apply only newer buffered notices | An older edit restores a tombstone |
| RECOVERY-CORE | green | `findings/P06/realtime-recovery.md` | SQLite | Empty capability map still returns a snapshot | Recovery requires the delivery companion |

## Obligations

| Row | Obligation | Status | Environment | Owner | Must not infer |
|:--|:--|:--|:--|:--|:--|
| N02 | REG-N02 | green in P06.2 product evidence; ledger still `known-red` | pgsql | `tests/Feature/Evidence/PostgresOutboxFanoutCrashTest.php` | Ledger `known-red` is the live fan-out. SQLite abort is the crash window |
| N07 | coverage N07 | green | SQLite | P06.2 skip + P06.4 trusted-global allowlist | A shared default-connection outbox is the intent |
| CH-106 | coverage CH-106 | green | pgsql | P06.2 fan-out crash + P06.3 `PostgresDeliveryLeaseRaceTest` | SQLite is the two-session crash table |
| CH-002 | REG-CH-002 | green | any | P06.2 replay of the same event id | A second intent is allowed on replay |
| CH-005 | REG-CH-005 | green | any | P03.3 + P06.2 panel connection | App default connection owns webhook rows |
| CH-303 | harness | green for named P06 races | pgsql | P02 harness + the two `Postgres*` files above | Package SQLite green is those races |
| CH-306 | diagnostics | contract | — | P10 owns countable `dead`/`suppressed` without body or secret labels | A doctor command exists in P06 |
| A05 | coverage A05 | green | SQLite | Same as N07 | Cross-scope without allowlist is eligible |
| A07 | coverage A07 | green | this index | Durable `WebhookEvent` cases share F0–F4 and A0–A5; no new framework | Forum/presence need a second intent table |
| A16 | coverage A16 | green | SQLite, no socket | P06.4 private address and private redirect | Live HTTP is the SSRF proof |
| A18 | coverage A18 | green | unit + feature | P06.4 signature negatives and suppression-before-send | A body-only MAC verifies |

## Decisions

| Decision | Agreement |
|:--|:--|
| D11 | Core-only, best-effort realtime (only with snapshot), durable at-least-once. No external exactly-once. `EVENT-EPHEMERAL`, `RECOVERY-*` |
| D12 | Command authz commits the mutation. Later rights suppress unsent attempts. Bytes already sent are not recalled. `ENDPOINT-AUDIENCE`, `DELIVERY-SUPPRESS` |
| D21 | Same-connection fan-out then at-least-once attempts. Database row is due work. `FANOUT-*`, `DELIVERY-*` |
| P00 compatibility | Mode stays `migration/deprecation`. Additive webhook/recovery behaviour. No broker. Live table names are not renamed here |

## P06.1–P06.5 deliverables

| Item | Status | Primary evidence |
|:--|:--|:--|
| P06.1 | green | `delivery-recovery-contract.md`, D21, `research/P06-source-register.md` |
| P06.2 | green | `intent-fanout.md`, N02/N07/CH-106 product proofs |
| P06.3 | green | `delivery-attempts.md`, lease CAS |
| P06.4 | green | `endpoint-security.md`, A16/A18 |
| P06.5 | green | `realtime-recovery.md` |

## Freshness

Re-run the named test file after a change to that row's code. Re-run the
PostgreSQL file before claiming CH-303 for that crash or lease family. Do not
treat ledger `product_commit` as this worktree's HEAD. Promoting REG-N02 out of
the ledger is not a P06.6 write.

## Not hidden

REG-N02 remains `known-red` in the frozen ledger even though P06.2 product
evidence is green. Retry count, backoff, retention TTL, and replay-window length
are unchosen. Lock-wait budget is unmeasured. Public header names and recovery
HTTP spelling stay with P07. Independent audit A05 (after P06–P07) is not this
phase close. No red P06 crash or security acceptance row is recorded here as a
limitation.
