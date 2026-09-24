---
id: D01
date: 2026-09-23
status: accepted
item: P01.2
items: [P01.2, P01.6, P08.1, P09.1]
supersedes: []
superseded_by: null
---
# D01 — Compact core and optional companions

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-005, Q-P01-009; `docs/architecture/core-boundary.md` module map; `docs/architecture/philosophy.md` deletion test; composer require edges of `packages/forum`, `packages/poll`, `packages/voice` toward `axioma-studio/chatom`; `findings/P00/downstream-inputs.md` D01 row. Current presence of attachment, presence, search, and delivery bytes inside `packages/core` is recorded as debt, not as a counter-decision.

## Решение

The canonical boundary stays the core-boundary document. Core keeps conversation state (channels, membership, messages, read state) and the extension mechanisms (panels, channel types, send pipeline, extension framework, content document, id strategy, viewer projection). Reactions, mentions, and pins stay core and may be feature-flagged. Attachments, presence, search, broadcast, delivery, and push are optional capabilities: a core contract plus an infrastructure-free default where a driver axis exists, and the rest in a companion. Forum, poll, and voice stay optional domain companions. No companion may be required by core's imports or composer requirements, and no companion may write a core-owned table. Bytes that still sit in `packages/core` for modules whose target address is a companion do not change this boundary; P09 moves them under `migration/deprecation`.

## Почему

Three alternatives were open. Rewriting the document so it matches today's core package was rejected: "already written" is not evidence, and an L0 comments install would keep delivery, presence, and search. Postponing the classification until the move was rejected: later phases would keep inventing owners. Folding poll and voice into core was rejected because UX01 must not pay for those domains, and the existing composer edges already point at core. The deletion test, the extension-mechanism counter-test, and the external-infrastructure test are the classification rules. This record affirms the pre-v2 D01 default; it does not supersede a v2 decision.

## Consequences

P01.6 must treat this classification as closed. P08.1 builds companion lifecycle on forum, poll, and voice as optional packages and must not add a core dependency on them. P09.1 plans the byte move of attachments, presence, search, delivery, and push without redefining the boundary and without an unconditional public break. Public documentation that still describes those modules as permanent core behaviour is drift to correct under the same compatibility mode, not a reason to keep the dependency.
