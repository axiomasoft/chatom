# P10 evidence index

Current worktree verification, 2026-09-25. P10.1–P10.4 product evidence; compatibility mode remains `migration/deprecation`. D25 is the authority split. Do not treat Pest-green as doctor-healthy or load-green as correctness.

| Carrier | Result | Direct evidence and boundary |
|:--|:--|:--|
| P10.1 D25 / operational contract | green | `decisions/D25.md`, `operational-contract.md`, `projection-operations-matrix.md` |
| P10.2 query/load | green | `query-index-matrix.md`, `performance-evidence.md`, `legacy-load-gate-map.md`; budgets are named series, not archive copies |
| P10.3 telemetry, A24, doctor | green | `telemetry-audit-contract.md`, `doctor-evidence.md`; `DoctorCommandTest`, `BoundedSignalsTest`, `MembershipAuditTest` |
| P10.4 repair / redrive / restore | green | `repair-recovery-evidence.md`; `tests/Feature/Repair/` |
| AUD-REPAIR / AUD-REDRIVE | green | dry-run and apply emit A24; projection tables unchanged on dry-run |
| REC-DLQ-REDRIVE | green | dead→pending same identity; suppressed/leased/not-dead refused; gate denial→suppressed |
| REC-RESTORE | green | disposable inventory; live panel connection refused; no `down()` |
| Quality gates (this item) | green | `tests/Feature/Repair`, Arch snapshot + gates, Pint, PHPStan of the changed repair/redrive/restore surface |

## Must not infer

| ID | Boundary |
|:--|:--|
| DRY-RUN-NOT-APPLY | A manifest is not a write. `--apply` plus digest is the mutation |
| CATCH-UP-NOT-STALE | Rebuildable projections recount the live source; they do not freeze the dry-run counter |
| VERIFY-NOT-REPAIR | POSITION / REVISION / RECEIPT / ATTEMPT may be checksummed; apply refuses |
| REDRIVE-NOT-NEW-ID | Redrive cannot mint a second `event_id` or bypass `suppressed` / leased rows |
| RESTORE-NOT-CUTOVER | P10.4 rehearses a disposable database. Production restore is P12 |
| LOAD-NOT-DOCTOR | Query budgets and doctor JSON are separate evidence classes |
| SQLITE-NOT-PG | Package SQLite repair tests are not the PostgreSQL crash table |

## Obligation disposition

| IDs | Disposition |
|:--|:--|
| A06 counters/projections | Each `PRJ-*` row has source/owner/dry-run/apply/concurrency-or-refuse/resume evidence |
| CH-301 | Doctor remains read-only; repair is a separate command |
| CH-306 / A24 | Repair/redrive targets are allow-listed; bodies/secrets denied |
| D21 | Redrive identity and suppression follow P06 |
| P11/P12 handoff | `downstream-contract.md` |

Rerun `tests/Feature/Repair` when rebuilders, delivery gate, or audit target keys change; doctor tests when diagnostics change; load series when query owners change.
