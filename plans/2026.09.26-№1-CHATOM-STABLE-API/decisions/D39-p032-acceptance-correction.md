---
id: D39
date: 2026-09-28
status: accepted
item: P03.2
items: [P03.2]
supersedes: []
superseded_by: null
---

# D39 — P03.2 mechanical acceptance against its actual input

Accepted by Codex under the owner's explicit continuing delegation recorded in `artifacts/P03.1-execution/owner-authorization.md`, followed by the P03.2 invocation.

## Решение

Allow only FQCN-import updates (including canonical ordering by Pint) in `tests/Golden/EventGoldenTest.php` and `tests/Golden/Support/GoldenWorld.php`: companion classes moved by the authorized module map are used by the harness. All Golden data, schema, REST/event fixtures and rename-map bytes remain unchanged. Compare against the recorded P03.2 input commit rather than HEAD~, which includes P03.1 changes.

The baseline still contains the same single existing attachment error. Compare shrink-only against the P03 phase input using accumulated `phpstan-baseline-renames.json`; do not add suppressions. The default main comparison already failed before this item and remains recorded.

## Почему

These corrections preserve product scope, architecture rules, API shape and negative controls. No aliases, compatibility bridges, public API expansion or wire exceptions are introduced.
