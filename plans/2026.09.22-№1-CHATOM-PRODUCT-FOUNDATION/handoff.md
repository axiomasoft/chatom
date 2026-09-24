# HANDOFF — 2026-09-24 — after P06.4

**Next:** task:plan-exec 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION P06.5

| Параметр | Значение |
|:--|:--|
| Batch | B06-BOUNDARIES (P06.5) |
| Model | implementation / high |
| Thinking | high |
| Capabilities | scoped snapshot recovery |
| Context | continue-root |
| Суть | P06.5 exposes an authoritative scoped snapshot that drops revoked state. |

```session-continuity-decision/v1
{"evidence": ["lifecycle:scope-complete", "checkpoint:findings/P06/endpoint-security.md", "loaded-inputs:reusable"], "outcome": "continue-root", "reason": "authorized-scope-complete", "runnable": true, "schema_version": "session-continuity-decision/v1"}
```

**Done:** P06.4 closed. Delivery rechecks audience and egress, then signs the exact projected bytes.

**Remaining:** P06.5–P06.6. Snapshot recovery is next.

**Sources of truth:** `findings/P06/endpoint-security.md`; `decisions/D21.md`; `research/P06-source-register.md`.

**Open risks:** PostgreSQL race proofs are CI-bound; lock-wait budget unmeasured; P07 owns public header names.

**Workarounds/Deferred/Open questions:**

- deferred: lock-wait budget and retry count
- deferred: public webhook header names to P07
- open_questions: none blocking P06.5
