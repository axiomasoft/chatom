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

## Private egress profiles

Endpoints use the implicit `public` profile by default (`egress_profile = null`).
Private destinations need a named profile in `config/chatom-webhooks.php`:

```php
'egress' => [
    'profiles' => [
        'corp' => [
            'allowed_private_cidrs' => ['10.20.0.0/16'],
            'allowed_hosts' => ['hooks.internal'],
        ],
    ],
],
```

A profile name must match `^[a-z0-9][a-z0-9_-]{0,63}$`; `public` is reserved.
A private address must belong to a profile CIDR and, when `allowed_hosts` is nonempty,
its destination host must match an entry exactly. Public destinations remain allowed.
Wildcards, invalid CIDRs, and CIDRs overlapping the always-denied set fail configuration
compilation. Loopback, link-local, multicast, reserved addresses and cloud metadata
addresses and hostnames are always denied, including IPv4 embedded in IPv6, repeated
DNS resolution and each redirect hop. DNS answers are pinned for the HTTP request.
The NAT64 prefixes `64:ff9b::/96` and `64:ff9b:1::/48`, and the 6to4 prefix
`2002::/16`, are denied entirely, including addresses embedding public IPv4.
Use direct IPv4 or native IPv6 destinations instead of these translation prefixes.

Only an endpoint with `trusted_global` delivery scope and a finite scope allowlist
may use a private profile. An operator assigns or clears it with:

```bash
php artisan chatom:webhooks:egress-profile ENDPOINT_ID corp --space=default
php artisan chatom:webhooks:egress-profile ENDPOINT_ID --clear --space=default
```

Assignments increment the destination revision and record `egress_profile_changed`
with the endpoint, previous and next profiles, and actor `system:cli`. Pending deliveries
of the old revision are suppressed. Removing a profile from config suppresses endpoints
still referring to it as `egress_profile_unknown`.

Headless integrations using the internal `EndpointAudience::assignEgressProfile` operation
must define Laravel Gate ability `chatom.webhooks.manage-egress` (endpoint and proposed
profile arguments); an undefined or denied ability makes no endpoint or audit write.
Ordinary endpoint create/update cannot assign a private profile. No public endpoint
management API is provided. `chatom:doctor` reports `DOC-EGRESS-001` if a configured host
does not resolve, resolves outside its profile CIDRs, or resolves to an always-denied address.
