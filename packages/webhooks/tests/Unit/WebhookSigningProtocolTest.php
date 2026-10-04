<?php

declare(strict_types=1);

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use StandardWebhooks\Webhook;

uses(RefreshDatabase::class);

it('matches the shared cross-language Standard Webhooks vector', function (): void {
    $fixture = json_decode(file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/Contracts/webhooks.json'), true, flags: JSON_THROW_ON_ERROR);
    $secret = Secret::fromString($fixture['secret'], 1);
    expect(app(WebhookSignature::class)->sign($secret, $fixture['id'], $fixture['timestamp'], $fixture['body']))->toBe($fixture['signature'])
        ->and((new Webhook($fixture['secret']))->sign($fixture['id'], $fixture['timestamp'], $fixture['body']))->toBe($fixture['signature']);
});

it('keeps signing secrets out of the serialized endpoint', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/receive',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'previous_signing_secret' => 'whsec_XYZd6uBvvTT+nOhI8+X8Q2jy9hKxiu9H8p8hZFY6AUA=',
        'is_active' => true,
    ]);

    $exported = $endpoint->toArray();

    expect($exported)->not->toHaveKey('signing_secret')
        ->and($exported)->not->toHaveKey('previous_signing_secret')
        ->and(json_encode($exported))->not->toContain('whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=')
        ->and(json_encode($exported))->not->toContain('whsec_XYZd6uBvvTT+nOhI8+X8Q2jy9hKxiu9H8p8hZFY6AUA=')
        ->and($endpoint->signing_secret)->toBe('whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=');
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
        secret: 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        scope: DeliveryScope::Storage,
    );

    $rotated = app(EndpointAudience::class)->rotateSecret(endpoint: $endpoint, secret: 'whsec_8Axk/Ck7owoiluUl5/IT16GoWOIchOJY++96oPLxsBM=');

    expect($rotated->secret_version)->toBe(2)
        ->and($rotated->revision)->toBe(2)
        ->and($rotated->signing_secret)->toBe('whsec_8Axk/Ck7owoiluUl5/IT16GoWOIchOJY++96oPLxsBM=')
        ->and($rotated->previous_signing_secret)->toBe('whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=')
        ->and($rotated->previous_secret_version)->toBe(1)
        ->and($rotated->previous_secret_expires_at)->not->toBeNull();
});
