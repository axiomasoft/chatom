# P11.2 Laravel packed consumer evidence

The live engine zip digest is recorded on the receipt. When `var/consumer-artifacts`
already contains a zip, that file is reused (it may differ from the committed P09
cell if artifacts were re-archived). CI stages `packages/core` the same way as
`scripts/test-consumer-install.sh` when the zip is absent. `p09_core_match` is
true only when the live digest equals `cell-php84-l13-sqlite-core`.

## Fixture

Readable surface: `examples/laravel-comments/`. Setup and assertions:
`scripts/laravel-comments-scenario-runner.php` plus
`scripts/test-laravel-reference-consumer.sh`.

Profile: PHP 8.4 + Laravel 13 + SQLite, core-only (`axioma-studio/chatom:0.1.0`).
Optional Redis, queue workers, Echo/WebSocket, and companion providers stay
absent.

## Commands actually run

`php artisan chatom:doctor` is documented, but the P09 engine zip used here
registers `install`, `make-panel`, `panel:migrations`, `prune`, and
`backfill-message-positions` — not `doctor`. The harness records that gap and
still proves config/route cache. Return path: P09 command surface vs docs
`REC-DOCTOR`.

## Journeys

| ID | What the packed app proved |
|:--|:--|
| UX01 | `Chatom::channels()->create` + `messages()->send/history` on the `comments` alias of `default`, then HTTP POST `?panel=comments`. Broadcast/storage/search/push stay `null`, presence `array`, queue `sync`. |
| UX03 | Overlapping channel UUID and name on `site_a` / `site_b` named SQLite connections. HTTP `?panel=` lists do not leak. `ReauthorizeScopedWork` restores `site_a`. Cache keys from `ScopeResolver` differ. |
| UX05 | `HeaderUserResolver`, per-panel models, `CommentsChannelPolicy`, `ChatManager::extend('broadcast', 'recording', ...)`, extra `RejectBlankComment` pipe (`blocked_comment`). |

## Docs

`docs/guide/quick-start.md` channel type `group` → `messaging` (built-ins are
`messaging`, `team`, `support`).

## Receipt

`tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json`

Default Pest reads that receipt and does not create-project. Live harness:
`CHATOM_PACKED_LARAVEL=1` or `composer test:laravel-consumer`.
