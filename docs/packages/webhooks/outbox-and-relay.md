---
title: Webhooks & the outbox
---
<!-- Generated from packages/webhooks/docs/outbox-and-relay.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Webhooks & the outbox

Install `axiomasoft/chatom-webhooks` to add webhook delivery to Chatom:

```sh
composer require axiomasoft/chatom-webhooks
php artisan chatom:schema:sync
php artisan migrate
```

Laravel discovers its provider and registers `chatom.webhooks`. There is no npm package. Core owns the transactional outbox; webhooks owns endpoint and delivery tables and registers `chatom:webhooks:retry` and `chatom:webhooks:redrive`; the outbox drain `chatom:relay` is a core command. A core-only installation stages events as settled outbox rows when no consumer records work. See [Installation](/getting-started/installation) for the package split.

## Delivery path

With the webhooks package installed and webhooks enabled, a domain operation stages an event intent and its eligible destination rows on the space's database connection. These writes commit with the domain operation. Jobs are dispatched after commit. The outbox retains an open intent if a process stops before fan-out completes; the relay finishes it on a later tick. An `event_id` and destination revision identify each delivery.

Run the relay and the retry sweep on a short schedule and run a queue worker for the delivery jobs:

```bash
php artisan chatom:relay
php artisan chatom:webhooks:retry
php artisan queue:work
```

`chatom:relay` (core) completes open outbox intents, and the webhook consumer fans them out into deliveries. `chatom:webhooks:retry` re-dispatches due retries, including expired leases. Schedule both with Laravel's `withoutOverlapping()` guard. Webhook delivery is at least once, so receivers must deduplicate by the stable event and delivery identifiers.

A delivery moves through `pending`, `leased`, then `delivered`, `retryable`, `dead` or `suppressed`. The delivery gate may suppress an attempt when the endpoint or audience policy no longer permits it. A dead attempt stays in the dead-letter queue until an operator inspects it. [Recovery](/operations/recovery) documents dry-run and explicit `--apply` redrive; suppressed and leased attempts cannot be redriven.

## Thin payloads and `GET /messages/{message}`

Webhook payloads are thin server-to-server facts: they carry the envelope and the event's identifying fields, not the rich document or any viewer state. The optional realtime-only fields `content` and `partial` ([Broadcasting](/packages/core/broadcasting#payload-budget-and-partial-delivery)) do not change webhook payloads. A receiver that needs the full message reads `GET /messages/{message}` (operation `chatom.messages.show`) with its own credentials and the same revision checks it uses for any other read.

## Receiver verification

The body is a CloudEvents 1.0 structured envelope, sent as `application/cloudevents+json; charset=utf-8`. Endpoint subscriptions use wire keys such as `message.created`; the version-1 envelope uses `type: chatom.message.created` and `dataschema: urn:chatom:event:chatom.message.created:1`. Resource fields live inside `data`, including typed actor roles such as `sender: { "type": "user", "id": "42" }`. Space and origin metadata live in `chatomspace`, `chatomactor`, and `chatomorigin`.

Webhook envelopes contain shared facts. Viewer fields such as `viewer_state`, `unread_count`, and `voted` are excluded; viewer and ephemeral event families are not webhook subscriptions. See [Event wire contract](/reference/events-wire) and [Wire versioning](/reference/wire-versioning).
Delivery follows [Standard Webhooks v1](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md):

| Header | Meaning |
|:--|:--|
| `webhook-id` | Envelope `id`; stable across retries, redrive and destinations |
| `webhook-timestamp` | Attempt time, Unix seconds |
| `webhook-signature` | `v1,<base64-HMAC>`; current key first, previous key second during grace |
| `chatom-delivery-id` | Informational delivery identity |
| `chatom-endpoint-revision` | Informational destination revision |
| `chatom-key-version` | Informational current key version |

Only id, timestamp and exact raw body bytes are authenticated. The HMAC-SHA256 input is
`{id}.{timestamp}.{body}`; the key is the base64-decoded remainder of the `whsec_` secret.
Redirect hops reuse the body and signature; a retry gets a fresh timestamp. Receivers verify
the raw body before parsing and deduplicate the verified envelope `(source, id)` per consumer. Within one source, `webhook-id` is the stable event id.
Use the reference libraries, which reject old timestamps and mismatched signatures:

```php
// composer require standard-webhooks/standard-webhooks
$event = (new \StandardWebhooks\Webhook($secret))->verify($request->getContent(), [
    'webhook-id' => $request->header('webhook-id'),
    'webhook-timestamp' => $request->header('webhook-timestamp'),
    'webhook-signature' => $request->header('webhook-signature'),
]);
```

```ts
// npm install standardwebhooks
import { Webhook } from "standardwebhooks";
const event = new Webhook(secret).verify(rawBody, {
  "webhook-id": headers["webhook-id"],
  "webhook-timestamp": headers["webhook-timestamp"],
  "webhook-signature": headers["webhook-signature"],
});
```

Keep endpoint URLs and signing keys private. Configure endpoint subscriptions and audience scope before enabling an endpoint; delivery rechecks that policy at send time. [Privacy](/guides/privacy) covers logging limits.

## Operations

Use `php artisan chatom:doctor --format=json` for read-only backlog and worker diagnostics. `php artisan chatom:prune` removes settled/fanned outbox rows (including legacy dispatched rows) and delivered/dead delivery rows after the configured retention window while preserving pending work and idempotency receipts. [Diagnosis](/operations/diagnosis) explains the codes, and [Recovery](/operations/recovery) covers repair, redrive and restore rehearsal.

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
Ordinary endpoint create/update cannot assign a private profile; the public
[`WebhookEndpoints`](/packages/webhooks/#register-an-endpoint) API never does. Updates validate the current locked endpoint, retain fields
omitted from the update, and increment its current revision. Audit recording runs
before the update transaction commits, so a recording failure rolls the endpoint
change back. The default recorder keeps the trail on the application's connection.
`chatom:doctor` reports `DOC-EGRESS-001` if a configured host
does not resolve, resolves outside its profile CIDRs, or resolves to an always-denied address.

## Secret storage

Signing keys are accessed through `Chatom\Webhooks\Contracts\WebhookSecretStore`:
`current(string $endpointId): Secret`, `previous(string $endpointId, DateTimeImmutable $at): ?Secret`,
and `rotate(string $endpointId, Secret $next, DateTimeImmutable $graceUntil): int`.
Unknown identities throw `UnknownWebhookEndpointException`. The default store uses the existing
Laravel encrypted columns. Rotation increments the stored version, retains only the latest previous
key until strictly before the grace deadline, bumps the destination revision, and audits
`secret_rotated` with the endpoint id and version. During grace, a fresh delivery verifies with either key; after expiry it verifies only with the current key.

`Secret::fromString($value, $version)` requires a `whsec_` prefix and base64 decoding to 24–64 bytes, otherwise it throws `InvalidArgumentException('secret_format')`. Internal endpoint creation and rotation generate a fresh random 32-byte key when the secret is omitted. Only `reveal()` returns plaintext;
printing, debugging and JSON redact it, object exports contain no plaintext, and serialization or
reconstruction throws `LogicException`. Keep keys out of jobs, events, caches, logs and exception
messages. The delivery job carries only delivery and space identifiers. Transport failure text is
recorded as `webhook_transport_failed`, so exceptions from a host store cannot expose its key.

A host can provide its own KMS/Vault implementation (keys must be provisioned by the host) in a
service provider. The package uses `bindIf`, preserving an existing binding:

```php
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;

$this->app->bind(WebhookSecretStore::class, App\Security\VaultWebhookSecretStore::class);

// Inside the host adapter's current() method:
return Secret::fromString(
    value: $vault->readWebhookKey($endpointId),
    version: $vault->readWebhookKeyVersion($endpointId),
);
```

The host adapter implements all three methods, including atomic version increments and the strict
grace deadline for `previous()`. An external vault write and the database audit do not share a
transaction; the host owns recovery if its vault succeeds but audit persistence fails.
