# P05.3 message order and revision evidence

**Item:** P05.3  
**Date:** 2026-09-23  
**Decision:** `decisions/D20.md`, `decisions/D14.md`

## Mechanism

- `channels.next_message_position` increments under `SELECT … FOR UPDATE` on the channel row inside the same outer transaction as `message.send` (receipt store boundary).
- New rows: `position_source = commit`, `revision = 1`, unique `(channel_id, position)`.
- History reads: `ORDER BY position DESC, id DESC`.
- Edits and forum hide: `UPDATE … WHERE revision = :expected` with outcomes `created`, `unchanged`, `stale_revision`.

## Harness

| Proof | Test |
|:--|:--|
| N10 late commit / send-send position order | `tests/Feature/Evidence/PostgresMessageOrderRaceTest.php` |
| A10 edit/edit stale revision | `tests/Feature/Evidence/PostgresMessageRevisionRaceTest.php` |
| Rollback does not consume position | `tests/Feature/MessagePipelineAtomicityTest.php` |
| Edit CAS + content path | `tests/Feature/EditMessageContentTest.php` |
| Moderation hide revision | `tests/Feature/Forum/ForumModerationTest.php` |

## Status

GREEN when the PostgreSQL profile jobs above pass in CI; SQLite package checks remain the default profile gate.
