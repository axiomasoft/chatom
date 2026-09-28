---
title: Webhooks & the outbox
release_truth: current
---

# Webhooks & the outbox

Install `axiomasoft/chatom-webhooks` to add webhook delivery to Chatom. Core owns the transactional outbox; webhooks owns endpoint and delivery tables and registers `chatom:relay` and `chatom:redrive`. A core-only installation stages events as settled outbox rows when no consumer records work. See [Installation](/guide/installation) for the package split.

## Delivery path

With the webhooks package installed and webhooks enabled, a domain operation stages an event intent and its eligible destination rows on the space's database connection. These writes commit with the domain operation. Jobs are dispatched after commit. The outbox retains an open intent if a process stops before fan-out completes; the relay finishes it on a later tick. An `event_id` and destination revision identify each delivery.

Run the relay on a short schedule and run a queue worker for the delivery jobs:

```bash
php artisan chatom:relay
php artisan queue:work
```

The relay completes open outbox intents and re-dispatches due retries, including expired leases. Schedule `chatom:relay` with Laravel's `withoutOverlapping()` guard. Webhook delivery is at least once, so receivers must deduplicate by the stable event and delivery identifiers.

A delivery moves through `pending`, `leased`, then `delivered`, `retryable`, `dead` or `suppressed`. The delivery gate may suppress an attempt when the endpoint or audience policy no longer permits it. A dead attempt stays in the dead-letter queue until an operator inspects it. [Recovery](/guide/recovery) documents dry-run and explicit `--apply` redrive; suppressed and leased attempts cannot be redriven.

## Receiver verification

The POST includes `X-Chatom-Event`, `X-Chatom-Event-Id`, `X-Chatom-Delivery-Id`, `X-Chatom-Timestamp`, `X-Chatom-Key-Version`, `X-Chatom-Destination` and `X-Chatom-Signature`. The signature is a versioned HMAC over the exact body and those identity fields. Verify it with the current and, during its grace period, previous endpoint signing key. Reject timestamps outside the configured replay window and duplicate delivery IDs. The canonical byte sequence is defined by `Chatom\Webhooks\Internal\Services\WebhookSignature`; hashing the body alone does not verify a current delivery.

Keep endpoint URLs and signing keys private. Configure endpoint subscriptions and audience scope before enabling an endpoint; delivery rechecks that policy at send time. [Privacy](/guide/privacy) covers logging limits.

## Operations

Use `php artisan chatom:doctor --format=json` for read-only backlog and worker diagnostics. `php artisan chatom:prune` removes legacy dispatched outbox and terminal delivery rows after the configured retention window while preserving pending work and idempotency receipts. [Diagnosis](/guide/diagnosis) explains the codes, and [Recovery](/guide/recovery) covers repair, redrive and restore rehearsal.
