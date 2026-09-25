---
id: D08
date: 2026-09-23
status: accepted
item: P01.3
items: [P01.3, P01.6, P04.1, P04.3, P04.4]
supersedes: []
superseded_by: null
---
# D08 — Durable idempotency on normalized intent

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-012, Q-P01-015; `foundation.md` F05, F06; `evidence/code-findings.md` N01, N03; `findings/P01/idempotency-replay.md`. RAG:✅ P01-S04 Matrix v1.16 transaction id, checked 2026-09-23, comparison only. S08 Stripe remains an example and is not a TTL.

## Решение

Idempotency is a durable receipt of a normalized intent. The key is the storage boundary, the Actor namespace and id, the operation, the target, and the client key the family uses. The fingerprint is a versioned digest of the full normalized intent. The same key with the same fingerprint is one attempt: `in_flight`, `committed`, or `rolled_back` are distinct. The same key with a different fingerprint is `conflict` and writes nothing. A cache claim may coordinate workers. It does not define completion. Completion is the committed receipt on the operation's connection, in the same transaction as the mutation. The rule covers extension actions and the other mutating families, not only message send.

## Почему

A cache-only claim was rejected because N03 shows the extension claim survives a rolled-back domain write and cannot tell in-flight from committed. Copying an external TTL was rejected because F06 forbids borrowing a retry horizon without one of our own, and this item measured none. Last-write or silent ignore on a fingerprint mismatch was rejected because UX02 would then turn a retry of a different payload into a second meaning under the same key. Matrix transaction ids were not adopted as the protocol. This record affirms the pre-v2 D08 default. P04.1 chooses the receipt schema and any expiry. N01 and N03 stay `confirmed-static`.

## Consequences

P04.1 must not treat `idempotency.ttl` 600 or a cache `add` as the completion rule, and must include the Actor in the send key (`OB-P01.3-SEND-KEY-SCOPE`). P04.3 must not replay by re-entering send side-effect stages (`OB-P01.3-REPLAY-PIPES`). P04.4 must give extension actions the same key, fingerprint, and receipt states (`OB-P01.3-EXT-KEY-SCOPE`). P01.6 treats a channel-only client key as unfinished scope, not as accepted isolation between Actors.
