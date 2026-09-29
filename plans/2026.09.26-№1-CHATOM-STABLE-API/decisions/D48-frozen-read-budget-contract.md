---
id: D48
date: 2026-09-29
status: accepted
item: P05.2
items: [P05.2]
supersedes: []
superseded_by: null
---

# D48 — restore the required frozen read-budget contract

## Решение

Populate `root/contracts/read-budget-v1.md` with the byte-identical frozen Task 1.1.0 contract from the owning Task package's `docs/reference/read-budget-contract.md`. Source SHA-256: `3d1e6f7f01147070312e9702d868187615d495a29f14c029dbfc00bf9bb9e996`. No thresholds, calibration or admission rules are changed.

## Почему

This plan already owns `root/architecture.md` and `root/glossary.md`, so the runtime requires an explicit plan-local budget contract. Its absence was reported before P04.5 closure, then became dormant while that phase was closed; P05's newly ready frontier reactivates the same latent diagnostic. Restoring the existing canonical contract enables the ordinary fail-closed budget check without suppressing the gate or changing its policy. This is routine execution bookkeeping under the continuing technical-choice delegation, with no P05.2 product execution or authored-design change.
