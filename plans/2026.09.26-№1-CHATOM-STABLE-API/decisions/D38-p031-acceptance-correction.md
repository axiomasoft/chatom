---
id: D38
date: 2026-09-28
status: accepted
item: P03.1
items: [P03.1]
supersedes: []
superseded_by: null
---

# D38 — P03.1 acceptance correction against the post-P02 input

**Actor:** codex (implementation/medium); accepted under the owner’s delegated approval on 2026-09-28; exact authorization: `artifacts/P03.1-execution/owner-authorization.md`.
**Evidence:** RAG:—; `artifacts/P03.1-execution/README.md`, `snapshot-before.php`, `snapshot-delta.log`, `golden-harness.diff` in that directory.

## Решение

1. Snapshot acceptance: six newly exported types plus OutboundEventSink and OutboxConsumer already exported by P02; all eight target types exported, lost=[].
2. Golden acceptance: allow FQCN-import updates in EventGoldenTest.php, Support/GoldenBroadcastDriver.php and Support/GoldenWorld.php only. All Golden JSON data (including rename-map.json) remain unchanged.

## Почему

This corrects contradictory mechanical acceptance only; it grants no wire/schema/API design expansion. Every applicable Composer gate and negative control is green; the two acceptance corrections are authorized by the owner’s explicit delegation. All original product boundaries and negative controls remain binding.

The existing PHPStan baseline is unchanged; shrink-only comparison for P03.1 is anchored to `artifacts/P03/base-ref.txt`, with the pre-existing default main comparison failure recorded separately. This changes no suppression or error limit.
