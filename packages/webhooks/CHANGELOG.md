# Changelog

## [1.0.0] - Unreleased

- Add append-only V2 composite delivery indexes (`2026_12_12_000201_add_high_scale_webhook_indexes`), debounce `last_triggered_at` updates, chunk `WebhookDeliveryPruner` deletions and `WebhookPurgeGuard` status updates, bound `retry` command batches, support optional space scoping in `DlqRedrive`, add `WebhookCircuitBreaker` for repeated endpoint failures, and enforce response body size, connect timeout, wall-clock redirect deadline, and explicit IPv4-mapped IPv6 egress checks.

- Read the attempt count from the writer after claiming a delivery. Move exhausted leases to the dead-letter queue once and clear the lease consistently on settlement.

- Preserve fanout integrity failures, fence invalid payload attempts, and report pending outbox age through the core owner port. Keep pinned delivery independent of ambient proxies and refuse additional nonpublic address ranges.

- Recheck the current endpoint revision, subscription, scope and disable/revocation state after DNS and signing-store IO, immediately before each HTTP request including redirects. Suppress stale deliveries through the existing ledger without sending their payloads.

- Veto purge for claimable `retryable` and `failed` work as well as pending/leased work. Lock only matching message deliveries during the veto and erase stages, keeping unrelated deliveries independent and preventing redrive between veto and cleanup.

- Match native message event `id` as well as legacy `message_id` in purge vetoes. Erase settled payloads and free-form diagnostics through the existing purge member; retain delivered evidence and suppress dead retries without changing endpoint or delivery identities.

- Migrate compiler registrations to explicit identities. Webhook worker diagnostics use their own `chatom.webhooks.worker` slice; core `DOC-WORKER` stays separate. Section identity `chatom-webhooks.storage` still reads the existing `chatom-webhooks` config root.

- Endpoint lifecycle changes, secret rotation and operator DLQ redrive now record `AuditIntents` in their owning local transaction. Audit IDs/time survive transaction retries, payloads exclude endpoint credentials, and remote sink failures do not undo committed mutations. The existing default-ledger DLQ CLI and webhook delivery identities remain unchanged.

- Exclude core's internal durable broadcast snapshots from shared webhook data, including embedded viewer projections. Webhook event identities, payload fields and the package delivery ledger remain unchanged.

- Refuse nonshared event families during fanout and payload projection, including new Forum Process facts. Shared integration events forward only their captured public envelope, preserve the exact family key/event ID, apply endpoint data allowlists and recheck originating scope/current stream visibility. Existing Webhooks delivery storage remains the sole webhook ledger.

- Migrate the purge veto to `MessagePurgeParticipant` with immutable message identity; pending/leased delivery blocking and delivery/egress behavior remain.

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `webhooks/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- Extracted from axiomasoft/chatom. Install with `composer require axiomasoft/chatom-webhooks`; PHP cURL is required.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
