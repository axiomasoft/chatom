# P10 operational evidence and authority contract

D25 row-level owners for workloads, signals, doctor, and operator actions. Query and projection matrices live in `projection-operations-matrix.md`. Archived-gate dispositions live in `legacy-load-gate-map.md`. No number in this file is a budget.

## Evidence classes

| ID | Class | Live from |
|:--|:--|:--|
| CLS-CORRECTNESS | E-CORRECTNESS | P03–P09 named rows |
| CLS-QUERY | E-QUERY | P10.2 |
| CLS-CONTENTION | E-CONTENTION | P10.2 |
| CLS-LOAD | E-LOAD | P10.2 |
| CLS-SIGNAL | E-SIGNAL | P10.3 |
| CLS-AUDIT | E-AUDIT | P10.3 |
| CLS-DOCTOR | E-DOCTOR | P10.3 |
| CLS-REPAIR | E-REPAIR | P10.4 |
| CLS-RESTORE | E-RESTORE | P10.4 |

A path may be observed under more than one class. The class of a failure is the class of the claim, not the class of the loudest dashboard.

## Critical paths

Current entry points after P03–P09. Archived `SC-*` are scenario names only until P10.2 binds a dataset.

| ID | Path | Entry | Profiles | Observable | Evidence | Archive |
|:--|:--|:--|:--|:--|:--|:--|
| OPS-SEND | `message.send` into one hot channel | PHP/HTTP send on the panel connection; channel row lock then position insert (D20) | L0–L2 | Commit outcome `created` / `replayed` / `conflict`; not broadcast arrival | E-CORRECTNESS + E-LOAD + E-CONTENTION | LOAD-01, LOAD-02, SC-06 |
| OPS-SEND-IDEM | Same actor, target, and client key under concurrency | Same as OPS-SEND | L0–L1 | One message row, one receipt, one delivery-intent id | E-CORRECTNESS (P04). Load may observe; it does not redefine the invariant | LOAD-13, SC-08 |
| OPS-HISTORY | Channel history first page and deep keyset | History repository; seek cursor is pagination, not a read mark | L0–L2 | Page contents and query count; no dup/skip at the page boundary under insert | E-QUERY + E-LOAD + E-CONTENTION | LOAD-04, LOAD-05, SC-01, SC-02 |
| OPS-CHANNEL-LIST | Actor channel list with unread badges | Channel list query; activity key is mutable | L1–L2 | Query count independent of message volume; dups forbidden; skips are the named cost | E-QUERY + E-LOAD | LOAD-06, LOAD-08, SC-05 |
| OPS-MEMBERSHIP | Membership page / roster | Membership repository; no unbounded pluck (CH-107) | L0–L2 | SQL plan and query count on a named membership cardinality | E-QUERY | CH-107 |
| OPS-EXT-VIEWER | Extension and viewer batch for a history page | Query owner batches; Resources do no I/O (A15) | L1–L2 | Query count vs page size and extension kinds | E-QUERY | A15 |
| OPS-FORUM-FEED | Forum hot/top feed | Forum rank key plus `channel_id`; live feed (D23 DATA-RANK) | L1–L2 | Plan and query count; correctness of the key is P08 | E-QUERY | A12/A13 |
| OPS-POLL | Poll vote / viewer tally | Poll companion; tally is a projection | L1 | Vote outcome `created` / `unchanged`; tally matches ballots | E-CORRECTNESS + E-QUERY | DATA-POLL |
| OPS-SEARCH | Channel or forum search | Search driver; core-only is null | L2, optional L1 | Plan of the declared driver statement | E-QUERY | PKG-SEARCH |
| OPS-RELAY | Delivery sweep | Due attempt rows; sweep owns retry (D21, S10) | L2 | Backlog size, lease expiry, no second identity | E-CORRECTNESS + E-LOAD | LOAD-10, LOAD-12, SC-07 |
| OPS-LEASE | Killed worker while leased | Lease token + CAS | L2 | Abandoned lease returns; CAS does not complete a stolen token | E-CORRECTNESS + E-CONTENTION | LOAD-11 |
| OPS-RECOVERY | Scoped snapshot replace/clear | Recovery DTO; checkpoint ≠ seek ≠ read mark | L1–L2 | `replace` or `clear`; revoked content stays absent | E-CORRECTNESS | P06 recovery |
| OPS-BROADCAST | Best-effort fan-out | Broadcast driver when enabled | L1–L2, never L0 | Received notices are observational. Loss/delay/dup/reorder are legal (D11) | E-LOAD observational only | LOAD-09, SC-04 |

## Signals

Units and dimensions for P10.3. The recorder contract is transport-neutral. Default implementation is no-op.

| ID | Signal | Unit | Allow labels | Deny | Notes |
|:--|:--|:--|:--|:--|:--|
| SIG-SEND-OUTCOME | Command completion | count | `operation` ∈ {`message.send`, `extension.act`, `other`}; `outcome` ∈ {`created`, `unchanged`, `replayed`, `conflict`, `rejected`} | panel, actor, channel, message, fingerprint | P04 `ReceiptDiagnostics` labels are the starting enum |
| SIG-OUTBOX-AGE | Age of due attempt rows | seconds, count | `outcome` of the attempt row | URL, secret, body, actor | Backlog = due rows (P06) |
| SIG-DELIVERY-ATTEMPT | Attempt terminal | count | `outcome` ∈ {`delivered`, `retryable`, `dead`, `suppressed`}; `failure_class` for suppression | body, URL, secret, actor, destination URL | `delivered` is local HTTP success, not receiver apply |
| SIG-DLQ | `dead` count | count | `failure_class` if bounded enum | payload | Alert, do not auto-redrive |
| SIG-PROJ-DRIFT | Detected projection mismatch | count | projection id (`PRJ-*` code as enum) | row ids, bodies | Detection is doctor/repair; not a write |
| SIG-RECOVERY-FAIL | Snapshot `version_mismatch` / `expired` / authz miss | count | `outcome` | checkpoint token, bodies | Token is not a metric label |
| SIG-CORR | Command → event → delivery | n/a | none on metrics | — | Correlation belongs in logs/traces/audit only |

Cardinality rule: a label value set must be a closed enum known at compile time. Dynamic context count (panels, actors, channels) is not an allowed unbounded dimension, even when the operator wants it.

Log and trace fields may carry redacted correlation (`event_id`, `delivery_id`, panel code if the operator allowlists a finite panel set). They still deny body, document, token, secret, and private `viewer.*`.

## Audit (A24)

| ID | Action | Actor ref | Target ref | Outcome | Deny |
|:--|:--|:--|:--|:--|:--|
| AUD-ROLE | Membership role change | Actor namespace/id | channel + target actor | transition outcome | body |
| AUD-REMOVE | Membership remove / channel delete | Actor namespace/id | channel + target | transition outcome | body |
| AUD-MODERATE | Forum hide/restore/accept | Actor namespace/id | channel + message | transition outcome | document |
| AUD-ENDPOINT | Endpoint create/disable/revoke/rescope | Actor namespace/id | endpoint id + revision | policy outcome | secret, raw URL path with userinfo |
| AUD-REPAIR | Projection apply | Operator actor | `PRJ-*` + panel + range digest | dry-run / applied / refused | source row bodies |
| AUD-REDRIVE | DLQ redrive attempt | Operator actor | attempt identity (`event_id` × destination revision) | delivered / suppressed / refused | payload |

Every mutating repair/redrive writes one of AUD-REPAIR or AUD-REDRIVE. Correlation on the audit row is the operator action id, not a metric label.

## Doctor (CH-301)

Read-only. Human text plus stable JSON. Zero writes. Secrets print as redacted.

| ID | Slice | Source | I/O | Machine codes |
|:--|:--|:--|:--|:--|
| DOC-CONFIG | Compiled definitions, unknown keys, capability posture | `ConfigurationDiagnostics` CAP-* (P03 CAP-004) | none | existing CAP-* |
| DOC-CONNECT | Panel connection resolvable, not `database.default` confusion | compiled panel connection names | connectivity probe allowed | new DOC-* codes in P10.3 |
| DOC-SCHEMA | Expected tables/indexes present for compiled capabilities | schema list | read catalog | missing/extra |
| DOC-INDEX | Declared operational indexes present | `QRY-*` index owners after P10.2 | read catalog | missing index |
| DOC-BACKLOG | Due / leased / dead / suppressed counts | attempt rows | aggregate read | counts only |
| DOC-DRIFT | Projection checksum vs source sample | `PRJ-*` owners | aggregate read | drift / ok |
| DOC-WORKER | Queue `retry_after` vs timeout, scheduler present when L2 delivery is compiled | config + process list if available | no secret env dumps | mismatch / absent |

Doctor never claims the process is healthy because Pest is green.

## Operator authority

| Action | Who | Required scope | Dry-run | Forbidden |
|:--|:--|:--|:--|:--|
| Doctor | Any operator | compiled panel or global read | n/a | writes, printing secrets |
| Projection repair | Explicit operator | panel + capability + finite range + digest | mandatory | source rewrite, cross-package table, silent apply, production auto |
| DLQ redrive | Explicit operator | named attempt identities | mandatory manifest | new identity, bypass `suppressed`, redrive of leased rows |
| Restore | Explicit operator | disposable database for P10.4; production restore is P12 | rehearsal first | hidden destructive `down()` |
| EXPLAIN ANALYZE | Harness | disposable environment (S31) | n/a | production ANALYZE as a gate |
| Change retry/TTL numbers | P10.2 measurement then a later D-record | named series | n/a | copying archive `base`/`cap` without a series |

## Consumed P03–P09 producer rows

Every consumed handoff row joins one D25 owner or an explicit out-of-scope disposition.

| Upstream | Joins |
|:--|:--|
| P03 CFG-001–003, CTX-*, STORE-*, SCOPE-* | Operational reads use the compiled panel connection (STORE-001). Not re-proved. Doctor uses DOC-CONFIG / DOC-CONNECT |
| P03 CAP-001–003, CAP-005 | Absence-safe reads stay E-CORRECTNESS. Optional-table queries stay off when disabled |
| P03 CAP-004 | DOC-CONFIG |
| P04 RCPT-NOT-* , prune does not delete receipts, labels `operation`/`outcome` | SIG-SEND-OUTCOME; receipts are source, not `PRJ-*` |
| P04 `idempotency.ttl` is not completion | No TTL budget in P10 |
| P05 PROJ-NOT-SOURCE and `PROJ-*` | `PRJ-*` in the projection matrix |
| P05 PROJ-POSITION / READ-WATERMARK | Repair must not renumber positions or move marks |
| P06 backlog, lease, `dead`/`suppressed`, prune must not delete leased work | OPS-RELAY, OPS-LEASE, SIG-*, REC-DLQ-REDRIVE |
| P06 INTENT-NOT-DELIVERY and related bans | SIG-DELIVERY-ATTEMPT does not mean entitled or applied |
| P06 no redrive/doctor/numeric retry in P06 | Those are this record; P06 did not ship them |
| P07 limit/cursor 422, 429 Retry-After, `chatom.*` errors | Not capacity SLOs. No cursor TTL or retry budget invented here |
| P07 TIME-NOT-ORDER | `occurred_at` is observability, not order |
| P08 DATA-CHANNEL denormalized counters | PRJ-MEMBER-COUNT, PRJ-ACTIVITY, PRJ-UNREAD |
| P08 DATA-POLL tally from ballots | PRJ-POLL-TALLY |
| P08 DATA-RANK / A13 | QRY-FORUM-FEED; no latency budget in P08 |
| P08 DATA-JSON / CH-208 | QRY owners record actual `json`/`tsvector` plans; no blanket JSONB |
| P08 MEDIA-PURGE waits on pending/leased delivery | Repair/purge remains P08/P10.4 with D21 |
| P08 COMP-ACT vote unchanged | E-CORRECTNESS; not a load gate |
| P09 PKG-*/TBL-*/ARTIFACT-MATRIX | Query/repair tooling uses table owners. Production monitoring is P10, not a packed-cell substitute |
| P09 `9afdff5` vs uncommitted extraction | L1/L2 evidence must name the artifact digest; HEAD alone is not `chatom-full` |

## What P10.2–P10.4 must not reopen

- Evidence-class split, L0/L1/L2 mapping, label allow/deny, doctor read-only, repair-vs-source, redrive identity, and archived-gate dispositions.
- P03–P09 semantics (positions, receipts, audience, package names).
- Mandatory exporter, panel-as-label, invented milliseconds, partitioning-in-v1, replica-routed traffic as a current workload.
