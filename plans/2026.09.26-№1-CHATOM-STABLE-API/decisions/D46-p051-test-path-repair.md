---
id: D46
date: 2026-09-29
status: accepted
item: P05.1
items: [P05.1]
supersedes: []
superseded_by: null
---

# D46 — current path of the existing configuration compiler test

Routine deterministic successor-input repair during P04.5 closure under the Task continue-first rule and the continuing technical-choice delegation recorded in `artifacts/P03.1-execution/owner-authorization.md`. No P05 product implementation is admitted.

## Решение

- Replace the three exact P05.1 references to `tests/Unit/ConfigurationCompilerTest.php` (Files, Required Reads, Validation) with the actual existing `tests/Integration/ConfigurationCompilerTest.php` after the test-suite relocation. The same test remains required; no gate is weakened.
- Rebind the finished-design and its existing GREEN audit to this path-only delta; preserve original audit lineage and both fingerprints in `artifacts/P04.5-execution/successor-input-repair.json`. This is bookkeeping, not a new independent design audit.

## Почему

P05.1 frontier bundle was unresolvable solely because its declared test path no longer existed. Restoring only the original spec bytes reproduces the previously accepted design fingerprint. Runtime checks must show the next bundle and design gate ready before handoff.
