---
id: D12
date: 2026-09-23
status: accepted
item: P01.4
items: [P01.4, P01.5, P01.6, P06.4, P07.4]
supersedes: []
superseded_by: null
---
# D12 — Command authorization, then current viewer rights

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-023, Q-P01-024; `foundation.md` F12, F08; `findings/P01/delivery-visibility.md`; D09. S21 is the server-side authorization comparison. S11 is the comparison for events that cannot be pulled back after they were sent.

## Решение

Authorization at command time decides whether the mutation may commit. A later change of rights does not roll that mutation back. Later content, replay, live notices, and async delivery use the viewer's rights at projection time. If those rights no longer allow the content, delivery ends as `suppressed` with a reason the caller can tell from success and from a transport failure. A stale snapshot or a late notice must not put the content back. Bytes that already left the process are not recalled. A trusted integration endpoint has its own audience, separate from a viewer's content projection.

## Почему

Rolling back a committed send because membership changed later would make the receipt lie about a mutation that happened. Keeping the original response, or applying a late event after revocation, would show the body to someone who may no longer see it. F12 separates those moments. D09 already returns the current projection on replay. This record affirms the pre-v2 D12 default and the operation constraint left open by P01.3. P06.4 proves suppression before send. P07.4 proves a late event does not restore the body. The wire reason code and the endpoint scope are theirs. This item does not promise to unsend bytes.

## Consequences

P04.5 continues to recheck current rights on replay and must not treat revocation as a failed idempotency contract. P06.4 must end an unsent attempt as `suppressed` and must not authorize an integration endpoint by the viewer's membership alone. P07.4 must drop a late notice for a revoked or deleted row. P01.5 and P01.6 treat a mutation rollback on later revocation, or a document that says sent bytes were recalled, as drift against this record.
