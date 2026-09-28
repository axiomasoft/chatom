---
id: D44
date: 2026-09-28
status: accepted
item: P04.1
items: [P04.1, P04.2]
supersedes: []
superseded_by: null
---

# D44 — P04.1 technical plan repairs and design evidence rebind

The owner explicitly requested finishing the remaining bookkeeping in the current session and preparing the next execution in a new session, without another model-switch/design ceremony. This grants the bounded repair below; it does not declare an unperformed independent audit GREEN.

## Решение

- P04.1 Inputs/Required Reads refer to the byte-exact Git archive of the original collector that P04.1 requires removing from product code.
- P04.2 Inputs explicitly include P04.3.state.md. This formalizes the already accepted strict D-P04-01 order: P04.1 → P04.3 → P04.2 → P04.6 → P04.4 → P04.5. No dependency or product decision is newly invented.
- Rebind the existing finished-design and GREEN design-audit evidence to these two nonmaterial spec edits, following the accepted D38–D40 bookkeeping precedent. Record the original audit lineage and both fingerprints; do not claim a new independent design audit.
- Preserve P04.1's completed implementation, validation and independent Cursor/Grok GREEN review. Prepare P04.3 as the next ready execution; P04.2 still requires the actual P04.3 implementation, including InvalidCommandException.

## Почему

`artifacts/P04.1-execution/acceptance-bookkeeping-rebind.json` proves that substituting exactly the two pre-repair spec files reproduces the previous GREEN design fingerprint. Scope, intent, public contracts, acceptance checks, Routing and all other design inputs are unchanged. P04.1's product review remains separate in `review-round2.json`.
