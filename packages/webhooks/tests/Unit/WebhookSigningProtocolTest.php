<?php

declare(strict_types=1);

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function signedParts(array $overrides = []): array
{
    return array_merge([
        'secret' => 'topsecret',
        'keyVersion' => '1',
        'timestamp' => '1700000000',
        'deliveryId' => 'del-1',
        'eventId' => 'evt-1',
        'destinationRevision' => 'ep-1:1',
        'body' => '{"message_id":"m-1"}',
    ], $overrides);
}

function accept(WebhookSignature $signer, array $parts, array $verify = []): bool
{
    $signature = $signer->sign(
        secret: $parts['secret'],
        keyVersion: $parts['keyVersion'],
        timestamp: $parts['timestamp'],
        deliveryId: $parts['deliveryId'],
        eventId: $parts['eventId'],
        destinationRevision: $parts['destinationRevision'],
        body: $parts['body'],
    );

    $verdict = $signer->verify(
        providedSignature: $verify['providedSignature'] ?? $signature,
        keyVersion: $verify['keyVersion'] ?? $parts['keyVersion'],
        timestamp: $verify['timestamp'] ?? $parts['timestamp'],
        deliveryId: $verify['deliveryId'] ?? $parts['deliveryId'],
        eventId: $verify['eventId'] ?? $parts['eventId'],
        destinationRevision: $verify['destinationRevision'] ?? $parts['destinationRevision'],
        body: $verify['body'] ?? $parts['body'],
        currentSecret: $verify['currentSecret'] ?? $parts['secret'],
        currentVersion: $verify['currentVersion'] ?? $parts['keyVersion'],
        previousSecret: $verify['previousSecret'] ?? null,
        previousVersion: $verify['previousVersion'] ?? null,
        previousExpiresAt: $verify['previousExpiresAt'] ?? null,
        now: $verify['now'] ?? (int) $parts['timestamp'],
        seenDeliveryIds: $verify['seenDeliveryIds'] ?? [],
    );

    return $verdict->accepted;
}

it('signs the versioned canonical bytes and rejects a mutated body, timestamp, delivery, event, or key', function (): void {
    $signer = app(WebhookSignature::class);
    $parts = signedParts();

    expect(accept($signer, $parts))->toBeTrue()
        ->and(accept($signer, $parts, ['body' => '{"message_id":"other"}']))->toBeFalse()
        ->and(accept($signer, $parts, ['timestamp' => '1700000001']))->toBeFalse()
        ->and(accept($signer, $parts, ['deliveryId' => 'del-2']))->toBeFalse()
        ->and(accept($signer, $parts, ['eventId' => 'evt-2']))->toBeFalse()
        ->and(accept($signer, $parts, ['keyVersion' => '2']))->toBeFalse();
});

it('rejects an expired timestamp and a delivery id that was already seen', function (): void {
    $signer = app(WebhookSignature::class);
    $parts = signedParts();
    $window = app(WebhookDeliveryPolicy::class)->replayWindowSeconds;

    expect(accept($signer, $parts, ['now' => (int) $parts['timestamp'] + $window + 1]))->toBeFalse()
        ->and(accept($signer, $parts, ['seenDeliveryIds' => ['del-1']]))->toBeFalse()
        ->and(accept($signer, $parts, ['seenDeliveryIds' => ['del-9']]))->toBeTrue();
});

it('accepts the previous key only until the rotation window ends', function (): void {
    $signer = app(WebhookSignature::class);
    $parts = signedParts(['keyVersion' => '1', 'secret' => 'old-secret']);
    $now = (int) $parts['timestamp'];

    expect(accept($signer, $parts, [
        'currentSecret' => 'new-secret',
        'currentVersion' => '2',
        'previousSecret' => 'old-secret',
        'previousVersion' => '1',
        'previousExpiresAt' => $now + 10,
        'now' => $now,
    ]))->toBeTrue()
        ->and(accept($signer, $parts, [
            'currentSecret' => 'new-secret',
            'currentVersion' => '2',
            'previousSecret' => 'old-secret',
            'previousVersion' => '1',
            'previousExpiresAt' => $now - 1,
            'now' => $now,
        ]))->toBeFalse();
});

it('keeps signing secrets out of the serialized endpoint', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/receive',
        'events' => ['message.created'],
        'signing_secret' => 'topsecret',
        'previous_signing_secret' => 'old-secret',
        'is_active' => true,
    ]);

    $exported = $endpoint->toArray();

    expect($exported)->not->toHaveKey('signing_secret')
        ->and($exported)->not->toHaveKey('previous_signing_secret')
        ->and(json_encode($exported))->not->toContain('topsecret')
        ->and(json_encode($exported))->not->toContain('old-secret')
        ->and($endpoint->signing_secret)->toBe('topsecret');
});

it('rotates the secret and bumps the destination revision', function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });

    $endpoint = app(EndpointAudience::class)->create(
        url: 'https://hooks.test/receive',
        events: ['message.created'],
        secret: 'topsecret',
        scope: DeliveryScope::Storage,
    );

    $rotated = app(EndpointAudience::class)->rotateSecret(endpoint: $endpoint, secret: 'next-secret');

    expect($rotated->secret_version)->toBe(2)
        ->and($rotated->revision)->toBe(2)
        ->and($rotated->signing_secret)->toBe('next-secret')
        ->and($rotated->previous_signing_secret)->toBe('topsecret')
        ->and($rotated->previous_secret_version)->toBe(1)
        ->and($rotated->previous_secret_expires_at)->not->toBeNull();
});
