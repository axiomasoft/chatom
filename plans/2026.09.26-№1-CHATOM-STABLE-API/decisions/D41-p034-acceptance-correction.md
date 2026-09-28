---
id: D41
date: 2026-09-28
status: accepted
item: P03.4
items: [P03.4]
supersedes: []
superseded_by: null
---

# D41 — P03.4 mechanical acceptance corrections

Accepted under the continuing owner delegation in `artifacts/P03.1-execution/owner-authorization.md`, already applied by D39/D40. D23/D31/D35 vocabulary and the P03.4 product scope remain binding.

## Решение

- Compose G03 with the completed S02 rename: the current source `DefaultChatSpace` becomes `DefaultSpaceProvider`. Preserve the P00 map as historical input. Make exact-rule boundaries accept PHP `->` access so declarations, variables and references receive the same rename.
- G06 exists in the selected glossary set; P03.4 explicitly permits changing the message `extensions` wire field and action route when a G rule exists. Apply it consistently to PHP, docs and JavaScript, including client calls and the recovery projection. No new shape or behavior is introduced.
- Apply D-P03-20 exceptions before generic G matching, and use the same precise line predicates during verification. Equal from/to preserves foreign vocabulary: the `setup-php` runtime-modules input, audio/media `voice` values and local variables, and one historical G01 regex identity in the residue negative-control test. The exception table gives the glossary Not field and contextual reason. No baseline rule receives an exception. Rename the generic SIG-DELIVERY-ATTEMPT telemetry case to `DeliveryOutcome`, through G04 exceptions, instead of introducing webhook-specific vocabulary into core; its backed value and labels are unchanged.
- Permit mechanically necessary imports/interface names/document construction in `tests/Golden/Support/GoldenWorld.php` and action-route spelling in `RestGoldenTest.php` / `EventGoldenTest.php`. Golden JSON is generated exclusively by the accumulated map. Application output is never mapped.
- After key sorting, `golden.php apply-map` renumbers existing `<id:N>` fixture placeholders by first appearance, retaining all identity relations. This is required when the mapped key moves from extensions to nodes. Keep collision checks, dead-entry checks, CI write prohibition and list ordering. Extend the existing regression to cover referential integrity and idempotence. One map application from the item input must reproduce every current Golden JSON byte.
- Translate the predecessor residue regex for `AttachExtensions` to `PersistExtensionNodeState`; maintain exact regex identity, owners, counts and limits, and the existing negative controls.
- Retain D38/D39/D40 phase-base shrink-only PHPStan acceptance; preserve the unchanged default-main RED evidence and add no suppression.

## Почему

These are bounded repairs to executable acceptance and G-rule interpretation, not ActorProvider registry semantics, ActorRef, polymorphic schema columns, or new product APIs. Independent full review remains required.
