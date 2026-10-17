<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function attemptDelivery(): WebhookDelivery
{
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/a',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
    ]);

    return WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'message.created:lease',
        'destination_revision' => $endpoint->getKey().':1',
        'payload' => ['message_id' => 'm-1'],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ]);
}

it('rejects a stale token and keeps the newer lease', function (): void {
    $delivery = attemptDelivery();
    $attempts = app(WebhookDeliveryAttempt::class);
    $first = $attempts->claim(delivery: $delivery);
    $delivery->refresh();
    $delivery->forceFill([
        'status' => 'pending',
        'lease_token' => null,
        'lease_expires_at' => null,
    ])->save();
    $second = $attempts->claim(delivery: $delivery->refresh());

    expect($first)->not->toBeNull()
        ->and($second)->not->toBeNull()
        ->and($attempts->ackSuccess(delivery: $delivery->refresh(), token: (string) $first))->toBeFalse()
        ->and($delivery->refresh()->status)->toBe('leased')
        ->and($attempts->ackSuccess(delivery: $delivery->refresh(), token: (string) $second))->toBeTrue()
        ->and($delivery->refresh()->status)->toBe('delivered');
});

it('fails early when the lease does not outlive the HTTP timeout', function (): void {
    ChatomConfig::set('chatom-webhooks.timeout', 10);
    ChatomConfig::set('chatom-webhooks.lease_seconds', 10);

    expect(fn () => app(WebhookDeliveryPolicy::class)->leaseSeconds)->toThrow(InvalidConfigurationException::class);
});

it('reclaims an expired lease and refuses a retry before its due time', function (): void {
    $delivery = attemptDelivery();
    $attempts = app(WebhookDeliveryAttempt::class);
    $first = $attempts->claim(delivery: $delivery);

    expect($first)->not->toBeNull()
        ->and($attempts->claim(delivery: $delivery->refresh()))->toBeNull();

    $delivery->forceFill(['lease_expires_at' => now()->subSecond()])->save();
    $second = $attempts->claim(delivery: $delivery->refresh());

    expect($second)->not->toBeNull()
        ->and($second)->not->toBe($first)
        ->and($attempts->ackSuccess(delivery: $delivery, token: (string) $first))->toBeFalse();

    expect($attempts->ackFailure(delivery: $delivery->refresh(), token: (string) $second, failureClass: 'http', error: 'HTTP 503'))->toBeTrue()
        ->and($delivery->refresh()->status)->toBe('retryable')
        ->and($attempts->claim(delivery: $delivery))->toBeNull();
});
