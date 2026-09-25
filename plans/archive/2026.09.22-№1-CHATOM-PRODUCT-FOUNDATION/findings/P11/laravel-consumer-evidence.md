# P11.2 Laravel packed consumer evidence

The harness rebuilds the engine zip from `packages/core` for every run. Both
the archive SHA-256 and package-source SHA-256 must match the current P09 core
cell before a green P11 receipt is written. Empty staging directories are
omitted so repeated archives have the same bytes.

## Fixture

Readable surface: `examples/laravel-comments/`. Setup and assertions:
`scripts/laravel-comments-scenario-runner.php` plus
`scripts/test-laravel-reference-consumer.sh`.

Profile: PHP 8.4 + Laravel 13 + SQLite, core-only (`axioma-studio/chatom:0.1.0`).
Optional Redis, queue workers, Echo/WebSocket, and companion providers stay
absent.

## Commands actually run

The P09 packed core smoke verifies `chatom:doctor` and `chatom:repair`
are registered. This consumer runs install, panel migrations, application
migrations, config cache and route cache, then its comments journeys.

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
