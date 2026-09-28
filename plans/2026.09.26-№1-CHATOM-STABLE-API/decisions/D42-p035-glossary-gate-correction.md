---
id: D42
date: 2026-09-28
status: accepted
item: P03.5
items: [P03.5, P03.6]
supersedes: []
superseded_by: null
---

# D42 — P03.5 glossary gate executable acceptance

Accepted under the continuing owner delegation in `artifacts/P03.1-execution/owner-authorization.md`, as applied in D39–D41. These corrections preserve D23/D31/D35 vocabulary and the P03.5/P03.6 scope.

## Решение

- Generate rule-specific non-domain preservation predicates from D41's existing equal-from/to G-rule exceptions into the product JSON. Product tests never read plan files. Preserve only matching term spans inside the exact predicate substring, for that rule and path; another retired name on the same line still fails. The general `allow` list stays empty. Negative controls prove the same-rule and different-rule failures next to a preserved external input.
- Prune machine-local provider, browser, dependency and build output directories, symlinks and backup files before traversal; skip binary content. Keep all shipped PHP, TypeScript, examples, contracts and documentation in scope. Exclude `tests/Golden/rename-map.json`: it deliberately records historical inputs for expected-only fixture translation and is not current vocabulary. Do not exempt Golden output or the glossary test/scanner/sensitivity script.
- Persist newly observed glossary synonyms as G10–G27 in `artifacts/P03/glossary-synonym-rules.csv`, included by the existing rule generator. Apply them through P03.4's mechanism; preserve generated-data and negative-fixture inputs during that rewrite. V09/V10 also rewrite retired names in PHP comments/test descriptions, which their former docs-only channel missed.
- Fixture mutation has exactly three known hits: A01 on line 7, G07 and S02 on line 9. Extend the same mutation test with preservation, binary and excluded-directory controls. Sensitivity must fail specifically on the injected name, not on an unrelated error.
- Mechanical synonyms change prose and test descriptions, not public identifiers or data shapes. Scalar identifiers remain described as identifiers; ActorRef semantics are deferred to their owning phase. Rename matching known-RED catalog test descriptions alongside their tests without changing entries, owners or failure reasons' meaning.
- Retain D38–D41's phase-base shrink-only PHPStan comparison and the unchanged default-main RED evidence. No suppression is introduced.

## Почему

The literal sketch otherwise scans ignored machine artifacts, rejects D41's accepted external values and its own historical Golden map, and omits one already generated fixture match. These are bounded acceptance repairs, not new public contracts or a relaxation of domain vocabulary. The gate still rejects injected retired names and preserves no new baseline-rule exceptions.
