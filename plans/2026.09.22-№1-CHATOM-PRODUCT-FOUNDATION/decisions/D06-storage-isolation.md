---
id: D06
date: 2026-09-23
status: accepted
item: P01.2
items: [P01.2, P01.6, P03.1, P06.1]
supersedes: []
superseded_by: null
---
# D06 — Dedicated storage, aliases, and unsupported shared isolation

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-006, Q-P01-007; `foundation.md` F01 and F05; `findings/P00/downstream-inputs.md` C06. S26 is a possible composite-foreign-key mechanism, not a requirement. N07 stays a hypothesis. The shared-schema default in `docs/concepts/panels.md` is current implementation language, not accepted isolation.

## Решение

Supported isolation is dedicated storage: a Panel's conversation rows live in tables that another Panel does not share. Two Panel ids that intentionally use one storage namespace are an explicit alias of one boundary and must be named as an alias, not as two isolated Panels. Shared isolation is unsupported. A discriminator column does not isolate. Until a later decision specifies comprehensive scoping and scoped constraints, a configuration that claims isolation through a shared table fails closed instead of being treated as safe. A delivery intent, when that capability is enabled, commits on the same connection as the panel mutation. A separate global outbox does not promise ACID with the panel database.

## Почему

Comprehensive shared scoping was the smaller-looking alternative and was not accepted: the ledger does not contain a finished scoping contract, and missing `where(panel)` on a shared table is a leak, whereas the same omission on dedicated tables is not. Silently keeping today's shared default as "isolation" was rejected for that reason. Naming an unstated shared table as an alias was rejected because an alias has to be explicit. A trusted global integration bus was rejected as the consistency boundary because a second database cannot commit with the panel row. P03.3 still proves the fail-closed behaviour; P06.1 still proves delivery. This record affirms the pre-v2 D06 default and does not choose SQL.

## Consequences

P03.1 and P03.3 must reject unsupported shared isolation rather than infer tenancy from a missing predicate. P06.1 keeps delivery intent on the panel connection and must not document a global outbox as atomically consistent with the panel write. P01.6 treats dedicated storage and explicit aliases as the only supported modes. Docs that tell installers the shared `chatom_*` schema is isolated are drift against this record until a superseding decision specifies shared scoping.
