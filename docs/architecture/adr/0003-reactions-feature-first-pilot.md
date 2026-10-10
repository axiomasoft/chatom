---
title: "ADR-0003: Reactions feature-first pilot"
status: superseded
date: 2026-09-24
---

# ADR-0003: Reactions feature-first pilot

## Status

Superseded. The pilot succeeded and the feature-module layout now applies to every core capability; see [Package structure](/architecture/structure#feature-modules). Kept as the record of the pilot.

## Context

A reaction change previously spanned Contracts, Models, Repositories, Services, Events, Exceptions, Operations, and Http. The owner approved a bounded feature-first pilot for reactions and, at that point, rejected a repository-wide move.

## Decision

1. Implementation of the Reactions capability lives under `packages/core/src/Reactions/` (`Chatom\Reactions\`).
2. HTTP adapters sit in `Reactions/Http/` so route wiring stays a single import in `routes/api.php`.
3. Caller-public FQCNs from the API snapshot of the time remain real classes at their old paths. They extend the implementation. `class_alias` is not the bridge.
4. Public contract (`Chatom\Reactions\Internal\Contracts\ReactionRepository`), enum (`ReactionTransitionCode`), and exception FQCNs stay in their technical folders so snapshot parent/signature identity does not change.
5. Routes, tables, payloads, and transaction boundaries do not change.
6. No second capability is moved because of this ADR. Expansion needs a measured finding and a new ADR row.

## Consequences

Callers keep `Chatom\Reactions\Models\Reaction`, `Chatom\Reactions\Internal\Services\ReactionService`, and `Chatom\Events\Reactions\*`. New internal types may use `Chatom\Reactions\`. Architecture tests allow `src/Reactions/` as the only core domain folder besides the closed technical list.
