---
id: D43
date: 2026-09-28
status: accepted
item: P03.6
items: [P03.6]
supersedes: []
superseded_by: null
---

# D43 — P03.6 Validation carrier separation

Accepted under the continuing owner delegation in `artifacts/P03.1-execution/owner-authorization.md`, already applied in D38–D42.

## Решение

Repair the owning Task compiler (`packages/task/lib/task/task_contract.py` in swissknifeman) to compile each existing top-level Validation bullet into a separate evidence carrier. Keep the original P03.6 spec byte-for-byte: all original commands, outcomes, Scope, Deliverables and Routing stay binding. Both repository checks and the external Task plan-lint command have current GREEN evidence.

The initial local separator edit was reversed because it invalidated the immutable design snapshot. Execution handoff content is retained in `phases/P03/P03.handoff.md`, keeping the authored phase context intact. The current design fingerprint exactly matches the existing GREEN audit; no new audit or fabricated attestation is introduced.

Reattest closure metadata against the original spec and fixed compiler in a new inline `plan-close` journal attempt. Preserve the earlier attempts, successful product evidence and all original journal bytes. No product implementation is replayed or reopened.

## Почему

The compiler split only on `·` and grouped all newline bullets into one check. An external Task installation reference in the final bullet incorrectly classified all repository acceptance as internal, causing `ACCEPTANCE_NOT_PUBLIC`. The source fix preserves command text and strengthens separate receipt checking; it adds no public API or schema. Its regression proves that an external bookkeeping carrier does not hide product acceptance and that missing/nonzero product receipts still block closure.

Owning source commit: `256e0a27` (swissknifeman). Task contract tests: 125 passed. Delivery/reconciliation integration checks are retained with P03.6 evidence. The runtime is loaded directly from this qualified owning source; no installed projection or vendor copy was edited.

The owning lint fix recognizes a fresh generated v2 phase closure as the execution handoff carrier when the authored Phase Handoff placeholder is unchanged. Missing or stale closure still fails. Structure/closure/delivery regression suite: 132 passed.
