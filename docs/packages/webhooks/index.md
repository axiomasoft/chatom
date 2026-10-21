---
title: Webhooks
---
<!-- Generated from packages/webhooks/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Webhooks

Install `axiomasoft/chatom-webhooks`; it registers with the engine. To switch it off, list `chatom.webhooks` in `chatom.plugins.disabled`. Then provision its component for every space:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

Default-space migrations ship with the package. Other storage owners receive thin migrations through schema sync. Configure table names through `Space::tables()` or the default space's `chatom.table_names` overrides before migrating.

## Register an endpoint

Endpoints are managed from host code through `Chatom\Webhooks\Contracts\WebhookEndpoints`. The API performs no actor check, so authorize the caller in your own controller or command first.

```php
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Data\RegisterWebhookEndpoint;
use Chatom\Webhooks\Enums\WebhookEvent;

$endpoints = app(WebhookEndpoints::class);

$issued = $endpoints->register(new RegisterWebhookEndpoint(
    url: 'https://example.com/chatom/webhooks',
    events: [WebhookEvent::MessageCreated, WebhookEvent::MemberAdded],
));

$id = $issued->endpoint->id;          // store it to manage the endpoint later
$secret = $issued->secret->reveal();  // returned only here; give it to the receiver
```

The URL must be HTTPS and resolve to public addresses only; a private or reserved address fails with `InvalidCommandException` (`address_denied`). `rotateSecret($id)` issues the next secret version, `disable($id)` pauses delivery and `revoke($id)` retires the endpoint. Each method takes an optional `SpaceId`; `null` means the default space. An id that does not exist in the space throws `UnknownWebhookEndpointException`, and `find()` returns `null`.

## Commands

| Command | Purpose |
| --- | --- |
| `chatom:webhooks:retry` | Re-dispatches due delivery retries and expired leases (`--limit`). The outbox drain `chatom:relay` is a core command. |
| `chatom:webhooks:redrive` | Re-queues dead deliveries; dry run by default, `--apply` to act. |
| `chatom:webhooks:egress-profile` | Assigns or clears the private egress profile of an endpoint. |

See [Webhooks & the outbox](/packages/webhooks/outbox-and-relay) for usage, receiver verification and secret storage.

## Query to index

Which index serves which query, for the tables this package owns. The full list lives in [Query to index](/reference/data-model#query-to-index).

| Query | Table | Index |
| --- | --- | --- |
| Deliveries to retry or lease | `webhook_deliveries` | `status_next_retry_idx`, `status_lease_idx` |
