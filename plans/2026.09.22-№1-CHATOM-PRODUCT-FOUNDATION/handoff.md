# HANDOFF — 2026-09-25 — after P10.4

**Next:** task:plan-exec 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION P11.1

| Параметр | Значение |
|:--|:--|
| Batch | solo (P11.1) |
| Model | implementation / high |
| Thinking | high |
| Capabilities | executable docs / claim gate |
| Context | continue-root |
| Суть | P11.1 inventories current vs illustrative docs claims and binds each current claim to a packed artifact. Do not treat path-repository docs as release proof. |

```session-continuity-decision/v1
{"evidence": ["lifecycle:scope-complete", "checkpoint:findings/P10/downstream-contract.md", "loaded-inputs:reusable"], "outcome": "continue-root", "reason": "authorized-scope-complete", "runnable": true, "schema_version": "session-continuity-decision/v1"}
```

**Done:** P10.4 closed and P10 closed. `chatom:repair` / `chatom:redrive` / `chatom:restore-rehearse` are dry-run by default. Rebuildable projections catch up from the live source. Position/revision/receipt/attempt apply is verify-only. Redrive keeps `event_id|destination_revision` and cannot leave `suppressed` or leased. Restore inventories a disposable connection only.

**Remaining:** P11.1. Executable documentation contract and claim manifest. Recommendation only in this invocation.

**Sources of truth:** `findings/P10/evidence-index.md`; `findings/P10/downstream-contract.md`; `findings/P10/repair-recovery-evidence.md`; `decisions/D25.md`.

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
