---
id: D09
date: 2026-09-23
status: accepted
item: P01.3
items: [P01.3, P01.6, P04.1, P04.5]
supersedes: []
superseded_by: null
---
# D09 — Replay returns the current allowed projection

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-013; `foundation.md` F06, F12, UX02, UX06; `findings/P01/idempotency-replay.md`. S08 Stripe is an example of storing a response, not a requirement.

## Решение

A replay of a committed intent returns the stable operation receipt and the projection the current Viewer is allowed to see now. It does not create children, domain facts, counters, or a second delivery intent. The exact original response is not the default and must not be assumed. A later change in visibility, deletion, or retention may change that projection. That change is not a new mutation. If the caller may no longer see the resource, the stored body is not returned.

## Почему

Storing the original response as the replay body was rejected. It keeps a viewer-specific payload for the receipt lifetime and can outlive a revoked membership (F12). N03 already returns an aggregate on the retry path and a handler projection on the first path; one current Viewer projection removes that split. Treating a visibility change as a failed idempotency contract was rejected because the mutation already committed. This record affirms the pre-v2 D09 default. P04.5 chooses tombstone versus `not_found` after purge and proves the visibility recheck. Recreate under the old key is already forbidden.

## Consequences

P04.1 must not require an original-response column for the default replay. P04.5 must recheck current rights, deletion, and retention before returning a projection, and must not resurrect purged content under the same key. P01.6 treats a replay that emits a second message fact or returns a revoked body as drift against this record.
