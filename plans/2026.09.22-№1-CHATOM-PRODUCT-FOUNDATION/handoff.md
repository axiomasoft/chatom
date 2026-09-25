# HANDOFF — 2026-09-25 — after P10.3

**Next:** task:plan-exec 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION P10.4

| Параметр | Значение |
|:--|:--|
| Batch | B10-OPERABILITY (P10.4 after P10.3) |
| Model | implementation / high |
| Thinking | high |
| Capabilities | repair, redrive, restore |
| Context | continue-root |
| Суть | P10.4 proves dry-run repair/redrive and restore. Do not rewrite source-of-truth rows or bypass dead/suppressed identity. |

```session-continuity-decision/v1
{"evidence": ["lifecycle:scope-complete", "checkpoint:findings/P10/telemetry-audit-contract.md", "loaded-inputs:reusable"], "outcome": "continue-root", "reason": "authorized-scope-complete", "runnable": true, "schema_version": "session-continuity-decision/v1"}
```

**Done:** P10.3 closed. Optional no-op `SignalRecorder`, durable A24 `chatom_audit_records`, and read-only `chatom:doctor` (JSON+text) cover SIG-*/AUD-*/DOC-*. Metric labels stay closed enums. Seeded secrets and bodies are absent from outputs. Doctor writes nothing.

**Remaining:** P10.4. Dry-run then scoped projection repair and DLQ redrive with A24 outcomes. Inline P10 close after GREEN.

**Sources of truth:** `findings/P10/telemetry-audit-contract.md`; `findings/P10/doctor-evidence.md`; `decisions/D25.md`.

**Open risks:** P09.2 extraction uncommitted; per-companion and forum-poll packed cells missing; `cell-php84-l13-pgsql-core` absent; `DOC-CORE-SPELLING` in `structure.md`; forum vote toggle versus `COMP-ACT`; direct `AttachmentData` window; P08.2 forum/poll forward migrations may still be uncommitted; N09 jsonb docs.

**Workarounds/Deferred/Open questions:**

- deferred: archive absolute caps (`10 ms`, `100 ms`, `1%`) — still no named latency series
- deferred: partitioning (LOAD-15/17) and L2 promotion threshold (LOAD-16)
- deferred: partial `deleted_at is null` index (LOAD-14)
- deferred: `ChannelMember` and `accepted_by_member_id` renames
- deferred: `axioma-studio/chatom-core` and renaming forum/poll/voice
- deferred: repository-wide feature-first layout
- deferred: blanket jsonb migration
- deferred: expanding feature-first beyond Reactions
- returned to P09.2: packed companion cells, populated upgrade, extraction commit
