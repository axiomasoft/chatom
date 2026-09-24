# P06.2 intent fan-out

Same-connection seam is `EventIntentFanout`. The domain transaction inserts the intent and one delivery per eligible destination revision (`event_id` × `endpoint:revision`) before commit. A thrown fault rolls both back. Re-staging the same event id does not insert a second intent. No eligible endpoint settles the intent. An endpoint whose `storage_connection` is not the panel connection is skipped unless `allow_cross_scope` is set.

The relay claims `pending`/`open` rows, finishes fan-out inside that claim, and enqueues `DeliverWebhook` only after commit. PostgreSQL claims use `SKIP LOCKED`. SQLite keeps the explicit row lock without skip-locked.

`tests/Feature/EventIntentFanoutTest.php` and `tests/Feature/OutboxRelayTest.php` passed on SQLite. `tests/Feature/Evidence/PostgresOutboxFanoutCrashTest.php` is the PostgreSQL identity proof and skips unless `DB_CONNECTION=pgsql`.
