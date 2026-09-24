# P06 source register

Primary-source check for the claims D21 relies on. Discovery is not evidence.
Checked 2026-09-24. Rows marked `[UNVERIFIED]` were not read in this item.

## Query

The P06 design brief already recorded one Perplexity query as discovery only
(`brief/06-p06.md`). This item did not issue another query. The rows below are
pages fetched here or local files read here.

| ID | Source | Status | What was checked | Use in D21 |
|:--|:--|:--|:--|:--|
| P06-S01 | PostgreSQL 16 [SELECT](https://www.postgresql.org/docs/16/sql-select.html), locking clause | verified | `FOR UPDATE` locks selected rows until the transaction ends. `SKIP LOCKED` skips rows that cannot be locked immediately. The same page says that skip gives an inconsistent view and is not suitable for general-purpose work; it only avoids contention for queue-like consumers. | A claim query may use `SKIP LOCKED` so two workers do not block each other. That clause is not delivery, order, or exactly-once. Due rows remain visible to a later sweep. |
| P06-S02 | PostgreSQL 16 explicit locking, already fetched as P05-S01 | verified by citation | A row lock is held until the transaction ends. A lock taken after a savepoint is released if that savepoint rolls back. Session advisory locks survive rollback. | Fan-out rows commit or roll back with the domain transaction. An advisory lock is not the lease. |
| P06-S03 | PostgreSQL 16 error codes, already fetched as P05-S03 | verified by citation | `23505` is `unique_violation`. | Resume inserts the missing destination row. A unique `(event, destination revision)` hit is the existing attempt, not a second delivery. |
| P06-S04 | Installed `OutboxRelay::claimPending` and `fanOut` | verified local | The claim transaction sets `status = dispatched` before `fanOut`. `fanOut` then creates one `WebhookDelivery` per active subscribed endpoint and calls `Bus::dispatch`. Endpoints are loaded from the default connection, not from the panel connection named on the intent. | This is the N02 window D21 rejects: dispatched is not "every eligible destination row exists". A queue push is not the durable record. |
| P06-S05 | Installed `DeliverWebhook::recordSuccess` / `recordFailure` | verified local | HTTP success stores `delivered`. Failure stores `failed` with `next_retry_at`, or `dead` after `webhookMaxAttempts()`. `isTerminal` treats only `delivered` and `dead` as terminal. There is no `suppressed` status and no lease token. | Local `delivered` means this process observed a success response. It does not mean the receiver applied the event once. Suppression is a missing terminal outcome. Attempt counts in config are not adopted as the product budget. |
| P06-S06 | Installed `WebhookDispatcher::sign` | verified local | HMAC-SHA256 covers the serialized body only. The header name is `X-Chatom-Signature`. | P07 may keep or rename the header. D21 adds timestamp, event id, and destination revision to the signed input and does not freeze the JSON spelling. |
| P06-S07 | Installed `RelayCommand::redispatchDueRetries` | verified local | Due `failed` deliveries are re-dispatched onto the bus. The due time lives on the row. | The database row is the work. Enqueue is a wake-up. A lost job must be found again from `next_retry_at`. |
| P06-S08 | `docs/realtime/broadcasting.md` and `clients/client/src/realtime.ts`, `store.ts` | verified local | Broadcast is documented as after-commit best-effort. The client applies thin events onto a store that was loaded by HTTP history. | A socket notice is not acceptance. Recovery is a new scoped snapshot, not the history seek cursor and not `last_read_position`. |
| P06-S09 | [OWASP SSRF Prevention Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html) | verified | Case 2 is a user-controlled URL such as a webhook. An allowlist of every external host does not apply, because those hosts are not known ahead of time. The call must not target an internal, localhost, or link-local address. Filtering has to detect those ranges at the address that will be used. | Public HTTPS is the default. A private, loopback, or link-local destination is refused unless that revision is an explicit trusted exception. The check uses the resolved address, and a redirect is checked again. |
| P06-S10 | `findings/P00/compatibility-mode.md` | verified local | Mode is `migration/deprecation`. Private consumers are unknown. | D21 does not require a broker, does not rename the live webhook tables, and does not treat the current HMAC-of-body as already the signed input. P06.2–P06.6 change runtime under that mode. |

`[UNVERIFIED]`: S11 (Stripe webhooks), S14–S16 (Matrix and Zulip), and S30 (OpenTelemetry) were not fetched again. They stay comparisons. They are not the protocol.
