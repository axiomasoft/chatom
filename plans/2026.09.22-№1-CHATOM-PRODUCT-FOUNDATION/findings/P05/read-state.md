# P05.5 private read watermark evidence

**Item:** P05.5  
**Date:** 2026-09-24  
**Decision:** `decisions/D20.md`  
**Contract:** `findings/P05/ordering-read-contract.md`

## Result

| Check | Status |
|:--|:--|
| `last_read_position` column + backfill from cursor message | Migration `2024_01_01_000016_add_last_read_position_to_chatom_members_table.php` |
| Membership-row lock only (no channel lock) | `EloquentChannelRepository::lockMemberForReadMark` |
| Atomic greater-only advance | `EloquentChannelRepository::advanceReadWatermark` |
| Unknown `up_to` does not substitute latest | `ReadReceiptController` + `ReadReceiptService::markRead` |
| Unread / totalUnread use position mark | `EloquentMessageRepository::countUnread` |
| readBy uses position, not `last_read_at` | `ReadReceiptService::readBy` |
| Viewer overlay aligned with unread | `ViewerProjection::loadReadState` |
| REG-N04 / REG-CH-008 | `tests/Regression/ReadStateReproducerTest.php` |
| PostgreSQL two-session races | `tests/Feature/Evidence/PostgresReadWatermarkRaceTest.php` (skipped on SQLite harness) |

## Deviations

None recorded for this item.
