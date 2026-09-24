# P05.2 membership transition evidence

**Item:** P05.2  
**Date:** 2026-09-23  
**Decision:** `decisions/D20.md`  
**Contract:** `findings/P05/transition-contract.md`

## Result

| Check | Status |
|:--|:--|
| CH-007 concurrent add/remove/rejoin keeps `member_count` equal to active roster | GREEN (`tests/Feature/Evidence/PostgresMembershipTransitionRaceTest.php`) |
| Channel lock before membership row lock | Implemented in `EloquentChannelRepository::lockMembershipTransition` |
| Post-lock authorization via `ChannelPolicy` | Implemented in `ChannelService` |
| Explicit transition codes | `MembershipTransitionCode` + `MembershipTransitionResult` |
| `members.revision` for role CAS | Migration `2024_01_01_000014_add_revision_to_chatom_members_table.php` |
| Idempotent `unchanged` emits no domain facts | Covered in `ChannelServiceTest` |

## PostgreSQL races exercised

- `add_add` → one `created`, one `unchanged`, exact roster count  
- `add_remove` / `remove_rejoin` → single active seat, projected count  
- `role_remove` → remove wins, role command `invalid_intent`  
- `last_owner` → first remove `created`, second `invalid_intent`

## SQLite sequential proof

- `tests/Feature/ChannelServiceTest.php`  
- `tests/Feature/ChannelServiceUnit9bTest.php`

## Deviations

- `ChannelService::updateRole` requires explicit `expectedRevision` (D14); callers without a revision get `invalid_intent`.  
- Initial direct-channel seating uses `bootstrap: true` on `transitionMembershipAdd` so frozen direct channels can be created once; later churn stays `frozen`.
