# P10 downstream operations contract

What P11/P12 may rely on from P10, and what they must not infer.
Row detail stays in `findings/P10/evidence-index.md` and `repair-recovery-evidence.md`.

Change control: a different product meaning needs a decision and a delta row here.

## Must not infer

| Row | False reading | Actual guarantee |
|:--|:--|:--|
| DOCTOR-NOT-HEALTH | Doctor exit 0 means the process is healthy | Doctor is read-only diagnostics. Warnings (drift, DLQ) do not fail the process |
| DRY-RUN-NOT-MUTATION | A repair/redrive manifest repaired the projection | Mutation is `--apply` with explicit panel, finite ids, and digest |
| CATCH-UP-NOT-FREEZE | Apply writes the dry-run counters | Rebuildable `PRJ-*` recount the live source under the row lock |
| VERIFY-NOT-FIX | Doctor drift can be “fixed” for positions/revisions/receipts/attempts | Those four are verify-only. Apply refuses |
| REDRIVE-NOT-IDENTITY | Redrive creates a new attempt or unsends bytes | Same `event_id` × destination revision. `suppressed` and leased stay refused |
| RESTORE-NOT-PROD | P10.4 restore rehearsal is production cutover | Disposable connection inventory only. No `migrate:down()`. Cutover is P12 |
| LOAD-NOT-SLO | A recorded query budget is a customer SLO | Budgets are named series on a declared environment. Copying archive numbers is forbidden |
| SIGNAL-NOT-BODY | Metrics may carry actor, URL, or payload | Closed enums only. Correlation lives on A24 / traces |

## P11 — documentation

May rely on: operator commands `chatom:doctor`, `chatom:repair`, `chatom:redrive`, `chatom:restore-rehearse`; dry-run default; D25 projection owners; A24 action names; doctor JSON keys; this file’s bans.

Must not infer: automatic production repair, a telemetry exporter, or that path-repository docs prove a packed consumer install (P09).

## P12 — release

May rely on: D25 evidence classes; current query/load series in `performance-evidence.md`; doctor/repair/redrive/restore command behaviour; packed-install matrix still owned by P09.

Must not infer: P10 published a vendor exporter; SQLite repair tests replace PostgreSQL crash proofs; restore rehearsal replaces backup/cutover runbooks.

## Rerun

Invalidate this contract when D25, `PRJ-*` repair authority, redrive identity, doctor slices, or A24 target keys change. P11 executable-doc claims that name these commands must rerun against the packed artifact, not this worktree alone.
