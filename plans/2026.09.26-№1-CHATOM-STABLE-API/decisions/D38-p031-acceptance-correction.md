---
id: D38
date: 2026-09-28
status: proposed
item: P03.1
items: [P03.1]
supersedes: []
superseded_by: null
---

# D38 — P03.1 acceptance correction against the post-P02 input

**Actor:** codex (implementation/medium); owner approval requested, not received.
**Evidence:** RAG:—; `artifacts/P03.1-execution/README.md`, `snapshot-before.php`, `snapshot-delta.log`, `golden-harness.diff` in that directory.

## Решение

1. Snapshot acceptance: six newly exported types plus OutboundEventSink and OutboxConsumer already exported by P02; all eight target types exported, lost=[].
2. Golden acceptance: allow FQCN-import updates in EventGoldenTest.php, Support/GoldenBroadcastDriver.php and Support/GoldenWorld.php only. All Golden JSON data (including rename-map.json) remain unchanged.

## Почему

This corrects contradictory mechanical acceptance only; it grants no wire/schema/API design expansion. Every applicable Composer gate and negative control is green; the original plan acceptance remains binding until owner approval. No response is not approval.
