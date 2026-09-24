---
id: D11
date: 2026-09-23
status: accepted
item: P01.4
items: [P01.4, P01.6, P06.1, P06.2, P06.5]
supersedes: []
superseded_by: null
---
# D11 — Core-only, best-effort realtime, and durable delivery

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-020, Q-P01-021, Q-P01-022; `foundation.md` F08, UX02, UX06; C08; `findings/P01/delivery-visibility.md`. S06 and S11 are examples of at-least-once delivery and duplicate events, not a broker requirement.

## Решение

Three transport-neutral tiers. `core-only` accepts a mutation when the domain transaction commits and needs no realtime and no broker. `best-effort-realtime` may drop, delay, duplicate, or reorder notices. It is valid only when scoped snapshot recovery works. A broadcast is not acceptance. `durable-delivery`, when that capability is enabled, stores one intent with the mutation and delivers at-least-once. External exactly-once is not promised. Presence and typing stay ephemeral and may be lost. They do not require a durable intent. A broker is not a dependency of the minimal core.

## Почему

C08 already forbids reading one domain transition as one network delivery. N02 shows a crash between claim and fan-out can lose a destination even when an outbox row exists, so a table name is not the guarantee. N08 shows a client that trusts a thin notice can destroy snapshot fields, so realtime without recovery is not a product mode. F08 requires the core to stay useful with the delivery companion absent. This record affirms the pre-v2 D11 default. P06.1 names the guarantee matrix. P06.2 proves the claim window. P06.5 proves the snapshot. No queue schema and no vendor are chosen here.

## Consequences

P06 must refuse a configuration that enables best-effort realtime without a working recovery path. P06.2 must recover a destination that fan-out never created, without a second domain mutation. P06.1 must not document exactly-once external delivery. P01.6 treats a mandatory broker for ordinary send, or a presence event that requires the outbox, as drift against this record.
