---
id: D51
date: 2026-09-29
status: accepted
item: P05.5
items: [P05.5]
supersedes: []
superseded_by: null
---

# D51 — Owner-approved lifecycle correction

## Решение

The owner explicitly approved correcting the discovered dependency chains and updating the dossier: container adapters become transient, Chatom and adapters retaining scope dependencies use scoped lifetimes, and testkit loses static state while preserving its public static method signatures. The owner additionally requires architecture-compatible changes and validation of every change. The accepted implementation table is research/P05-design.md §3.6; D-P05-19 records the amendment.

Application-owned testkit resources survive configuration and scope resets until explicit teardown. Immutable RuntimeDefinitions remain process-owned; driver caches and the public Chatom service graph are scope-owned. No package dependency direction or wire format changes.

## Почему

The scoped manager alone cannot isolate a singleton public root retaining its realtime collaborators. Moving container adapters and resource ownership to their actual lifetimes fixes those chains without weakening immutable configuration or public testkit entrypoints.

## Дизайн-гейт

This is a material owner-approved correction, unlike the path-only D47/D49 repairs. Do not rebind the prior design GREEN to the new fingerprint. P05.5 closes against its actual implementation, validation and independent review evidence. Before P06.1, run `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API finish`, then the required current-fingerprint independent design audit. The next product admission remains P06.1; the design gate must precede it. Evidence: artifacts/P05.5-execution/design-gate.json.
