---
title: Webhooks & the outbox
release_truth: historical
---

# Webhooks & the outbox

::: warning Historical / delivery companion
This page describes outbox relay as it was written when delivery still lived in the engine tree. **Current packed identity:** `chatom:relay` belongs to `axioma-studio/chatom-delivery`, not to a core-only `axioma-studio/chatom` install (RED `DOC-RELAY-CORE-OPERATOR`, claim `REL-RELAY-AS-CORE` class=target). Do not copy these commands onto an engine-only [installation](/guide/installation) as current.

Operator diagnosis and dry-run repair for the engine are [Diagnosis](/guide/diagnosis) and [Recovery](/guide/recovery).
:::

```sh chatom-claim=REL-RELAY-AS-CORE class=target
php artisan chatom:relay
```

Chatom delivers domain events to your HTTP endpoints reliably: every event is first written to a **transactional outbox** in the same database transaction as the message that produced it, then drained and delivered by a single relay process with at-least-once semantics, exponential backoff, a dead-letter state and automatic endpoint disabling. This page covers the full path — from the outbox write, through `chatom:relay`, to signature verification on your receiver and `chatom:prune` retention.

::: tip Webhooks vs. realtime broadcast
Webhooks are the **reliable, durable, server-to-server** channel. They are independent of [realtime broadcasting](./broadcasting), which is a low-latency, best-effort, after-commit fan-out to connected clients and is **not** replayed. A broadcast that nobody is listening for is lost; a webhook event is staged in the outbox and retried until it is delivered or dead-lettered.
:::

## The transactional outbox

When a message is sent, the whole send pipeline runs inside **one** `DB::transaction` (see [channels & messages](/concepts/channels-and-messages)). The `PersistMessage` pipe writes the message row, and a later pipe — `TriggerWebhooks` — stages the webhook event by writing a row to the **outbox table** (`chatom_outbox` by default). Because both writes share the same transaction, they commit together or not at all:

- A message that is persisted **always** has its outbox row.
- A send that rolls back (authorization failure, rate limit, oversized attachment) writes **neither** the message nor the outbox row.

This is the classic transactional-outbox pattern: no event is ever staged for an effect that did not happen, and no effect ever happens without its event being staged. The HTTP delivery itself is deliberately **not** done here — staging is synchronous and atomic; delivery (retries, backoff, signing, DLQ) is the relay's job.

```php
// Chatom\Pipeline\Pipes\TriggerWebhooks — runs after PersistMessage,
// inside the send transaction.
$this->webhooks->dispatch(
    event: WebhookEvent::MessageCreated,
    payload: [
        'event_id'   => "message.created:{$message->getKey()}",
        'message_id' => (string) $message->getKey(),
        'channel_id' => $data->channelId,
        'sender_id'  => (string) $data->sender->getChatomId(),
        'type'       => $message->type->value,
        'body'       => $message->body,
    ],
    panel: $data->panel,
);
```

### Staging is idempotent

`WebhookDispatcher::dispatch()` is keyed by `event_id`. If the caller supplies an `event_id` in the payload (as `TriggerWebhooks` does — `message.created:{id}`), a re-dispatch of the same event is a **no-op**: the dispatcher checks for an existing outbox row with that `event_id` and returns silently. Without a supplied `event_id`, a fresh `uuid7` is generated, so unkeyed events still stage exactly one row each.

```php
// Chatom\Services\Webhooks\WebhookDispatcher::dispatch()
$eventId = $this->eventId(event: $event, payload: $payload);

if ($outboxClass::query()->where('event_id', $eventId)->exists()) {
    return; // already staged — idempotent
}

$outboxClass::query()->create([
    'event_id'     => $eventId,
    'panel'        => $panel ?? 'default',
    'topic'        => $payload['channel_id'] ?? null,
    'event'        => $event->value,
    'payload'      => $payload,
    'available_at' => now(),
    'status'       => 'pending',
    'attempts'     => 0,
]);
```

The `WebhookDispatcher` is a thin side-effect service. It is **not** exposed via the `Chatom` facade — it is injected where it is needed (the `TriggerWebhooks` pipe, or your own code). It makes no business decisions and never accepts a `Request`.

### Outbox row shape

The outbox table (`Chatom\Models\Webhooks\OutboxMessage`) carries:

| Column | Type | Meaning |
|---|---|---|
| `event_id` | string, unique | Idempotency key for staging. |
| `panel` | string | Originating [panel](/concepts/panels) (`default` if none). |
| `topic` | string \| null | Channel id, for routing/inspection. |
| `event` | string | The `WebhookEvent` wire value (e.g. `message.created`). |
| `payload` | json | The event body delivered to endpoints. |
| `available_at` | timestamp | When the row becomes eligible to drain. |
| `dispatched_at` | timestamp \| null | When the relay fanned it out. |
| `status` | string | `pending` → `dispatched`. |
| `attempts` | int | Reserved bookkeeping. |

There is a `(status, available_at)` index so the relay's "pending and due" scan stays cheap.

## The relay: `chatom:relay`

`chatom:relay` is the **tick** of the reliable webhook channel. It does two things every run, and it is the **single owner of retries**.

```bash
php artisan chatom:relay            # drain up to 100 outbox rows + re-arm due retries
php artisan chatom:relay --limit=500
```

### 1. Drain the outbox into deliveries

`OutboxRelay::process()` reads pending outbox rows that are due (`status = 'pending'` and `available_at <= now()`), oldest first, up to `--limit`. The read-and-flip happens inside a `DB::transaction` under a `lockForUpdate()` row lock, then each claimed row is flipped to `dispatched`. This makes draining safe under concurrency: two overlapping ticks (or two workers) can never fan the same outbox row out twice.

For each claimed outbox row, the relay looks up every **active** endpoint (`is_active = true`) whose subscription list contains that event, and creates one `WebhookDelivery` row per `(event, endpoint)` pair with `status = 'pending'`, `attempts = 0`, `next_retry_at = now()`. It then dispatches a `DeliverWebhook` job per delivery.

::: tip Subscription matching
An endpoint's `events` column is a JSON array of `WebhookEvent` wire values. Matching is done in PHP (`in_array(...)`) to stay portable across the supported database drivers, so there is no DB-specific JSON-contains query to worry about.
:::

### 2. Re-arm due retries

Before draining, the same tick re-dispatches any delivery that is **non-terminal and due** — `status IN ('pending','failed')`, `next_retry_at IS NOT NULL`, and `next_retry_at <= now()`. Terminal deliveries (`delivered`, `dead`) are skipped.

This "due-retry sweep" is the **only** thing that re-arms a failed delivery. The `DeliverWebhook` job **never self-releases** back onto the queue. That single-owner design is deliberate: a running worker and a scheduled relay can't both re-arm the same failed row, so there is no double-POST and no `attempts` race. The relay is needed to drain the outbox anyway, so it doubles as the natural retry heartbeat.

::: warning Schedule it without overlapping
Run the relay on a short schedule (or as a long-running loop). Because the retry sweep re-arms due rows, schedule it `withoutOverlapping()` so two ticks can't re-dispatch the same due delivery at the same instant. Chatom registers the command but does **not** schedule it for you — wire it into your app's scheduler.
:::

```php
// app/Console/Kernel.php (or routes/console.php / bootstrap/app.php in Laravel 11+)
$schedule->command('chatom:relay')->everyMinute()->withoutOverlapping();
$schedule->command('chatom:prune')->daily();
```

## Delivery: at-least-once, backoff, DLQ

`Chatom\Jobs\DeliverWebhook` delivers **one** `WebhookDelivery` to its endpoint over a signed HTTP `POST`. It is idempotent on the delivery row: a job for an already-terminal delivery (`delivered` or `dead`) is a no-op, so a re-dispatch never double-delivers.

The request:

```php
Http::timeout(Config::webhookTimeout()) // chatom.webhooks.timeout, default 10s
    ->withHeaders([
        'Content-Type'       => 'application/json',
        'X-Chatom-Event'     => $delivery->event,                    // e.g. "message.created"
        'X-Chatom-Signature' => $dispatcher->sign($body, $endpoint->signing_secret),
    ])
    ->withBody($body, 'application/json')
    ->post($endpoint->url);
```

The outcome drives a small state machine on the delivery row:

| Outcome | Delivery effect | Endpoint effect |
|---|---|---|
| **2xx** | `status = delivered`, `attempts++`, `next_retry_at = null`, `last_error = null` | `last_triggered_at = now()`, `failure_count` reset to `0` |
| **non-2xx or transport exception**, attempts left | `status = failed`, `attempts++`, `next_retry_at = now() + backoff`, `last_error` recorded | — |
| **non-2xx or transport exception**, budget spent | `status = dead` (DLQ), `attempts++`, `next_retry_at = null`, `last_error` recorded | `failure_count++`, auto-disabled past threshold |

"Successful" means an HTTP **2xx** (`$response->successful()`). Any other status, or a thrown transport error (timeout, connection refused, DNS), counts as a failed attempt.

### Exponential backoff

After a failed attempt, the next retry is parked at `now() + backoff`, where the delay comes from the configured schedule indexed by the 1-based attempt number. The default schedule is `[10, 30, 60, 300]` seconds; once attempts run past the tail, the **last** entry caps every further wait.

A delivery is retried while `attempts < chatom.webhooks.max_attempts` (default `5`). The relay's due-retry sweep is what actually re-dispatches the parked `failed` row once `next_retry_at` has passed — the job does not schedule itself.

### Dead-letter queue

When the attempt budget is spent (`attempts >= max_attempts`), the delivery is parked **`dead`** with `next_retry_at = null`. Dead deliveries are terminal: the relay never re-arms them and the job no-ops on re-entry. They remain in `chatom_webhook_deliveries` (with the final `last_error`) for inspection until pruned, forming a queryable dead-letter queue.

```php
// Inspect dead-lettered deliveries
use Chatom\Models\Webhooks\WebhookDelivery;

WebhookDelivery::query()
    ->where('status', 'dead')
    ->latest()
    ->get(['endpoint_id', 'event', 'attempts', 'last_error', 'created_at']);
```

### Endpoint auto-disable (circuit breaker)

A successful delivery resets the endpoint's `failure_count` to `0`. Each time a delivery to that endpoint is dead-lettered, `failure_count` is incremented. Once it reaches `chatom.webhooks.disable_after_failures` (default `10`) **consecutive** failures, the endpoint's `is_active` flips to `false` and the relay stops fanning new events out to it. This is a circuit breaker against a permanently broken receiver — it protects both your queue and the receiver from a flood of doomed retries.

::: warning Re-enabling a disabled endpoint
Auto-disable is not reversed automatically. Fix the receiver, then set `is_active = true` (and optionally reset `failure_count = 0`) on the `WebhookEndpoint` row to resume delivery.
:::

```php
use Chatom\Models\Webhooks\WebhookEndpoint;

$endpoint->forceFill([
    'is_active'     => true,
    'failure_count' => 0,
])->save();
```

## Signing & verification

Every delivery `POST` carries two headers your receiver should use:

- **`X-Chatom-Event`** — the event wire name (e.g. `message.created`), so you can route without parsing the body.
- **`X-Chatom-Signature`** — an **HMAC-SHA256** hex digest of the **exact raw JSON body**, keyed by that endpoint's `signing_secret`.

The signature is computed over the byte-for-byte body that is sent, so verification on your side must hash the **raw request body** (not a re-encoded copy):

```php
// Chatom\Services\Webhooks\WebhookDispatcher::sign()
hash_hmac(algo: 'sha256', data: $body, key: $secret);
```

### Receiver verification example

::: code-group

```php [Laravel receiver]
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

Route::post('/webhooks/chatom', function (Request $request) {
    $secret = config('services.chatom.webhook_secret');

    // Hash the RAW body, byte-for-byte, exactly as chatom signed it.
    $expected = hash_hmac('sha256', $request->getContent(), $secret);
    $provided = (string) $request->header('X-Chatom-Signature');

    // Constant-time compare to avoid timing leaks.
    if (! hash_equals($expected, $provided)) {
        abort(Response::HTTP_UNAUTHORIZED, 'Invalid signature');
    }

    $event   = $request->header('X-Chatom-Event'); // e.g. "message.created"
    $payload = $request->json()->all();

    match ($event) {
        'message.created' => handleMessageCreated($payload),
        'channel.created' => handleChannelCreated($payload),
        default           => null,
    };

    // Return 2xx promptly so chatom marks the delivery delivered.
    return response()->noContent();
});
```

```php [Plain PHP receiver]
$secret  = getenv('CHATOM_WEBHOOK_SECRET');
$body    = file_get_contents('php://input');
$expected = hash_hmac('sha256', $body, $secret);
$provided = $_SERVER['HTTP_X_CHATOM_SIGNATURE'] ?? '';

if (! hash_equals($expected, $provided)) {
    http_response_code(401);
    exit('Invalid signature');
}

$event   = $_SERVER['HTTP_X_CHATOM_EVENT'] ?? '';
$payload = json_decode($body, true);

// ... handle, then 2xx ...
http_response_code(204);
```

:::

::: tip Receiver checklist
- **Verify the signature** with `hash_equals` (constant-time) against the **raw** body.
- **Return 2xx fast.** Any non-2xx triggers a retry; a slow response can hit the delivery timeout (`chatom.webhooks.timeout`, default 10s) and be counted as a failure.
- **Be idempotent.** Delivery is **at-least-once** — the same event can legitimately arrive more than once (e.g. a retry after your 2xx was lost in transit). De-duplicate on a stable key from the payload (such as `message_id`).
- **Do heavy work async.** Acknowledge first, process on your own queue.
:::

## Retention: `chatom:prune`

Settled webhook plumbing accumulates. `chatom:prune` reclaims it, keeping only history older than the retention window. **Active work is never touched** — only fully settled rows are removed:

- **Outbox rows** with `status = 'dispatched'` older than the cutoff.
- **Deliveries** with `status IN ('delivered','dead')` older than the cutoff.

`pending` / `failed` deliveries and `pending` outbox rows are always kept, regardless of age, so nothing in flight is ever pruned out from under the relay.

```bash
php artisan chatom:prune              # use chatom.webhooks.retention_days (default 30)
php artisan chatom:prune --days=7     # override the window
```

The cutoff is `now()->subDays($days)` compared against each row's `created_at`. Run it on a daily schedule.

## Webhook event list

The events you can subscribe an endpoint to are the cases of `Chatom\Enums\Webhooks\WebhookEvent`. The string value is both the wire name carried in `X-Chatom-Event` / the payload and the value you list in an endpoint's `events` array.

| Enum case | Wire value |
|---|---|
| `MessageCreated` | `message.created` |
| `MessageUpdated` | `message.updated` |
| `MessageDeleted` | `message.deleted` |
| `ChannelCreated` | `channel.created` |
| `ChannelUpdated` | `channel.updated` |
| `MemberAdded` | `member.added` |
| `MemberRemoved` | `member.removed` |
| `ReactionAdded` | `reaction.added` |
| `MessageRead` | `message.read` |

::: warning Wired events
The `WebhookEvent` enum defines the full vocabulary, but in the bundled core pipeline only `message.created` is staged automatically (by the `TriggerWebhooks` send pipe). The remaining events are first-class members of the protocol; stage them from your own listeners or pipes by calling `WebhookDispatcher::dispatch()` with the matching case. See [events & console commands](/reference/events-and-commands) for the domain events you can hook onto.
:::

## Registering an endpoint

There is no REST surface for endpoint management in the core — manage `WebhookEndpoint` rows directly (seeders, a custom admin screen, tinker). Generate a strong `signing_secret` and share it with the receiver out of band.

```php
use Chatom\Models\Webhooks\WebhookEndpoint;
use Illuminate\Support\Str;

WebhookEndpoint::query()->create([
    'url'            => 'https://example.test/webhooks/chatom',
    'events'         => ['message.created', 'channel.created'],
    'signing_secret' => Str::random(64),
    'is_active'      => true,
    'failure_count'  => 0,
]);
```

::: tip Custom models & tables
Endpoint, delivery and outbox models and table names are all configurable under `chatom.models.*` and `chatom.table_names.*`. Resolve them through `Chatom\Support\Config::model('webhook_endpoint')` etc. rather than referencing the default classes directly, so your overrides are honoured. See [configuration](/guide/configuration).
:::

## Configuration

All webhook tunables live under the `webhooks` key of `config/chatom.php`:

| Key | Env | Default | Purpose |
|---|---|---|---|
| `webhooks.timeout` | `CHATOM_WEBHOOK_TIMEOUT` | `10` | HTTP timeout (seconds) for one delivery POST. |
| `webhooks.max_attempts` | `CHATOM_WEBHOOK_MAX_ATTEMPTS` | `5` | Total attempts before a delivery is dead-lettered. |
| `webhooks.backoff` | — | `[10, 30, 60, 300]` | Retry delay (seconds) by attempt; last entry caps. |
| `webhooks.disable_after_failures` | `CHATOM_WEBHOOK_DISABLE_AFTER` | `10` | Consecutive dead-letters before an endpoint auto-disables. |
| `webhooks.retention_days` | `CHATOM_WEBHOOK_RETENTION_DAYS` | `30` | Age past which `chatom:prune` reclaims settled rows. |

## End-to-end summary

1. A message is sent. Inside one transaction, `PersistMessage` writes the message and `TriggerWebhooks` stages an outbox row (`message.created`, idempotent by `event_id`). Both commit together or roll back together.
2. `chatom:relay` ticks: it re-arms due retries, then claims pending outbox rows under a row lock, flips them to `dispatched`, and creates one `WebhookDelivery` + `DeliverWebhook` job per subscribed active endpoint.
3. `DeliverWebhook` POSTs the signed payload (`X-Chatom-Signature`, `X-Chatom-Event`). 2xx → `delivered` and the endpoint's failure counter resets. Otherwise the delivery is parked `failed` with a backoff `next_retry_at` (relay re-arms it) until the attempt budget is spent, then `dead` (DLQ) and the endpoint's failure counter bumps — auto-disabling it past the threshold.
4. Your receiver verifies the HMAC over the raw body, de-duplicates, and returns 2xx fast.
5. `chatom:prune` reclaims settled outbox and terminal delivery history past the retention window.

## Related

- [Realtime broadcasting](./broadcasting) — the low-latency, best-effort sibling channel.
- [Events & console commands](/reference/events-and-commands) — the domain events and the full command list.
- [Configuration](/guide/configuration) — models, table names and driver wiring.
- [Panels](/concepts/panels) — per-panel isolation that the outbox `panel` column carries.
