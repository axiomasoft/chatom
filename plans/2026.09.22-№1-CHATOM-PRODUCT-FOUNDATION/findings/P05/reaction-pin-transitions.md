# P05.4 reaction and pin transition evidence

**Item:** P05.4  
**Date:** 2026-09-24  
**Decision:** `decisions/D20.md`  
**Contract:** `findings/P05/transition-contract.md`

## Result

| Check | Status |
|:--|:--|
| D20 lock order (channel → membership → message → child key) | Implemented in `EloquentReactionRepository::lockReactionTransition` and `EloquentPinRepository::lockPinTransition` |
| Post-lock authorization (`canReact` / `PinMessage`) | Implemented in `ReactionService` and `PinService` |
| Typed transition outcomes (no `wasRecentlyCreated` protocol) | `ReactionTransitionCode` / `PinTransitionCode` + result objects |
| `reaction_summary` projection in write transaction | `EloquentReactionRepository::projectReactionSummary` |
| Named unique conflicts → `unchanged`; other violations propagate | `isReactionIdentity` / `isPinIdentity` on `UniqueConstraintViolationException` |
| Events only on `created` | Services dispatch after commit on `Created` only |
| PostgreSQL two-session races | `tests/Feature/Evidence/PostgresReactionPinRaceTest.php` (skipped on SQLite harness) |

## PostgreSQL races exercised

- `reaction_add_add` → one reaction row, summary `👍 => 1`, codes `created` + `unchanged`  
- `reaction_add_remove` → remove then re-add converges to one row and matching summary  
- `pin_pin` → one pin row, codes `created` + `unchanged`  
- `pin_unpin` → pin removed when unpin wins the lock sequence  

## SQLite sequential proof

- `tests/Feature/ReactionServiceTest.php`  
- `tests/Feature/PinServiceTest.php`

## P10 repair contract

| Projection | Source of truth | Repair owner |
|:--|:--|:--|
| `messages.reaction_summary` | `reactions` rows grouped by emoji | Recompute from reaction rows; summary is not authoritative |

## Deviations

None recorded for this item.
