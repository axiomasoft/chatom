# HANDOFF — 2026-09-23 — after P05.1

**Next:** task:plan-exec 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION P05.2 P05.3

| Параметр | Значение |
|:--|:--|
| Batch | B05-CORE (P05.2 P05.3) |
| Model | Composer 2.5 / implementation |
| Thinking | high |
| Capabilities | membership races, commit position, PostgreSQL harness |
| Context | continue-root |
| Суть | D20 is accepted. P05.2 and P05.3 implement it on implementation/high. |

```session-continuity-decision/v1
{"evidence": ["lifecycle:scope-complete", "checkpoint:decisions/D20-commit-position.md", "loaded-inputs:reusable"], "outcome": "continue-root", "reason": "authorized-scope-complete", "runnable": true, "schema_version": "session-continuity-decision/v1"}
```

**Done:** P05.1. Channel message order is a locked counter in the send transaction. Backfill stays tuple order. The read mark, seek cursor, activity feed, and recovery checkpoint stay separate.

**Remaining:** P05.2 linearizes membership. P05.3 assigns positions and proves the late commit. N04, N10, CH-007, and CH-008 stay open.

**Sources of truth:** `decisions/D20-commit-position.md`; `findings/P05/transition-contract.md`; `findings/P05/ordering-read-contract.md`; `research/P05-source-register.md`.

**Open risks:** The no-false-read claim is not in force until the history reader uses commit positions. Contention is unmeasured. Illuminate 11 lock SQL is unverified.

**Workarounds/Deferred/Open questions:**

- deferred: lock-wait budget and retry count until P05.3 measures them
- deferred: HTTP 412/409 mapping to P07.3
- decided: position source commit versus backfill
- open_questions: none blocking P05.2
