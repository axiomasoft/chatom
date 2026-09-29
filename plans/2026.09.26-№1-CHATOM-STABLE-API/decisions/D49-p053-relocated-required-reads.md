---
id: D49
date: 2026-09-29
status: accepted
item: P05.3
items: [P05.3]
supersedes: []
superseded_by: null
---

# D49 — P05.3 current paths, preserving accepted audit lineage

## Решение

The owner explicitly requires completing the original P05.2/P05.3/P05.4 batch and delegates routine architectural/execution choices. Apply the accepted D47 path-only bookkeeping procedure: replace exactly the two relocated helper paths in P05.3 Files and Required Reads with their current `src/Internal/` locations. No Scope, contract, range, rule, validation or route changes.

`artifacts/P05.3-execution/path-repair.json` records the before/after fingerprint, exact path substitutions and original GREEN audit. The restoration proof uses committed bytes and proves that the substitutions account for the whole fingerprint delta. Rebind that existing finished design and audit; this is not a new independent audit. Preserve all validation gates and continue P05.3/P05.4 in the original admitted batch.

## Почему

This resolves the earlier over-escalation in `findings/P05.3-stale-input-paths.md`: D47 already covers deterministic relocated input paths. Filesystem permissions and product validation remain independent requirements.
