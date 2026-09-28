---
id: D45
date: 2026-09-28
status: accepted
item: P04.3
items: [P04.3]
supersedes: []
superseded_by: null
---

# D45 — P04.3 exact legacy reason inventory

Accepted under the continuing package-consistent technical-choice delegation recorded in `artifacts/P03.1-execution/owner-authorization.md` (D38), as used by D39–D43. No new product design or public wire change is authorized here.

## Решение

- Replace the impossible empty broad-token grep with `artifacts/P04.3-execution/check-error-code-residue.py`. Obsolete ErrorRegistry/ProvidesErrorCode references and old attachment error identities remain forbidden. The only permitted matches are five byte-exact, pre-existing `attachments_disabled` **reason** lines: two core absent-contribution checks, their existing package test, and the two PLAN3.P08.3 residue patterns. Their immutable inventory comes from the pre-P04.3 Git commit recorded in `baseline-source-ref.txt`; no wildcard allowance or additional residue is admitted.
- Preserve the `message_rejected` wire code and its open `reason` field when the companion is absent. Moving the remaining core feature dependency belongs to PLAN3.P08.3, as already recorded in `tests/Arch/core-companion-residue.json`.
- Rebind the finished design and its existing GREEN audit to this single nonmaterial acceptance correction. Keep the original reviewer lineage; do not describe this bookkeeping as a new independent audit.

## Почему

The original grep mixes the stable `error` identity with an open refinement `reason`. Its literal-empty expectation contradicts the existing ownership of the absent-companion path and would require an additional wire change beyond the two authorized attachment error codes. The corrected check forbids every new occurrence and preserves the exact five prior reason lines. The implementation removes the obsolete identity, registry and plugin interface; core codes retain their prior HTTP statuses. Two new attachment golden scenarios are frozen through the previous committed renderer and changed solely through the two declared rename-map entries; all existing golden fixture bytes are unchanged.
