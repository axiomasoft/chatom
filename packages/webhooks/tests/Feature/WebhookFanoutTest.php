<?php

declare(strict_types=1);

use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('refuses an endpoint stored for another connection unless that revision is allowlisted', function (): void {
    $space = app(SpaceRegistry::class)->get('default');
    $connection = $space->connectionName();

    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/foreign',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'storage_connection' => $connection.'-other',
        'allow_cross_scope' => false,
    ]);
    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/allowed',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'storage_connection' => $connection.'-other',
        'delivery_scope' => 'trusted_global',
        'scope_allowlist' => ['default'],
        'allow_cross_scope' => true,
    ]);

    OutboundIntent::stage(
        space: $space,
        event: OutboxEvent::MessageCreated,
        eventId: 'message.created:scope',
        payload: ['channel_id' => 'c-1'],
    );

    expect(WebhookDelivery::query()->count())->toBe(1)
        ->and(DB::table('chatom_webhook_deliveries')->where('event_id', 'message.created:scope')->count())->toBe(1);
});
