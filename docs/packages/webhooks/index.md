---
title: Webhooks
---
<!-- Generated from packages/webhooks/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Webhooks

Install `axiomasoft/chatom-webhooks`, then provision its component for every space:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

Default-space migrations ship with the package. Other storage owners receive thin migrations through schema sync. Configure table names through `Space::tables()` or the default space's `chatom.table_names` overrides before migrating.

## Commands

| Command | Purpose |
| --- | --- |
| `chatom:relay` | Completes open outbox intents and re-dispatches due retries and expired leases. |
| `chatom:redrive` | Re-queues dead deliveries; dry run by default, `--apply` to act. |
| `chatom:webhooks:egress-profile` | Assigns or clears the private egress profile of an endpoint. |

See [Webhooks & the outbox](/packages/webhooks/outbox-and-relay) for usage, receiver verification and secret storage.

## Query to index

Which index serves which query, for the tables this package owns. The full list lives in [Query to index](/reference/data-model#query-to-index).

| Query | Table | Index |
| --- | --- | --- |
| Deliveries to retry or lease | `webhook_deliveries` | `status_next_retry_idx`, `status_lease_idx` |
