# HANDOFF — 2026-09-24 — after P08.3

**Next:** task:plan-exec 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION P08.4

| Параметр | Значение |
|:--|:--|
| Batch | solo (P08.4) |
| Model | implementation / high |
| Thinking | high |
| Capabilities | evidence index |
| Context | continue-root |
| Суть | P08.4 indexes D23 companion, forum/poll, and content/media receipts. |

```session-continuity-decision/v1
{"evidence": ["lifecycle:scope-complete", "checkpoint:findings/P08/content-media-lifecycle.md", "loaded-inputs:reusable"], "outcome": "continue-root", "reason": "authorized-scope-complete", "runnable": true, "schema_version": "session-continuity-decision/v1"}
```

**Done:** P08.3 closed. Upload stays private until finalize. Server MIME rejects an image spoof. A failed probe is not a public blob. Purge waits on pending or leased delivery.

**Remaining:** P08.4. Evidence index and downstream contract for P09–P12.

**Sources of truth:** `decisions/D23.md`; `findings/P08/content-media-lifecycle.md`; `findings/P08/forum-poll-integrity.md`; `findings/P08/companion-lifecycle-contract.md`.

**Open risks:** Direct PHP `AttachmentData` with a url that is not a validated row id still persists as finalized. That window is recorded in `findings/P08/content-media-lifecycle.md`. SQLite enforces taxonomy and rule bounds in the model layer; PostgreSQL and MySQL also have the check constraints.

**Workarounds/Deferred/Open questions:**

- deferred: blanket jsonb migration
- deferred: public rename of `accepted_by_member_id` (migration/deprecation)
- deferred: closing the in-process `AttachmentData` url window
- open_questions: none blocking P08.4
