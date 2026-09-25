# P06.3 delivery attempts

`DeliveryAttempt` claims a due row with a fresh lease token and expiry, then HTTP runs outside the lock. Success, retry, and dead are compare-and-set on delivery id + `leased` + token. A stale token changes nothing. The relay sweep is the retry owner and does not wake an unexpired lease. `suppressed` is a separate terminal state and is not a transport failure.

`lease_seconds` must be greater than `timeout`; a shorter lease throws before a claim. `tests/Feature/DeliveryAttemptTest.php` and `tests/Feature/DeliverWebhookTest.php` passed on SQLite and on PostgreSQL 16 `chatom_test`. A stale token does not overwrite the newer lease.
