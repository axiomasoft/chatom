# P00.5 downstream inputs

Contract for P01 (product/compatibility decisions) and P02 (support/reproducers).
Cite `B-*` rows in `findings/P00/baseline-register.md`. Do not re-derive P00 from chat.

Bindings match the owning artifacts: product HEAD
`f87659ffcadb869dc8770ea1045f39c535e3c05c`; compatibility mode
`migration/deprecation`.

## How to consume

- P01 may choose product language and D-records. It may not treat empty tags as a free
  rename, invent aliases from this file, or treat docs-ahead core-split as already shipped.
- P02 may build harnesses and known-red reproducers. It may not create a second PostgreSQL
  CI job for C01, raise the library PHP floor because Pest 4 locked `^8.3`, or mark a
  static path as a runtime receipt.
- Unknown private consumers force conservative compatibility. That unknown does not block
  P00 close.

## P01 — product and compatibility inputs

| Input | Baseline | What P01 must do | Must not |
|:--|:--|:--|:--|
| D01 compact core + companions | `B-FINDING-C03`, `B-FINDING-N06`, `B-SURFACE-PD-CORE-SPLIT`, `B-PKG-php-core` | Affirm or revise the promised boundary using actual dependency/consumer evidence. Current core still ships webhooks/attachments/presence/search. | Keep everything in core “because it is already written”. |
| D02 compatibility mode | `findings/P00/compatibility-mode.md`, `B-FINDING-C05`, `B-FINDING-CH-202` | Consume `migration/deprecation`. Breaking change follows SemVer (`0.y+1.0` before 1.0). | Choose aliases or a breaking rewrite from an empty local tag list. Choose `zero-legacy` without the P00.3 reopen set. |
| D03 PHP/Laravel/DB | `B-SUPPORT-php-8.2`, `B-SUPPORT-laravel-11`, `B-SUPPORT-db-postgresql`, `B-SUPPORT-db-sqlite`, `B-SUPPORT-db-mysql`, `B-FINDING-N05`, `B-FINDING-C04` | PostgreSQL is the correctness DB; SQLite is the simple/test profile. Library floor stays `php ^8.2`. MySQL is not a support promise. | Let Pest 4 raise the runtime floor. Treat MySQL comments as a tested platform. |
| F01 isolation/trust | `B-FINDING-F01` → CH-001, CH-006, A08, A20, N06, N07, C06, C07 | Language for panel/context/authorization must not imply shared-table tenancy or ambient isolation. | Infer leakage from missing `where(panel)` on dedicated tables (C06). |
| F02 lifecycle/schema | `B-FINDING-F02` | Unknown keys, freeze/cacheability, optional attachment table (N11). | Require attachment table in core-only history. |
| F03 identity/replay | `B-FINDING-F03` | Command/fingerprint language used by P01.3. | Claim runtime uniqueness from P00. |
| F04 pipeline | `B-FINDING-F04` | Mandatory stages as a product rule; proof is P03.2. | Treat unrun composition tests as GREEN. |
| F05 durability | `B-FINDING-F05` | Connection identity (C06), delivery intent (C08), unique-violation (N01), outbox (N02/N07). | Require exactly-once network delivery. |
| F06 write/conflict | `B-FINDING-F06` | N01/N03/A04 as design constraints for replay. | Call them `confirmed-runtime`. |
| F07 order/read | `B-FINDING-F07` | Independent axes (N10); monotonic watermark (N04/CH-008). | Hide late-commit behind a stable `(created_at,id)` promise. |
| F08 delivery/events | `B-FINDING-F08` | C08 wording; N02/N08 client overwrite. | Equate one domain event with one fan-out. |
| F09 HTTP/error/event | `B-FINDING-F09` | Stable machine identity across surfaces (A03). | Freeze incidental current JSON as the contract. |
| F10 public snapshot | `B-FINDING-F10` | C02: policy exists; P02.4 builds the gate. | Treat missing CI as missing SemVer policy. |
| F11 package/schema | `B-FINDING-F11` | D01, N06, N09, N11, A02. | Assume lockstep `self.version` (PD-LOCKSTEP). |
| F12 security | `B-FINDING-F12` | Webhook/SSRF/HMAC/authorization as later proofs. | Close F12 in P01. |
| F13 operability | `B-FINDING-F13` | Budgets/repair remain P10. | Invent metrics in the canon. |
| F14 compatibility/docs | `B-FINDING-F14` | C01–C05, N05, N06, N09, CH-202. | Word empty tags as zero users. |
| UX01 | `B-FINDING-UX01` | Companion/core absence and attachment-table UX. | Treat N11 as already runtime-proved. |
| UX02 | `B-FINDING-UX02` | Replay, watermark, delivery-intent, thin-event overwrite. | Equate C08 with exactly-once fan-out. |
| UX03 | `B-FINDING-UX03` | Ambient context and panel isolation language (C06/C07). | Infer shared-table tenancy. |
| UX04 | `B-FINDING-UX04` | Membership races and forum/content surfaces. | Close forum semantics in P01. |
| UX05 | `B-FINDING-UX05` | Glossary freeze and architecture-gate UX. | Skip CH-201 language freeze. |
| UX06 | `B-FINDING-UX06` | Delivery diagnostics vs C08 intent uniqueness. | Promise exactly-once network delivery. |
| UX07 | `B-FINDING-UX07` | Naming/compat under C05; route/boolean/upgrade traces. | Free rename from empty tags. |
| N06 docs-ahead | `B-FINDING-N06` | Snapshot and core-split are described as present; they are not implemented gates/splits. | Redesign P01 as if the split already shipped. |
| N10 order axes | `B-FINDING-N10` | P01.4 must separate history vs read vs delivery. | Treat N10 as a confirmed bug. |
| C05 / CH-202 | `B-FINDING-C05`, `B-FINDING-CH-202` | Naming/compat under migration/deprecation. | Unconditional aliases. |
| Public surface census | `B-SURFACE-PS-*`, `B-SURFACE-EP-*`, `B-SURFACE-PD-*` | P01.5/P07 classify keep/rename/move/redesign/drop against this inventory. | Treat `@api` absence as an executed method list. |
| Archived freeze | `B-SURFACE-FZ-Q1`–`Q4` | Historical owner answers; not a current release contract. | Re-freeze TS clients under the 2026-07 PHP freeze. |

N01–N05, N07–N09, N11 are design constraints P01 must not contradict, but their reproducers
and repairs are not P01 work. Owners stay as in the obligation register.

## P02 — support and reproducer inputs

| Input | Baseline | What P02 must do | Must not |
|:--|:--|:--|:--|
| Support rows | `B-SUPPORT-php-8.*`, `B-SUPPORT-laravel-*`, `B-SUPPORT-db-*`, `B-SUPPORT-node-18-plus` | Evidence actual packed-consumer cells. Record absence as absence. | Invent a passing PHP 8.2 × Pest 4 cell from the current lock. |
| N05 matrix drift | `B-FINDING-N05` | `findings/P02/support-matrix.md`: PHP floor, tooling, actual Laravel version of each job. | Rewrite as “create PostgreSQL CI”. |
| C01 existing PG job | `B-FINDING-C01`, `B-SUPPORT-db-postgresql`, `B-SUPPORT-ci.test-postgres` | Extend the existing `test-postgres` job with real two-session races (P02.2/P02.3). | Add a duplicate Postgres workflow as the CH-303 close. |
| C04 MySQL | `B-FINDING-C04`, `B-SUPPORT-db-mysql` | Keep MySQL out of support until a dated evidenced row exists. | Promote comment-only portable SQL to a promise. |
| CH-303 concurrency | `B-FINDING-CH-303` | Known-red / later green on the existing PG job. | Treat job YAML as a race receipt. |
| N01–N04 reproducers | `B-FINDING-N01`–`N04` | Commit-bound two-session PG barriers; finite known-red policy. | Fix product code in P02. Mark static inspection as `confirmed-runtime`. |
| CH-001–CH-008 | `B-FINDING-CH-001`–`CH-008` | Where coverage requires a reproducer, bind it to HEAD `f87659f`. | Mix later product fixes into the reproducer item. |
| C02 snapshot gate | `B-FINDING-C02`, `B-SURFACE-PS-SNAPSHOT`, `B-SURFACE-PD-SNAPSHOT`, `B-FINDING-CH-302` | P02.4: generator, golden file, CI. Distinguish spec vs gate. | Treat `api-snapshot.md` as an implemented check. |
| A23 / A25 | `B-FINDING-A23`, `B-FINDING-A25` | Gate sensitivity and safety-net before rename. | Mutation-test the whole tree as a P02.1 support row. |
| Client CI gap | `B-SUPPORT-clients-scripts`, `B-PKG-js-*` | Record that npm test/typecheck/e2e have no CI job. | Claim TS packages are CI-green. |
| No executed P00 suite | all `B-SUPPORT-*` | P02 supplies the first executed evidence class. | Cite P00 source inspection as a passing Pest run. |

## Open questions

Generated `open-questions.md` is empty (no v2 decision-log rows). Residual P00 questions:

| ID | Question | Recommendation | Owner | Evidence needed | Blocking force |
|:--|:--|:--|:--|:--|:--|
| OQ-P00-01 | Do private consumer installs exist? | Keep `migration/deprecation`. Do not infer zero users. | P00.3 reopen / owner message after this finding | Dated owner confirmation of no private installs **and** authenticated empty GitHub releases/packages **and** continued registry not-found (see compatibility-mode Reopen) | Does **not** block P00 close. Blocks `zero-legacy` and free public rename. |
| OQ-P00-02 | What is the authenticated GitHub release/Packages list? | Treat 404/401 as `inaccessible`. | P00.3 reopen or P12 publication prep | Authenticated HTTP 200 lists | Does **not** block P00. Blocks claiming “no GitHub package exists”. |
| OQ-P00-03 | Is the compact-core split the product boundary? | Default: keep D01 (bring code to `core-boundary.md`) unless P01 records contrary consumer evidence. | P01.2 / D01 / P09.1 | Dependency and consumer evidence; not “already written” | Blocks P09 package moves if undecided at P01.6. Does **not** block P00. |
| OQ-P00-04 | json vs jsonb for documented columns? | Keep N09 as documentation-drift until P08.1 decides type + docs parity. | P08.1 | Schema/docs/grammar decision | Does **not** block P00 or P01 canon. |
| OQ-P00-05 | Global outbox vs panel-scoped delivery (N07)? | Leave as hypothesis. Do not encode a product rule in P00. | P06.1 + P03.3 | Named connection vs trusted global endpoints | Does **not** block P00. Blocks P06 close. |
| OQ-P00-06 | Are N01–N04 runtime-true on PostgreSQL 16? | Treat as `confirmed-static` until P02.3 executed traces. | P02.2/P02.3 | Two-session barriers on existing `test-postgres` | Does **not** block P00. Blocks calling them `confirmed-runtime`. |
| OQ-P00-07 | Facade `PinService` vs Typing/Presence proxies? | Inventory contradiction PD-FACADE-LIST stands. Classify in public-surface work. | P07.1 / P09.1 | Keep/rename/drop against SemVer policy | Does **not** block P00. |
| OQ-P00-08 | PHP 8.2 CI cell vs Pest 4 lock? | Keep declared floor `^8.2`; record the cell as incompatible with the current lock until P02.1. | P02.1 | Packed install receipts per matrix cell | Does **not** block P00. Blocks advertising 8.2 as currently tested. |

## Residual risks (not contradictions)

- External Packagist/npm identities are `no-public-record`; GitHub packages/releases `inaccessible`.
- `@chatom/react` and `@chatom/widget` have weak in-repo consumption.
- Poll/voice PHP packages have no HTTP route files.
- Widget `exports` point at uncommitted `dist/`.
- No `UPGRADING.md`; no api-surface snapshot file.
- Host PHP 8.4.1 is not a support combination by itself.

## Coverage vs this contract

| Family | P01 | P02 |
|:--|:--|:--|
| D01–D03 | all three | D03 support cells; D02 only as constraint (no mode change) |
| F01–F14 | all mapped above | F05/F06/F10/F14 via N01–N05, C01, C02, CH-303 |
| UX01–UX07 | P01.5 traces | UX02 via N04 reproducers; others not P02 design |
| N01–N11 | must not contradict; N06/N10 decided in P01 | N01–N05, N01–N04 reproducers; N07–N11 owned later |
| C01–C08 | C03/C05 as canon constraints | C01/C02/C04 as harness/gate/support; C06–C08 proof stays P03/P06 |

C06 remains P03.3 connection-identity. C07 remains P03.2 context isolation.
C08 remains P06.1–P06.2 delivery-intent / fan-out. P00 keeps the correction census.
