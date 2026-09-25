# Archived LOAD-* / LG-* disposition map

Source: `plans/archive/2026.07.26-CHATOM-API-FREEZE/root/load-testing.md`. D18: those rows are candidates. D25: each row has one adopt / amend / retire / defer verdict. Numbers stay absent until P10.2 pins environment, workload, and rationale.

Disposition meaning:

- **adopt** — keep the claim, remap to a current entry point, and revalidate in P10.2. Relative formula may be used after a baseline exists.
- **amend** — keep the intent, change owner, profile, observable, or gate strength to match P03–P09.
- **retire** — not a P10 load/ops gate. Correctness or static review already has another owner, or the archived package name/path is gone.
- **defer** — still a possible later decision; not a current P10.2 obligation and not a v1 product promise.

Archive LP-0/1/2 map to current L0/L1/L2 in D25. Archived package names (`chatom-webhooks`, six-table core) are not current (D24).

## LOAD-*

| ID | Archive claim | Current entry | Profile | Dataset | Concurrency | Observable | Gate strength | Disposition | Owner |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| LOAD-01 | Send commit tail on one empty hot channel | OPS-SEND | L0, L1 | P10.2 seed; empty-table run is not sufficient alone | open arrival into one channel | send commit latency | L0/L1 E-LOAD after baseline | **adopt** | OPS-SEND |
| LOAD-02 | Same on a hot channel with history and members | OPS-SEND | L1 | populated hot channel | same | send commit latency | L1 E-LOAD after baseline | **adopt** | OPS-SEND |
| LOAD-03 | Tail worse than threshold moves denormalized last-message off the hot path and forces L1 | OPS-SEND + PRJ-ACTIVITY | L0 | same as LOAD-01 | same | send commit tail | not an automatic infrastructure promotion | **amend** | OPS-SEND. S13/DEN-01/DEN-02 are archive. Current writer is D20 channel lock. A bad tail is a P10.2 finding plus a new D-record if the writer must move. It does not silently raise L0 to L1 |
| LOAD-04 | History keyset neither dups nor skips at the page boundary under inserts | OPS-HISTORY / QRY-HISTORY-FIRST | L0, L1 | three size classes | inserts during page | page membership | L0/L1 E-LOAD + E-CONTENTION | **adopt** | QRY-HISTORY-FIRST |
| LOAD-05 | Deep history page time does not grow the way offset does | OPS-HISTORY / QRY-HISTORY-DEEP | L0, L1 | deep channel | background send | page time slope vs depth | L0/L1 E-LOAD | **adopt** | QRY-HISTORY-DEEP |
| LOAD-06 | Channel-list mutable key: no dups; skips are visible | OPS-CHANNEL-LIST | L1 | actor with ≥100 memberships | activity updates during scan | list dups/skips | L1 E-LOAD | **adopt** | QRY-CHANNEL-LIST |
| LOAD-07 | ID-strategy cost on each of three branches | QRY-ID-STRATEGY | L2 | same shape on `uuid7`, `ulid`, `bigint` | send+history mix | plan and page time per strategy | not a default-ID gate | **adopt** | QRY-ID-STRATEGY. Comparison is input to a later D-record, as the archive already said |
| LOAD-08 | Unread badges: query count independent of message volume | OPS-CHANNEL-LIST | L1 | ≥100 memberships, large histories | none required | query count | L1 E-QUERY (subject is count, not ms) | **adopt** | QRY-UNREAD |
| LOAD-09 | Broadcast fan-out throughput and no lost frames | OPS-BROADCAST | L1, L2 | hot channel subscribers | closed VU for hold, not rate | received notices | observational | **amend** | OPS-BROADCAST. D11: loss/dup/delay/reorder are legal. Not a durable SLO. Does not apply to L0 |
| LOAD-10 | Relay lag, queue size, no double delivery with tick+worker | OPS-RELAY | L2 | due rows nonempty | tick + worker together | lag, backlog, duplicate attempts | lag is L2 E-LOAD known-limitation; duplicates are E-CORRECTNESS | **amend** | OPS-RELAY. Duplicate HTTP accept remains allowed (D21); duplicate attempt completion is not |
| LOAD-11 | Killed worker: lease returns; CAS does not double-complete | OPS-LEASE | L2 | leased row | kill + second worker | lease return, CAS | E-CORRECTNESS always blocks | **adopt** | OPS-LEASE |
| LOAD-12 | Input to calibrate retry base/cap/max_attempts and tick | OPS-RELAY | L2 | same as LOAD-10 | none | attempt age distribution | not a gate | **adopt** | OPS-RETRY-CAL. Numbers still P10.2. S10: worker timeout vs `retry_after` is DOC-WORKER, not this calibration |
| LOAD-13 | Concurrent same `client_message_id` stays one row | OPS-SEND-IDEM | L0, L1 | one actor/channel | concurrent same key | one row, one id | E-CORRECTNESS (P04) | **retire** as load gate | OPS-SEND-IDEM may still be observed under load; a miss is a P04 defect |
| LOAD-14 | Partial index on `deleted_at is null` helps history | QRY-HISTORY-* | L2 | three schema variants | none | EXPLAIN + page time | not a current index | **defer** | P10.2 may measure as a hypothesis. P10.1 does not add the index |
| LOAD-15 | Partitioned schema control run | none | L2 | n/a | n/a | n/a | none | **defer** | v1 does not ship partitioning. Needs a new D-record |
| LOAD-16 | Numeric L2 promotion threshold from volume/vacuum/degradation | QRY-HISTORY-DEEP | L2 | deep history | none | slope, table size, vacuum time | not a threshold | **defer** | Observers may be recorded in P10.2 reports. The promotion rule needs a later D-record |
| LOAD-17 | Partitionability of PK/uniques and child tables without FK | none | n/a | n/a | n/a | static review | not load | **retire** | Schema/upgrade ownership is P09. Partitioning remains deferred |
| LOAD-18 | Reads do not depend on a same-transaction write (replica-safe) | QRY-*-REPLICA | n/a | n/a | n/a | statement property | not load | **amend** | QRY replica-safe flag. Static. Replica-routed traffic is not a current workload (archive 3.13) |

## LG-*

Relative formula from the archive, when adopted: upper-tail threshold = median of the named baseline × 1.5; throughput floor = median ÷ 1.5. Absolute caps and practice percentages are **not** current gates.

| ID | Archive metric | Profiles | Archive strength | Current observable | Disposition | Notes |
|:--|:--|:--|:--|:--|:--|:--|
| LG-01 | Send REST latency | LP-0/1 release-block | MET-01, cap 10 ms | OPS-SEND HTTP/PHP completion, not WS | **amend** | Adopt relative formula after baseline. Drop 10 ms cap until a series exists. L0 has no REST-only requirement: PHP send is a valid entry |
| LG-02 | Hot-channel send tail | LP-0/1 release-block + S13 rewrite | MET-02, cap 10 ms | OPS-SEND commit tail | **amend** | Adopt relative formula. Drop automatic DEN-01 rewrite (see LOAD-03) |
| LG-03 | Latency to subscriber | LP-1 release-block | MET-03, cap 10 ms | OPS-BROADCAST | **amend** | Best-effort only. Zero received frames invalidates the run, as the archive said, and does not make L0 fail |
| LG-04 | First history page | LP-0/1 release-block | MET-04 per size class | QRY-HISTORY-FIRST | **amend** | Adopt relative formula per size class. EXPLAIN is diagnosis, not the gate (archive 5.10), until P10.2 binds E-QUERY separately |
| LG-05 | First history page | LP-2 known-limitation | MET-04 | QRY-HISTORY-FIRST | **adopt** | L2 E-LOAD known-limitation |
| LG-06 | Deep keyset time and non-positive depth slope | LP-0/1 release-block | MET-05 | QRY-HISTORY-DEEP | **amend** | Adopt relative formula + slope sign. Drop absolute ms |
| LG-07 | Deep keyset | LP-2 known-limitation | MET-05 | QRY-HISTORY-DEEP | **adopt** | Also an observer for deferred LOAD-16, not the threshold |
| LG-08 | Channel list + badge query count | LP-1 release-block | MET-06 + count, cap 10 ms | QRY-CHANNEL-LIST, QRY-UNREAD | **amend** | Query count is the subject (CH-107/LOAD-08). Time formula is secondary after baseline. Drop 10 ms cap |
| LG-09 | Channel list | LP-2 known-limitation | MET-06 | same | **adopt** | L2 known-limitation |
| LG-10 | Relay lag to external system | LP-2 known-limitation | MET-07, cap 100 ms, 250 ms poll | OPS-RELAY | **amend** | Adopt relative formula. Drop 100 ms cap. Poll resolution remains a measurement limit, not a budget |
| LG-11 | Duplicate delivery share = 0 | LP-2 but release-block | MET-09 | OPS-LEASE / OPS-RELAY | **amend** | E-CORRECTNESS, all profiles that run delivery. Not a percentile. Duplicate HTTP accept is still allowed |
| LG-12 | REST error share ≈ 1% | LP-0/1 release-block | practice, not a series | OPS-SEND errors | **defer** | No series, practice origin. P10.2 may propose a rate from a named run; until then not a gate |
| LG-13 | REST error share | LP-2 known-limitation | same 1% | same | **defer** | Same as LG-12 |
| LG-14 | WebSocket upgrade | LP-1 release-block | MET-11, cap 10 ms | OPS-BROADCAST | **amend** | Optional when broadcast is on. Warm-up vs steady-state stay separate. Drop 10 ms cap. Not L0 |
| LG-15 | WebSocket upgrade | LP-2 known-limitation | MET-11 | same | **adopt** | L2 known-limitation; stand limits belong in the ENV pin |
| LG-16 | Send/receive throughput floor | LP-0/1 release-block | MET-13 | OPS-SEND + OPS-BROADCAST | **amend** | Adopt relative floor for send. Receive fan-out is observational (D11). L0 has no receive |
| LG-17 | Throughput | LP-2 known-limitation | MET-13 | same | **adopt** | L2 known-limitation |
| LG-18 | Idempotent retry returns existing = 100% | LP-0/1 release-block | contract | OPS-SEND-IDEM | **retire** as load gate | P04 invariant. Observing it under load is allowed |
| LG-19 | Lost broadcast frames ≈ 1% | LP-1 release-block | practice | OPS-BROADCAST | **amend** | Not a durable SLO. Practice 1% is not a number with rationale. Zero-receive run is invalid, not green |
| LG-20 | Lost frames | LP-2 known-limitation | same 1% | same | **amend** | Observational L2 known-limitation |

## Formula and strength rules for P10.2

1. Revalidate every **adopt**/**amend** row with current entry, profile, dataset, concurrency, observable, and strength from the tables above.
2. Do not copy archive milliseconds or the 1% practice rates into a budget row.
3. Do not infer correctness from a green load tail.
4. Do not treat an L2 known-limitation miss as a release blocker, except E-CORRECTNESS rows (LG-11, OPS-SEND-IDEM, lease CAS).
5. `ENV-*` / `DS-*` / `SC-*` / `MET-*` / `THR-*` identifiers stay archive names. P10.2 minting of run IDs starts a new series bound to a commit and artifact digest.

## Coverage

LOAD-01–LOAD-18: 18 rows, each one disposition. LG-01–LG-20: 20 rows, each one disposition. No archived blocking gate remains an implicit current SLO.
