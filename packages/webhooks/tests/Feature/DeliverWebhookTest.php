<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Plugins;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Drives the reliable webhook delivery half at the job level: DeliverWebhook
 * POSTs the signed payload over HTTP and persists the delivery's retry bookkeeping.
 *
 * HTTP is faked (Http::fake), so no socket opens; the job runs synchronously by
 * resolving it and invoking handle() with the real WebhookDispatcher (whose sign()
 * we re-derive to assert the webhook-signature header byte-for-byte). The queue
 * release() on backoff is a no-op under a direct handle() call (no underlying
 * \Illuminate\Contracts\Queue\Job), so re-driving handle() walks the delivery from
 * failed -> ... -> dead exactly as a queue worker would on each retry.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Fixtures — endpoint + pending delivery on the default space
// ---------------------------------------------------------------------------

function webhookEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default',
        'url' => 'https://hooks.test/receive',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'failure_count' => 0,
    ], $attributes));
}

function pendingDelivery(WebhookEndpoint $endpoint, array $attributes = []): WebhookDelivery
{
    return WebhookDelivery::query()->create(array_merge([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'test-event',
        'payload' => ['message_id' => 'm-1', 'channel_id' => '298a664f-356e-310d-baf9-117a0d108b1e'],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ], $attributes));
}

/**
 * Resolve the delivery job and run it synchronously against the faked HTTP client.
 */
function bindPublicDns(): void
{
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);
}

function runDeliver(WebhookDelivery $delivery): void
{
    bindPublicDns();

    (new DeliverWebhook(deliveryId: (string) $delivery->getKey()))
        ->handle(app(WebhookDispatcher::class));
}

it('pauses a previously queued delivery while the installed plugin is globally disabled and resumes it afterwards', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);
    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);
    $beforeDelivery = $delivery->refresh()->getRawOriginal();
    $beforeEndpoint = $endpoint->refresh()->getRawOriginal();
    $fake = Queue::fake()->serializeAndRestore();
    Queue::push(new DeliverWebhook((string) $delivery->getKey()));
    $job = $fake->pushed(DeliverWebhook::class)->first();
    expect($job)->toBeInstanceOf(DeliverWebhook::class);

    ChatomConfig::set('chatom.plugins.disabled', [WebhooksPlugin::ID]);
    expect(Plugins::registered(app()))->toContain(WebhooksPlugin::class)
        ->and(app(GraphView::class)->order)->not->toContain(WebhooksPlugin::ID);

    $connection = $delivery->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $job->handle(app(WebhookDispatcher::class));
    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();

    expect($queries)->toBe([]);
    Http::assertNothingSent();
    expect($delivery->refresh()->getRawOriginal())->toBe($beforeDelivery)
        ->and($endpoint->refresh()->getRawOriginal())->toBe($beforeEndpoint);

    ChatomConfig::set('chatom.plugins.disabled', []);
    bindPublicDns();
    expect(app(GraphView::class)->order)->toContain(WebhooksPlugin::ID);
    $job->handle(app(WebhookDispatcher::class));
    expect($delivery->refresh()->status)->toBe('delivered')
        ->and($delivery->attempts)->toBe(1);

    $job->handle(app(WebhookDispatcher::class));
    expect($delivery->refresh()->attempts)->toBe(1);
    Http::assertSentCount(1);
});

// ---------------------------------------------------------------------------
// 2xx — delivered, signed, endpoint touched + failure_count reset
// ---------------------------------------------------------------------------

it('marks the delivery delivered and sends the signed, evented POST on a 2xx', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);

    // A prior failure to prove the success path resets it and stamps the endpoint.
    $endpoint = webhookEndpoint(['failure_count' => 3]);
    $delivery = pendingDelivery($endpoint);

    runDeliver($delivery);

    $delivery->refresh();
    $endpoint->refresh();

    expect($delivery->status)->toBe('delivered')
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->next_retry_at)->toBeNull()
        ->and($delivery->last_error)->toBeNull()
        ->and($endpoint->failure_count)->toBe(0)
        ->and($endpoint->last_triggered_at)->toBeInstanceOf(Carbon::class);

    Http::assertSent(function (Request $request): bool {
        $expected = app(WebhookSignature::class)->sign(
            secret: Secret::fromString('whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=', 1),
            id: $request->header('webhook-id')[0],
            timestamp: (int) $request->header('webhook-timestamp')[0],
            body: $request->body(),
        );

        return $request->url() === 'https://hooks.test/receive'
            && $request->method() === 'POST'
            && json_decode($request->body(), true)['type'] === 'chatom.message.created'
            && $request->header('webhook-signature')[0] === $expected;
    });

    Http::assertSentCount(1);
});

it('signs the exact JSON body the endpoint receives with the endpoint secret', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);

    $endpoint = webhookEndpoint(['signing_secret' => 'whsec_quJ1/3IQUZ8ZSpjmjK0A96SeX3rQfM2oA9QhQjOWJn4=']);
    $delivery = pendingDelivery($endpoint);

    runDeliver($delivery);

    Http::assertSent(function (Request $request): bool {
        $signature = $request->header('webhook-signature')[0];
        $expected = app(WebhookSignature::class)->sign(
            secret: Secret::fromString('whsec_quJ1/3IQUZ8ZSpjmjK0A96SeX3rQfM2oA9QhQjOWJn4=', 1),
            id: $request->header('webhook-id')[0],
            timestamp: (int) $request->header('webhook-timestamp')[0],
            body: $request->body(),
        );

        return $signature === $expected;
    });
});

it('puts resource revision and channel position in the envelope, outside allowlisted data', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);
    $endpoint = webhookEndpoint(['data_allowlist' => ['message_id', 'channel_id']]);
    $delivery = pendingDelivery($endpoint, [
        'payload' => [
            'message_id' => 'm-1',
            'channel_id' => 'c-1',
            '__resource_revision' => 4,
            '__channel_position' => 7,
        ],
    ]);

    runDeliver($delivery);

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

        return $body['chatomrevision'] === 4
            && $body['chatomposition'] === 7
            && ! array_key_exists('__resource_revision', $body['data'])
            && ! array_key_exists('__channel_position', $body['data']);
    });
});

// ---------------------------------------------------------------------------
// non-2xx — failed, attempts++, next_retry_at in the future, last_error
// ---------------------------------------------------------------------------

it('marks the delivery failed and arms a future retry on a non-2xx', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('boom', 500)]);

    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);

    runDeliver($delivery);

    $delivery->refresh();
    $endpoint->refresh();

    expect($delivery->status)->toBe('retryable')
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->next_retry_at)->toBeInstanceOf(Carbon::class)
        ->and($delivery->next_retry_at->isFuture())->toBeTrue()
        ->and($delivery->last_error)->toBe('HTTP 500')
        // A non-terminal failure does NOT yet penalise the endpoint.
        ->and($endpoint->failure_count)->toBe(0)
        ->and($endpoint->is_active)->toBeTrue();
});

it('records the transport error message when the POST throws', function (): void {
    // A connection exception is a transport failure, not an HTTP status.
    Http::fake(fn () => throw new ConnectionException('connection refused'));

    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);

    runDeliver($delivery);

    $delivery->refresh();

    expect($delivery->status)->toBe('retryable')
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_error)->toBe('webhook_transport_failed')
        ->and($delivery->next_retry_at->isFuture())->toBeTrue();
});

it('uses the configured backoff schedule for next_retry_at', function (): void {
    ChatomConfig::set('chatom-webhooks.backoff', [10, 30, 60, 300]);
    ChatomConfig::set('chatom-webhooks.max_attempts', 5);

    Http::fake(['https://hooks.test/*' => Http::response('', 503)]);

    $this->freezeTime(function (): void {
        $endpoint = webhookEndpoint();
        $delivery = pendingDelivery($endpoint);

        runDeliver($delivery);

        // First failed attempt (attempt #1) uses backoff[0] = 10s. The persisted
        // datetime is second-granular (the cast drops microseconds), so compare at
        // the second.
        expect($delivery->refresh()->next_retry_at->format('Y-m-d H:i:s'))
            ->toBe(now()->addSeconds(10)->format('Y-m-d H:i:s'));

        Carbon::setTestNow($delivery->next_retry_at);
        runDeliver($delivery);

        // Second failed attempt (attempt #2) uses backoff[1] = 30s.
        expect($delivery->refresh()->next_retry_at->format('Y-m-d H:i:s'))
            ->toBe(now()->addSeconds(30)->format('Y-m-d H:i:s'));
    });
});

// ---------------------------------------------------------------------------
// max_attempts — dead (DLQ) + endpoint failure_count bumped
// ---------------------------------------------------------------------------

it('parks the delivery dead after max_attempts and bumps the endpoint failure_count', function (): void {
    ChatomConfig::set('chatom-webhooks.max_attempts', 3);
    ChatomConfig::set('chatom-webhooks.disable_after_failures', 10);

    Http::fake(['https://hooks.test/*' => Http::response('', 500)]);

    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);

    // attempts 1 and 2 fail-and-retry; attempt 3 spends the budget -> dead.
    runDeliver($delivery);
    expect($delivery->refresh()->status)->toBe('retryable');

    Carbon::setTestNow($delivery->next_retry_at);
    runDeliver($delivery);
    expect($delivery->refresh()->status)->toBe('retryable');

    Carbon::setTestNow($delivery->next_retry_at);
    runDeliver($delivery);

    $delivery->refresh();
    $endpoint->refresh();

    expect($delivery->status)->toBe('dead')
        ->and($delivery->attempts)->toBe(3)
        ->and($delivery->next_retry_at)->toBeNull()
        ->and($delivery->last_error)->toBe('HTTP 500')
        // The dead delivery penalises the endpoint once.
        ->and($endpoint->failure_count)->toBe(1)
        ->and($endpoint->is_active)->toBeTrue();

    Http::assertSentCount(3);
});

// ---------------------------------------------------------------------------
// disable_after_failures — endpoint auto-disabled
// ---------------------------------------------------------------------------

it('auto-disables the endpoint once failure_count reaches disable_after_failures', function (): void {
    ChatomConfig::set('chatom-webhooks.max_attempts', 1);
    ChatomConfig::set('chatom-webhooks.disable_after_failures', 3);

    Http::fake(['https://hooks.test/*' => Http::response('', 500)]);

    // Start one short of the threshold; the next dead delivery flips is_active off.
    $endpoint = webhookEndpoint(['failure_count' => 2]);

    // max_attempts = 1 => the very first failed attempt is terminal (dead).
    runDeliver(pendingDelivery($endpoint));

    $endpoint->refresh();

    expect($endpoint->failure_count)->toBe(3)
        ->and($endpoint->is_active)->toBeFalse();
});

it('keeps the endpoint active while failure_count stays below the threshold', function (): void {
    ChatomConfig::set('chatom-webhooks.max_attempts', 1);
    ChatomConfig::set('chatom-webhooks.disable_after_failures', 3);

    Http::fake(['https://hooks.test/*' => Http::response('', 500)]);

    $endpoint = webhookEndpoint(['failure_count' => 0]);

    runDeliver(pendingDelivery($endpoint));

    $endpoint->refresh();

    expect($endpoint->failure_count)->toBe(1)
        ->and($endpoint->is_active)->toBeTrue();
});

// ---------------------------------------------------------------------------
// terminal idempotency — a re-run of a delivered/dead delivery is a no-op
// ---------------------------------------------------------------------------

it('is a no-op when re-run on an already-delivered delivery', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);

    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);

    runDeliver($delivery);
    expect($delivery->refresh()->status)->toBe('delivered');

    Http::assertSentCount(1);

    // Re-dispatching a terminal delivery must not POST again.
    runDeliver($delivery);

    Http::assertSentCount(1);
    expect($delivery->refresh()->attempts)->toBe(1);
});

it('is a no-op when re-run on an already-dead delivery', function (): void {
    ChatomConfig::set('chatom-webhooks.max_attempts', 1);

    Http::fake(['https://hooks.test/*' => Http::response('', 500)]);

    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);

    runDeliver($delivery);
    expect($delivery->refresh()->status)->toBe('dead');

    Http::assertSentCount(1);

    runDeliver($delivery);

    // No second POST and no further attempt accounting on a dead row.
    Http::assertSentCount(1);
    expect($delivery->refresh()->attempts)->toBe(1);
});

it('is a no-op when the delivery row no longer exists', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);

    (new DeliverWebhook(deliveryId: '5e48f720-4beb-b39d-4162-dd7ffe78291e'))
        ->handle(app(WebhookDispatcher::class));

    Http::assertNothingSent();
});

it('suppresses an unprojectable payload once and clears its lease without sending', function (): void {
    Http::fake();
    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint, ['payload' => [
        'channel_id' => 'c-1', '__actor' => ['type' => 'user', 'id' => ['invalid']],
    ]]);

    runDeliver($delivery);
    runDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('payload_invalid')
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->lease_token)->toBeNull()
        ->and($delivery->lease_expires_at)->toBeNull()
        ->and($endpoint->refresh()->failure_count)->toBe(0);
    Http::assertNothingSent();
});

it('spends the attempt budget on abandoned leases and fences every superseded token', function (): void {
    ChatomConfig::set('chatom-webhooks.max_attempts', 2);
    $delivery = pendingDelivery(webhookEndpoint());
    $attempts = app(WebhookDeliveryAttempt::class);
    $lease = app(WebhookDeliveryPolicy::class)->leaseSeconds;

    $first = $attempts->claim($delivery);
    expect($first)->toBeString()->and($delivery->refresh()->attempts)->toBe(1);
    $this->travel($lease + 1)->seconds();
    $second = $attempts->claim($delivery);
    expect($second)->toBeString()->not->toBe($first)
        ->and($delivery->refresh()->attempts)->toBe(2)
        ->and($attempts->ackSuccess($delivery, $first))->toBeFalse();
    $this->travel($lease + 1)->seconds();

    expect($attempts->claim($delivery))->toBeNull()
        ->and($delivery->refresh()->status)->toBe('dead')
        ->and($delivery->attempts)->toBe(2)
        ->and($delivery->lease_token)->toBeNull()
        ->and($delivery->lease_expires_at)->toBeNull()
        ->and($delivery->next_retry_at)->toBeNull()
        ->and($attempts->ackSuccess($delivery, $second))->toBeFalse();
    $this->travelBack();
});
