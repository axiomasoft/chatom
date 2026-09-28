<?php

declare(strict_types=1);

use Chatom\Outbox\OutboxWriter;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Testkit\Internal\Services\IsolatedPanelDatabase;
use Chatom\Webhooks\Contracts\DnsResolver;
use Chatom\Webhooks\Enums\DeliveryScope;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Models\WebhookDelivery;
use Chatom\Webhooks\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedPanelDatabase::tearDown();
});

it('keeps endpoint, intent, retry, and HTTP acknowledgement on the owning panel connection', function (): void {
    IsolatedPanelDatabase::register('a05_webhooks');
    $panel = (new Panel)->id('audit')->connection('a05_webhooks')->tablePrefix('audit_chat');
    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default'));
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);
    (new PanelTablesBuilder)->createAll($panel);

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
        secret: 'audit-secret',
        scope: DeliveryScope::Panel,
        panel: 'audit',
        storageConnection: 'a05_webhooks',
    );
    app(OutboxWriter::class)->stage(
        panel: $panel,
        event: 'message.created',
        eventId: 'message.created:a05',
        payload: ['message_id' => 'm-a05', 'channel_id' => 'c-a05'],
        topic: 'c-a05',
    );

    $delivery = WebhookStorage::delivery($panel)->newQuery()->firstOrFail();
    expect($endpoint->getConnectionName())->toBe('a05_webhooks')
        ->and($endpoint->getTable())->toBe('audit_chat_webhook_endpoints')
        ->and($delivery->getTable())->toBe('audit_chat_webhook_deliveries')
        ->and(WebhookDelivery::query()->find($delivery->getKey()))->toBeNull();

    $delivery->forceFill(['status' => 'retryable', 'next_retry_at' => now()->subSecond()])->save();
    $this->artisan('chatom:relay')->assertSuccessful();
    Bus::assertDispatched(DeliverWebhook::class, function (DeliverWebhook $job) use ($delivery): bool {
        return (new ReflectionProperty($job, 'deliveryId'))->getValue($job) === (string) $delivery->getKey()
            && (new ReflectionProperty($job, 'panelId'))->getValue($job) === 'audit';
    });

    (new DeliverWebhook(deliveryId: (string) $delivery->getKey(), panelId: 'audit'))
        ->handle(app(WebhookDispatcher::class));

    expect($delivery->refresh()->status)->toBe('delivered');
    Http::assertSentCount(1);

    $delivery->forceFill(['created_at' => now()->subDays(2)])->save();
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();
    expect(WebhookStorage::delivery($panel)->newQuery()->find($delivery->getKey()))->toBeNull();
});

it('uses the webhooks retention window when prune has no days override', function (): void {
    config()->set('chatom-webhooks.retention_days', 1);
    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.test/retention', 'events' => ['message.created'],
        'signing_secret' => 'secret', 'is_active' => true,
    ]);
    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(), 'event' => 'message.created',
        'payload' => [], 'status' => 'delivered', 'attempts' => 1,
        'created_at' => now()->subDays(2),
    ]);
    $this->artisan('chatom:prune')->assertSuccessful();
    expect(WebhookDelivery::query()->find($delivery->getKey()))->toBeNull();
});
