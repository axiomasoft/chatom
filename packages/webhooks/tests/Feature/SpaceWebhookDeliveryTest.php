<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

it('keeps endpoint, intent, retry, and HTTP acknowledgement on the owning space connection', function (): void {
    IsolatedSpaceDatabase::register('a05_webhooks');
    $space = (new Space)->id('audit')->connection('a05_webhooks')->tablePrefix('audit_chat');
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default'));
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);
    $space = $registry->get('audit');
    (new SchemaFixtures)->migrate($space);

    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);
    Bus::fake();

    $endpoint = app(EndpointAudience::class)->create(
        url: 'https://hooks.test/audit',
        events: ['message.created'],
        secret: 'whsec_oODJsZPu+PJV1jSfbbbiTM/S9Uf8sKG3akNw0D5kxHM=',
        scope: DeliveryScope::Space,
        space: 'audit',
        storageConnection: 'a05_webhooks',
    );
    app(OutboxWriter::class)->stage(
        space: $space,
        event: 'message.created',
        eventId: 'message.created:a05',
        payload: ['message_id' => 'm-a05', 'channel_id' => 'c-a05'],
        topic: 'c-a05',
    );

    $delivery = WebhookStorage::delivery($space)->newQuery()->firstOrFail();
    expect($endpoint->getConnectionName())->toBe('a05_webhooks')
        ->and($endpoint->getTable())->toBe('audit_chat_webhook_endpoints')
        ->and($delivery->getTable())->toBe('audit_chat_webhook_deliveries')
        ->and(WebhookDelivery::query()->find($delivery->getKey()))->toBeNull();

    $delivery->forceFill(['status' => 'retryable', 'next_retry_at' => now()->subSecond()])->save();
    $this->artisan('chatom:webhooks:retry')->assertSuccessful();
    Bus::assertDispatched(DeliverWebhook::class, function (DeliverWebhook $job) use ($delivery): bool {
        return (new ReflectionProperty($job, 'deliveryId'))->getValue($job) === (string) $delivery->getKey()
            && (new ReflectionProperty($job, 'space'))->getValue($job)->value === 'audit';
    });

    (new DeliverWebhook(deliveryId: (string) $delivery->getKey(), space: 'audit'))
        ->handle(app(WebhookDispatcher::class));

    expect($delivery->refresh()->status)->toBe('delivered');
    Http::assertSentCount(1);

    $delivery->forceFill(['created_at' => now()->subDays(2)])->save();
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();
    expect(WebhookStorage::delivery($space)->newQuery()->find($delivery->getKey()))->toBeNull();
});

it('uses the webhooks retention window when prune has no days override', function (): void {
    ChatomConfig::set('chatom-webhooks.retention_days', 1);
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/retention', 'events' => ['message.created'],
        'signing_secret' => 'whsec_K7gNU3sdo+OL0wNhqoVWhr3g6s1xYv72ol/pe/Unols=', 'is_active' => true,
    ]);
    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(), 'event' => 'message.created',
        'payload' => [], 'status' => 'delivered', 'attempts' => 1,
        'created_at' => now()->subDays(2),
    ]);
    $this->artisan('chatom:prune')->assertSuccessful();
    expect(WebhookDelivery::query()->find($delivery->getKey()))->toBeNull();
});
