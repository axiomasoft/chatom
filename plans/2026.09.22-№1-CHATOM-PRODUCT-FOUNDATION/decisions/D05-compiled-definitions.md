---
id: D05
date: 2026-09-23
status: accepted
item: P01.2
items: [P01.2, P01.6, P03.1]
supersedes: []
superseded_by: null
---
# D05 — Compiled definitions and open extension names

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-008; `foundation.md` F02; `findings/P01/domain-boundary.md` registration lifecycle. P01-S05 (Octane lifecycle) is cited by the ledger as a hazard, not as a chosen container primitive. This record does not pick one.

## Решение

A panel, channel type, extension, driver, and policy definition follows registration, then validation, then freeze, then use. After freeze it is immutable for that configuration generation. Core keys are typed. Namespaced third-party capability, extension, and type ids stay open. A closed enum of all future extensions is forbidden. A generic map is allowed only as compiler input and must be checked for known core keys before freeze; unknown core keys fail closed. Config cache and route cache must not require a live database. Schema and connectivity checks belong to a separate doctor or readiness path.

## Почему

A fully closed enum was rejected because a consumer extension would require a core change. Leaving a generic map as the runtime source of truth was rejected because unknown keys and late writes would change rules after boot. Choosing the Laravel container primitive (scoped binding, instance overwrite, or another mechanism) was deferred: the ledger shows `scoped` is not nested isolation, and P03.2 owns that proof. This record affirms the pre-v2 D05 default and stops at the semantic lifecycle.

## Consequences

P03.1 implements freeze, unknown-core-key failure, and cacheability without a live database, and must not close the extension namespace. P01.6 does not reopen typed-key versus open-extension. Intentional replacement of a definition is a new compiled generation, not a runtime mutation. Deep immutability is not claimed from a single `readonly` if the definition still holds mutable objects; P03 must not treat that keyword as the proof.
