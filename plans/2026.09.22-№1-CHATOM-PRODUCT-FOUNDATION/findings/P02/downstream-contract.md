# P02 downstream contract

Finite evidence inputs for P03–P07, P09, and P12. Row detail lives in
`findings/P02/evidence-index.md` and linked artifacts — do not reinterpret logs here.

Change control: new meaning → new decision + delta here; do not rewrite historical rows.

## P03 — operation context, compile, isolation

Required IDs: `REG-CH-001`, `REG-CH-004`, `REG-CH-005`, `REG-CH-006`, `GATE-PEST-PG`, `INF-02`.

| ID | Required proof | Forbidden assumption | Rerun / promotion |
|:--|:--|:--|:--|
| `P02→P03-CTX` | Nested send container isolation | SQLite unit test alone closes CH-001 | Reproduce REG-CH-001 on Postgres profile; promote to green assertion |
| `P02→P03-CONN` | Named connection on pipeline | Default `DB::transaction()` is sufficient | REG-CH-005 promotion with connection-aware test |
| `P02→P03-PANEL` | Second shared-table panel fails closed | Config-only check | REG-CH-006 scenario |

## P04 — idempotency and receipts

Required IDs: `REG-N01`, `REG-N03`, `REG-CH-002`, `REG-CH-003`, `GATE-REGRESSION`, `INF-04`.

| ID | Required proof | Forbidden assumption | Rerun |
|:--|:--|:--|:--|
| `P02→P04-IDEM` | Same-key replay semantics | CH-002 green proves concurrent unique handling | `bash scripts/test-regression-baseline.sh` on HEAD |
| `P02→P04-N03` | Extension cache rollback | Known-red is accepted | Promote REG-N03 with owner item |
| `P02→P04-N01` | Savepoint / aborted txn path | SQLite simulates N01 | Postgres REG-N01 only |

## P05 — membership, read positions

Required IDs: `REG-N04`, `REG-CH-007`, `REG-CH-008`, `GATE-PEST-PG`.

| ID | Required proof | Forbidden assumption | Rerun |
|:--|:--|:--|:--|
| `P02→P05-READ` | Monotonic read cursor | Unknown up_to jumps latest | REG-N04 promotion |
| `P02→P05-MEMBER` | member_count under concurrency | Single-process test | REG-CH-007 harness |

## P06 — delivery and crash recovery

Required IDs: `REG-N02`, `GATE-PEST-PG`, harness receipt.

| ID | Required proof | Forbidden assumption | Rerun |
|:--|:--|:--|:--|
| `P02→P06-CRASH` | SIGKILL barrier semantics | Catchable exception simulates crash | `ConcurrencyHarnessTest` on Postgres |

## P07 — wire and public shape

Required IDs: `SURFACE-*`, `FIXTURE-*`, `GATE-SNAPSHOT`, `GATE-FIXTURE`, `INF-03`.

| ID | Required proof | Forbidden assumption | Rerun |
|:--|:--|:--|:--|
| `P02→P07-SHAPE` | Snapshot + fixture parity on HEAD | Docs alone are enforcement | `composer test:api-snapshot` + client fixture vitest |
| `P02→P07-OPENAPI` | n/a in P02 | Snapshot replaces OpenAPI gate | P07 chooses generator separately |

## P09 — deeper layering

Required IDs: `GATE-BOUNDARY` only (P02 scope).

| ID | Required proof | Forbidden assumption | Rerun |
|:--|:--|:--|:--|
| `P02→P09-DIR` | Core does not import companions | P02 gate replaces full layering audit | `tests/Arch/PackageBoundaryTest.php` |

## P12 — release and consumers

Required IDs: all `SUP-*` green rows, `GATE-CONSUMER`, real-project status **absent**.

| ID | Required proof | Forbidden assumption | Rerun |
|:--|:--|:--|:--|
| `P02→P12-ARTIFACT` | Current consumer receipts on release commit | Testbench install equals Packagist consumer | Full matrix via `scripts/test-consumer-install.sh` |
| `P02→P12-REAL` | Owner-supplied production consumer receipt | P02 generated receipts substitute | Explicit owner artifact when available |
| `P02→P12-GATES` | Latest gate-sensitivity + regression on release SHA | Stale P02 index without rerun | `evidence-index.md` commit binding |

Mechanism freedom: downstream phases may choose implementation layout; they may not relax the forbidden assumptions or skip the listed IDs.
