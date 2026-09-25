# P02 evidence index

Authoritative row index for P02.1–P02.5 deliverables at commit `b4705b9f350e56bebd24f8016d9b8b8087045322`
(2026-09-23). Logs stay in the linked artifacts; this file is the join table only.

## Environment binding

| Field | Value |
|:--|:--|
| Product commit | `b4705b9f350e56bebd24f8016d9b8b8087045322` |
| PHP (CI lint) | 8.4 |
| PHPUnit/Pest | Pest 4 / PHPUnit 12 (monorepo root) |
| Postgres evidence | 16 (`test-postgres`, consumer-postgres) |
| Freshness | Re-run linked commands on any change to guarded paths; snapshot/fixture gates require golden regen via documented update commands only |

## P02 item deliverables

| Item | Status | Primary evidence | Validation carrier |
|:--|:--|:--|:--|
| P02.1 support matrix | Done | `findings/P02/support-matrix.md`, `tests/Consumer/matrix.json` | consumer-install CI |
| P02.2 harness | Done | `findings/P02/harness-receipt.md`, `tests/Feature/Evidence/ConcurrencyHarnessTest.php` | test-postgres repeat |
| P02.3 regression ledger | Done | `findings/P02/regression-baseline.md`, `tests/Regression/` | `scripts/test-regression-baseline.sh` |
| P02.4 public shape + fixtures | Done | `findings/P02/public-contract-baseline.md`, snapshot + fixture files | `composer test:api-snapshot`, fixture parity |
| P02.5 gate sensitivity | Done | `findings/P02/gate-sensitivity.md`, `scripts/test-quality-sensitivity.sh` | gate-sensitivity CI job |
| P02.6 index (this file) | Done | `findings/P02/evidence-index.md`, `findings/P02/downstream-contract.md` | contradiction scan below |

## Support rows (`SUP-*`)

| SUP-* | Matrix id | Status | Evidence | Consumer | Freshness |
|:--|:--|:--|:--|:--|:--|
| SUP-CORE-SQLITE | `cell-php84-l13-sqlite-core` | green | `tests/Consumer/receipts/cell-php84-l13-sqlite-core.json` | P12 artifact | rerun consumer script |
| SUP-FULL-SQLITE | `cell-php84-l13-sqlite-full` | green | `tests/Consumer/receipts/cell-php84-l13-sqlite-full.json` | P12 artifact | same |
| SUP-FORUM-SQLITE | `cell-php84-l13-sqlite-forum` | green | `tests/Consumer/receipts/cell-php84-l13-sqlite-forum.json` | P12 artifact | same |
| SUP-CORE-PG | `cell-php84-l13-pgsql-core` | green | `tests/Consumer/receipts/cell-php84-l13-pgsql-core.json` | P12 artifact | same |
| SUP-PEST-LOCK | `cell-monorepo-php82-pest-lock` | known-red (N05) | receipt json | none (tooling) | documented in support-matrix |

## Regression scenarios (`REG-*`)

Owner ledger: `findings/P02/regression-baseline.md`. Eleven known-red + `REG-CH-002` green.
Promotion: owner item moves assertion to green suite and updates ledger disposition.

## Surface rows (`SURFACE-*`)

See `findings/P02/public-contract-baseline.md` for SURFACE/FIXTURE mapping to PS-* inventory rows.

## Gates (`GATE-*`)

See `findings/P02/gate-sensitivity.md` for triggers, commands, cadence, and sensitivity receipts.

## Coverage / foundation disposition (selected)

| Row | Disposition | Evidence |
|:--|:--|:--|
| CH-103 | closed in P02.4 | snapshot + fixture gates |
| CH-302 | closed in P02.4 | generator + CI compare |
| CH-303 | harness on test-postgres | P02.2 receipt |
| CH-304 | regression baseline job | P02.3 receipt |
| A23 / A25 | gate cadence + mutation tooling | P02.5 finding |
| F11 / F12 / F14 | shape vs behaviour split documented | public-contract + gate-sensitivity |
| D03 | evidenced | support-matrix + consumer receipts |
| N01–N04 | known-red REG rows | regression-baseline |
| CH-001–CH-008 | ledger dispositions | regression-baseline |

## Real-project consumer receipt

Status: **absent (explicit P12 input)**. Generated artifact consumer receipts (`tests/Consumer/receipts/`) are clean; no owner-supplied private production consumer receipt is claimed in P02.

## Must not infer

| ID | Rule |
|:--|:--|
| INF-01 | Testbench green ≠ artifact zip install (`SUP-*` receipts required) |
| INF-02 | SQLite matrix green ≠ Postgres concurrency (`GATE-PEST-PG` + harness) |
| INF-03 | Snapshot green ≠ behavioural proof (REG + feature tests) |
| INF-04 | Known-red REG green runner ≠ accepted behaviour (promotion required) |
| INF-05 | High line coverage ≠ mutation MSI (mutation job advisory) |
| INF-06 | Clean generated consumer ≠ private production app |

## Contradiction scan (2026-09-23)

No silent conflict between support-matrix, harness-receipt, regression-baseline, public-contract-baseline, and gate-sensitivity on commit, supported rows, and gate ownership. Open product bugs remain known-red REG entries, not P02 harness failures.
