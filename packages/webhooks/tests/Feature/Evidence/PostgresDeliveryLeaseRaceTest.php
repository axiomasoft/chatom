<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('does not let a stale PostgreSQL token overwrite the newer lease', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/pg',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
    ]);
    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'message.created:pg-lease',
        'destination_revision' => $endpoint->getKey().':1',
        'payload' => ['message_id' => 'm-1'],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ]);
    $attempts = app(WebhookDeliveryAttempt::class);
    $first = $attempts->claim(delivery: $delivery);
    $delivery->getConnection()->table($delivery->getTable())->where('id', $delivery->getKey())->update([
        'status' => 'pending',
        'lease_token' => null,
        'lease_expires_at' => null,
    ]);
    $second = $attempts->claim(delivery: $delivery->refresh());

    expect($first)->not->toBeNull()
        ->and($second)->not->toBeNull()
        ->and($attempts->ackSuccess(delivery: $delivery->refresh(), token: (string) $first))->toBeFalse()
        ->and($delivery->refresh()->status)->toBe('leased')
        ->and($attempts->ackSuccess(delivery: $delivery->refresh(), token: (string) $second))->toBeTrue()
        ->and($delivery->refresh()->status)->toBe('delivered');
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);
