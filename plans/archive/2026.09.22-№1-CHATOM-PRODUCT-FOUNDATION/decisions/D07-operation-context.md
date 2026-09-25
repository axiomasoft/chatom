---
id: D07
date: 2026-09-23
status: accepted
item: P01.3
items: [P01.3, P01.6, P03.2, P03.4]
supersedes: []
superseded_by: null
---
# D07 — Explicit operation context and mandatory stages

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-010, Q-P01-011; `foundation.md` F01, F03, F04; `findings/P01/operation-contract.md`. RAG:✅ P01-S03 Laravel 12 container, checked 2026-09-23: a `scoped` binding is flushed for a new request or job, not for a nested `make()`.

## Решение

Every mutating operation, including a nested call and a job that re-enters the application contract, receives one immutable Operation Context: resolved Actor, resolved Panel, the Connection name of that storage boundary, the compiled capabilities the operation needs, and the policy inputs authorization reads. Trusted/system execution is an explicit system Actor with its own policy contract. Core orchestration calls validation of the final persistable intent, authorization, and exactly one persistence boundary on that connection. A compiled pipeline may add named companion anchors. It may not omit those stages. A marker interface or a pipe class name does not prove the stage ran.

## Почему

Leaving mutable send state in a container `scoped` or `instance` binding was rejected. P01-S03 shows `scoped` does not isolate nested operations, and F01 already forbids a shared current-panel for nested send. Letting a panel replace the pipeline without a mandatory-stage check was rejected because the current `pipelineOverride()` can drop authorization and persistence. Treating a companion handler's private check as the only gate was rejected because a forgetful handler would skip the disclosure rule. This record affirms the pre-v2 D07 default. P03.2 chooses the passing mechanism and the check. P03.4 re-authorizes the job. This record does not choose a container primitive.

## Consequences

P03.2 must pass the Operation Context into nested work and must fail a pipeline that omits validation, authorization, or the persistence boundary. P03.4 must authorize a job again at execution from that context. P01.6 treats a missing Actor as an invalid command, not as system execution. A container-scoped send bag is drift against this record.
