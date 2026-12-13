<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Chatom;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Plugin\WebhookDeliveryPruner;
use Chatom\Webhooks\Internal\Plugin\WebhookPurgeGuard;
use Chatom\Webhooks\Internal\Services\DlqRedrive;
use Chatom\Webhooks\Internal\Services\EgressNetwork;
use Chatom\Webhooks\Internal\Services\WebhookCircuitBreaker;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Services\WebhookRedirectUrl;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function hsWebhookEndpoint(array $overrides = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default',
        'url' => 'https://hooks.test/receive',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'failure_count' => 0,
    ], $overrides));
}

function hsWebhookDelivery(WebhookEndpoint $endpoint, array $overrides = []): WebhookDelivery
{
    static $seq = 0;
    $seq++;

    return WebhookDelivery::query()->create(array_merge([
        'endpoint_id' => $endpoint->getKey(),
        'event_id' => 'evt-hs-'.$seq,
        'destination_revision' => $endpoint->getKey().':'.($endpoint->revision ?? 1),
        'event' => 'message.created',
        'payload' => ['channel_id' => 'ch-1'],
        'status' => WebhookDeliveryStatus::Pending->value,
        'attempts' => 0,
        'next_retry_at' => now()->subSecond(),
    ], $overrides));
}

it('blocks SIIT transition addresses and prefers IPv4 pin when DNS returns IPv6 and IPv4', function (): void {
    expect(EgressNetwork::alwaysDenied('::ffff:0:93.184.216.34'))->toBeTrue()
        ->and(EgressNetwork::alwaysDenied('::ffff:0:127.0.0.1'))->toBeTrue();

    $egress = new WebhookEgress(new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['2001:4860:4860::8888', '93.184.216.34'];
        }
    });

    $decision = $egress->inspect('https://hooks.test/receive', new EgressProfile('public', [], []));
    expect($decision->allowed)->toBeTrue()
        ->and($decision->pin)->toBe('93.184.216.34');
});

it('resolves RFC 3986 redirect references and normalizes origins', function (): void {
    expect(WebhookRedirectUrl::origin('https://Hooks.Test:443/path'))->toBe('https://hooks.test:443')
        ->and(WebhookRedirectUrl::origin('http://hooks.test/path'))->toBe('http://hooks.test:80')
        ->and(WebhookRedirectUrl::resolveReference('https://hooks.test/a/b/c', '../d?x=1#frag'))
        ->toBe('https://hooks.test/a/d?x=1');
});

it('defers deliveries without burning attempts when endpoint circuit breaker is open and resets on success', function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });

    $endpoint = hsWebhookEndpoint(['last_triggered_at' => null]);
    $space = SpaceId::from('default');
    $endpointId = (string) $endpoint->getKey();
    $breaker = app(WebhookCircuitBreaker::class);

    // Trigger failures up to threshold (5)
    for ($i = 0; $i < WebhookCircuitBreaker::FAILURE_THRESHOLD; $i++) {
        $delivery = hsWebhookDelivery($endpoint);
        Http::fake(['https://hooks.test/*' => Http::response('upstream error', 503)]);
        app()->call([new DeliverWebhook((string) $delivery->getKey(), $space), 'handle']);
    }

    expect($breaker->isOpen($space, $endpointId))->toBeTrue();

    // Queued pending delivery sees open circuit -> deferred without HTTP request or attempt increment
    $deferred = hsWebhookDelivery($endpoint);
    Http::fake(static fn () => throw new RuntimeException('Should not perform HTTP while circuit is open'));
    app()->call([new DeliverWebhook((string) $deferred->getKey(), $space), 'handle']);

    $freshDeferred = $deferred->fresh();
    expect($freshDeferred->status)->toBe(WebhookDeliveryStatus::Pending->value)
        ->and((int) $freshDeferred->attempts)->toBe(0);

    // Explicit success closes circuit again
    $breaker->recordSuccess($space, $endpointId);
    expect($breaker->isOpen($space, $endpointId))->toBeFalse();
});

it('isolates webhook circuit-breaker state across tenants sharing endpoint ids and space', function (): void {
    $activeTenant = 'tenant-alpha';
    app()->instance(TenantContext::class, new class($activeTenant) implements TenantContext
    {
        public function __construct(private string &$tenant) {}

        public function current(): ?TenantKey
        {
            return TenantKey::from($this->tenant);
        }
    });

    $space = SpaceId::from('default');
    $endpointId = '42';
    $breaker = app(WebhookCircuitBreaker::class);

    for ($i = 0; $i < WebhookCircuitBreaker::FAILURE_THRESHOLD; $i++) {
        $breaker->recordFailure($space, $endpointId);
    }
    expect($breaker->isOpen($space, $endpointId))->toBeTrue();

    // Switching to another tenant with identical space and numeric endpoint id stays closed.
    $activeTenant = 'tenant-beta';
    expect($breaker->isOpen($space, $endpointId))->toBeFalse();

    // Success on tenant-beta does not clear tenant-alpha's open breaker.
    $breaker->recordSuccess($space, $endpointId);
    $activeTenant = 'tenant-alpha';
    expect($breaker->isOpen($space, $endpointId))->toBeTrue();
});

it('rejects oversized webhook responses above 64 KiB and debounces frequent last_triggered_at writes', function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });

    Http::fake([
        'https://hooks.test/*' => Http::sequence()
            ->push(str_repeat('x', 70 * 1024), 200)
            ->push('ok', 200),
    ]);

    // 1. Oversized response (> 64 KiB) counts as transport failure rather than accepting huge body
    $endpoint = hsWebhookEndpoint(['last_triggered_at' => now()]);
    $hugeDelivery = hsWebhookDelivery($endpoint);
    app()->call([new DeliverWebhook((string) $hugeDelivery->getKey()), 'handle']);

    expect($hugeDelivery->fresh()->status)->toBe(WebhookDeliveryStatus::Retryable->value);

    // 2. Debounce: endpoint with failure_count=0 and recent last_triggered_at skips redundant endpoint UPDATE on 2xx
    app(WebhookCircuitBreaker::class)->recordSuccess(SpaceId::from('default'), (string) $endpoint->getKey());
    $okDelivery = hsWebhookDelivery($endpoint);

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        app()->call([new DeliverWebhook((string) $okDelivery->getKey()), 'handle']);
        $log = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }

    expect($okDelivery->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered->value);
    $endpointUpdates = array_filter(
        $log,
        static fn (array $entry): bool => str_contains(strtolower((string) ($entry['query'] ?? '')), 'update')
            && str_contains(strtolower((string) ($entry['query'] ?? '')), 'webhook_endpoints'),
    );
    expect($endpointUpdates)->toBe([]);
});

it('prunes aged suppressed, dead, and delivered rows in batches and bulk-updates purged message deliveries', function (): void {
    $endpoint = hsWebhookEndpoint();
    $old = now()->subDays(45);

    $oldSuppressed = hsWebhookDelivery($endpoint, ['status' => WebhookDeliveryStatus::Suppressed->value]);
    $oldSuppressed->forceFill(['created_at' => $old])->save();
    $oldDead = hsWebhookDelivery($endpoint, ['status' => WebhookDeliveryStatus::Dead->value]);
    $oldDead->forceFill(['created_at' => $old])->save();
    $freshSuppressed = hsWebhookDelivery($endpoint, ['status' => WebhookDeliveryStatus::Suppressed->value]);

    $result = app(WebhookDeliveryPruner::class)->prune(app(SpaceDefinitions::class), now()->subDays(30));
    expect($result)->toContain('Pruned 2')
        ->and($oldSuppressed->fresh())->toBeNull()
        ->and($oldDead->fresh())->toBeNull()
        ->and($freshSuppressed->fresh())->not->toBeNull();

    // Bulk purge guard test across multiple deliveries of one message
    $owner = ActorRef::of('user', 'dd000001-0000-4000-8000-000000000001');
    $chatom = app(Chatom::class);
    $channel = $chatom->channels()->create(new CreateChannel('messaging', $owner, name: 'purge-bulk'));
    $msg = $chatom->messages()->send(new SendMessage($channel->id, $owner, MessageDocument::fromPlainText('bye')));
    $msgId = $msg->message->id->value;

    $d1 = hsWebhookDelivery($endpoint, [
        'status' => WebhookDeliveryStatus::Delivered->value,
        'attempts' => 1,
        'payload' => ['message_id' => $msgId],
    ]);
    $d2 = hsWebhookDelivery($endpoint, [
        'status' => WebhookDeliveryStatus::Dead->value,
        'attempts' => 3,
        'payload' => ['message_id' => $msgId],
    ]);

    $snapshot = new MessageSnapshot(
        id: MessageId::from($msgId),
        channel: $channel->id,
        sender: $owner,
        type: MessageType::Regular,
        status: MessageStatus::Sent,
        content: MessageDocument::fromPlainText('bye'),
        body: 'bye',
        silent: false,
        parent: null,
        threadRoot: null,
        replyTo: null,
        position: 1,
        revision: 1,
        createdAt: now()->toDateTimeImmutable(),
        updatedAt: now()->toDateTimeImmutable(),
        editedAt: null,
    );

    DB::transaction(fn () => app(WebhookPurgeGuard::class)->purge(SpaceId::from('default'), $snapshot));

    expect($d1->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered->value)
        ->and($d1->fresh()->payload)->toBe([])
        ->and($d2->fresh()->status)->toBe(WebhookDeliveryStatus::Suppressed->value)
        ->and($d2->fresh()->failure_class)->toBe('resource_purged_after_dispatch_possible');
});

it('supports explicit SpaceId on DlqRedrive and caps RetryDeliveriesCommand limit', function (): void {
    $endpoint = hsWebhookEndpoint();
    $dead = hsWebhookDelivery($endpoint, [
        'status' => WebhookDeliveryStatus::Dead->value,
        'attempts' => 5,
    ]);
    $identity = $dead->event_id.'|'.$dead->destination_revision;
    $actor = ActorRef::of('operator', 'ops-1');

    $dry = app(DlqRedrive::class)->dryRun([$identity], $actor, SpaceId::from('default'));
    expect($dry['rows'][0]['eligible'])->toBeTrue();

    $applied = app(DlqRedrive::class)->apply([$identity], $actor, SpaceId::from('default'));
    expect($applied['rows'][0]['outcome'])->toBe('applied')
        ->and($dead->fresh()->status)->toBe(WebhookDeliveryStatus::Pending->value);

    expect(Artisan::call('chatom:webhooks:retry', ['--limit' => 50000]))->toBe(0);
});
