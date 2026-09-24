<?php

declare(strict_types=1);

use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Models\Webhooks\WebhookDelivery;
use Chatom\Models\Webhooks\WebhookEndpoint;
use Chatom\Panels\PanelRegistry;
use Chatom\Services\Webhooks\DeliveryIntent;
use Chatom\Support\PanelTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('rolls back the intent and every destination when the domain transaction aborts', function (): void {
    Bus::fake();

    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.test/a',
        'events' => ['message.created'],
        'signing_secret' => 'topsecret',
        'is_active' => true,
    ]);
    $panel = app(PanelRegistry::class)->get('default');

    try {
        PanelTransaction::run($panel, function () use ($panel): void {
            DeliveryIntent::stage(
                panel: $panel,
                event: WebhookEvent::MessageCreated,
                eventId: 'message.created:rollback',
                payload: ['message_id' => 'm-1', 'channel_id' => 'c-1'],
                topic: 'c-1',
            );

            throw new RuntimeException('fault during fan-out');
        });
    } catch (RuntimeException) {
    }

    expect(OutboxMessage::query()->where('event_id', 'message.created:rollback')->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->count())->toBe(0)
        ->and((string) $endpoint->getKey())->not->toBe('');

    Bus::assertNothingDispatched();
});

it('does not insert a second intent when the same event id is staged again', function (): void {
    Bus::fake();

    WebhookEndpoint::query()->create([
        'url' => 'https://hooks.test/a',
        'events' => ['message.created'],
        'signing_secret' => 'topsecret',
        'is_active' => true,
    ]);
    $panel = app(PanelRegistry::class)->get('default');

    DeliveryIntent::stage(
        panel: $panel,
        event: WebhookEvent::MessageCreated,
        eventId: 'message.created:once',
        payload: ['channel_id' => 'c-1'],
    );
    DeliveryIntent::stage(
        panel: $panel,
        event: WebhookEvent::MessageCreated,
        eventId: 'message.created:once',
        payload: ['channel_id' => 'c-1'],
    );

    expect(OutboxMessage::query()->where('event_id', 'message.created:once')->count())->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->where('event_id', 'message.created:once')->value('status'))->toBe('fanned');
});

it('settles an intent with no eligible endpoint instead of leaving it pending', function (): void {
    $panel = app(PanelRegistry::class)->get('default');

    DeliveryIntent::stage(
        panel: $panel,
        event: WebhookEvent::MessageCreated,
        eventId: 'message.created:empty',
        payload: ['channel_id' => 'c-1'],
    );

    expect(OutboxMessage::query()->where('event_id', 'message.created:empty')->value('status'))->toBe('settled')
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

it('refuses an endpoint stored for another connection unless that revision is allowlisted', function (): void {
    $panel = app(PanelRegistry::class)->get('default');
    $connection = $panel->connectionName();

    WebhookEndpoint::query()->create([
        'url' => 'https://hooks.test/foreign',
        'events' => ['message.created'],
        'signing_secret' => 'topsecret',
        'is_active' => true,
        'storage_connection' => $connection.'-other',
        'allow_cross_scope' => false,
    ]);
    WebhookEndpoint::query()->create([
        'url' => 'https://hooks.test/allowed',
        'events' => ['message.created'],
        'signing_secret' => 'topsecret',
        'is_active' => true,
        'storage_connection' => $connection.'-other',
        'delivery_scope' => 'trusted_global',
        'scope_allowlist' => ['default'],
        'allow_cross_scope' => true,
    ]);

    DeliveryIntent::stage(
        panel: $panel,
        event: WebhookEvent::MessageCreated,
        eventId: 'message.created:scope',
        payload: ['channel_id' => 'c-1'],
    );

    expect(WebhookDelivery::query()->count())->toBe(1)
        ->and(DB::table('chatom_webhook_deliveries')->where('event_id', 'message.created:scope')->count())->toBe(1);
});

it('writes the intent on the panel connection', function (): void {
    $panel = app(PanelRegistry::class)->get('default');

    DeliveryIntent::stage(
        panel: $panel,
        event: WebhookEvent::ChannelCreated,
        eventId: 'channel.created:conn',
        payload: ['channel_id' => 'c-1'],
        topic: 'c-1',
    );

    $row = PanelTransaction::connection($panel)->table($panel->table('outbox'))
        ->where('event_id', 'channel.created:conn')
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('settled');
});
