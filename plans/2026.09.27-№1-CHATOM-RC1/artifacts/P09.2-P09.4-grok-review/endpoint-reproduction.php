<?php

declare(strict_types=1);

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver {
        public function resolve(string $host): array { return ['93.184.216.34']; }
    });
});

it('review reproduction: stale low-count penalty does not reactivate a disabled endpoint', function (): void {
    $endpoint = WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.test/a', 'events' => ['message.created'], 'signing_secret' => 'test-secret', 'is_active' => true, 'failure_count' => 0, 'revision' => 1]);
    $stale = $endpoint->fresh();
    app(EndpointAudience::class)->disable($endpoint);
    (new ReflectionMethod(DeliverWebhook::class, 'penalizeEndpoint'))->invoke(new DeliverWebhook('fixture'), $stale);
    expect($endpoint->fresh()->is_active)->toBeFalse();
});

it('review reproduction: stale updates should advance destination revision for each mutation', function (): void {
    $endpoint = WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.test/a', 'events' => ['message.created'], 'signing_secret' => 'test-secret', 'is_active' => true, 'failure_count' => 0, 'revision' => 1]);
    $first = $endpoint->fresh();
    $second = $endpoint->fresh();
    app(EndpointAudience::class)->update($first, ['url' => 'https://hooks.test/b']);
    app(EndpointAudience::class)->update($second, ['data_allowlist' => ['message_id']]);
    expect($endpoint->fresh()->url)->toBe('https://hooks.test/b')
        ->and($endpoint->fresh()->revision)->toBe(3);
});
