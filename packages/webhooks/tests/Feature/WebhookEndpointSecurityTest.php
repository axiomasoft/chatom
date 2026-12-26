<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function securityDns(array $map): void
{
    app()->instance(DnsResolver::class, new class($map) implements DnsResolver
    {
        /** @param  array<string, list<string>>  $map */
        public function __construct(private array $map) {}

        public function resolve(string $host): array
        {
            $addresses = $this->map[$host] ?? ['93.184.216.34'];

            if (isset($this->map['__calls'])) {
                return $addresses;
            }

            return $addresses;
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);
    app()->forgetInstance(EndpointAudience::class);
}

function securityEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default',
        'url' => 'https://hooks.test/receive',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'delivery_scope' => 'storage',
        'revision' => 1,
        'secret_version' => 1,
    ], $attributes));
}

function securityDelivery(WebhookEndpoint $endpoint, array $attributes = []): WebhookDelivery
{
    return WebhookDelivery::query()->create(array_merge([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'evt-1',
        'destination_revision' => $endpoint->getKey().':'.$endpoint->revision,
        'payload' => [
            'message_id' => 'm-1',
            'viewer' => ['id' => 'hidden'],
            'unread_count' => 4,
        ],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ], $attributes));
}

function securityDeliver(WebhookDelivery $delivery): void
{
    (new DeliverWebhook(deliveryId: (string) $delivery->getKey()))
        ->handle(app(WebhookDispatcher::class));
}

it('suppresses non-https, userinfo, and ambiguous urls before any request', function (string $url, string $reason): void {
    Http::fake();
    securityDns([]);
    $endpoint = securityEndpoint(['url' => $url]);
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe($reason);
    Http::assertNothingSent();
})->with([
    ['http://hooks.test/receive', 'scheme_denied'],
    ['https://user:pass@hooks.test/receive', 'userinfo_denied'],
    ['https://hooks.test/receive extra', 'url_ambiguous'],
]);

it('suppresses loopback, private, reserved, and mixed answers', function (array $answers): void {
    Http::fake();
    securityDns(['hooks.test' => $answers]);
    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('address_denied');
    Http::assertNothingSent();
})->with([
    [['127.0.0.1']],
    [['10.1.2.3']],
    [['169.254.169.254']],
    [['192.0.2.10']],
    [['93.184.216.34', '127.0.0.1']],
]);

it('suppresses a destination that rebinds between resolutions', function (): void {
    Http::fake();
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        private int $calls = 0;

        public function resolve(string $host): array
        {
            $this->calls++;

            return $this->calls === 1 ? ['93.184.216.34'] : ['93.184.216.35'];
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);

    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('rebinding_denied');
    Http::assertNothingSent();
});

it('suppresses an endpoint disabled during DNS resolution before sending its payload', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);
    securityDns([]);
    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);
    $store = $this->mock(WebhookSecretStore::class);
    $store->shouldNotReceive('current');
    $store->shouldNotReceive('previous');
    app()->instance(WebhookSecretStore::class, $store);
    app()->instance(DnsResolver::class, new class($endpoint) implements DnsResolver
    {
        public function __construct(private WebhookEndpoint $endpoint) {}

        public function resolve(string $host): array
        {
            app(EndpointAudience::class)->disable($this->endpoint);

            return ['93.184.216.34'];
        }
    });

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('endpoint_disabled');
    Http::assertNothingSent();
});

it('suppresses an endpoint revoked while the secret store prepares its signature', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);
    securityDns([]);
    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);
    $secrets = app(WebhookSecretStore::class);
    $store = $this->mock(WebhookSecretStore::class);
    $store->shouldReceive('current')->once()->andReturnUsing($secrets->current(...));
    $store->shouldReceive('previous')->once()->andReturnUsing(function () use ($endpoint): null {
        app(EndpointAudience::class)->revoke($endpoint);

        return null;
    });
    app()->instance(WebhookSecretStore::class, $store);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('endpoint_revoked');
    Http::assertNothingSent();
});

it('suppresses a revised endpoint before following a same-origin redirect', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    securityDns([]);
    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint, ['destination_revision' => null]);
    Http::fake([
        'https://hooks.test/receive' => static function () use ($endpoint) {
            $endpoint->forceFill(['revision' => 2])->save();

            return Http::response('', 307, ['Location' => '/next']);
        },
        'https://hooks.test/next' => Http::response('', 200),
    ]);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('destination_revised');
    Http::assertSentCount(1);
});

it('does not re-enable an endpoint that was disabled or revoked while a terminal attempt was in flight', function (): void {
    ChatomConfig::set('chatom-webhooks.max_attempts', 1);
    ChatomConfig::set('chatom-webhooks.disable_after_failures', 5);
    securityDns([]);
    $endpoint = securityEndpoint(['failure_count' => 0]);
    $delivery = securityDelivery($endpoint);
    Http::fake([
        'https://hooks.test/receive' => static function () use ($endpoint) {
            app(EndpointAudience::class)->disable($endpoint);

            return Http::response('fail', 500);
        },
    ]);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('dead')
        ->and($endpoint->refresh()->is_active)->toBeFalse()
        ->and($endpoint->failure_count)->toBe(1);
});

it('suppresses a cross-origin redirect before any request to the new origin', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    securityDns([
        'hooks.test' => ['93.184.216.34'],
        'evil.test' => ['10.0.0.8'],
    ]);
    Http::fake([
        'https://hooks.test/receive' => Http::response('', 307, ['Location' => 'https://evil.test/hook']),
    ]);

    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);
    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('redirect_denied');
    Http::assertSentCount(1);
});

it('suppresses a same-origin redirect whose host now resolves to a private address, before the hop is sent', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    // Public for the first request; the host rebinds to a private address before the redirect is followed.
    $dns = new class implements DnsResolver
    {
        public bool $rebound = false;

        public function resolve(string $host): array
        {
            return $this->rebound ? ['10.0.0.8'] : ['93.184.216.34'];
        }
    };
    app()->instance(DnsResolver::class, $dns);
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);
    Http::fake([
        'https://hooks.test/receive' => static function () use ($dns) {
            $dns->rebound = true;

            return Http::response('', 307, ['Location' => '/next']);
        },
        'https://hooks.test/next' => Http::response('', 200),
    ]);

    $delivery = securityDelivery(securityEndpoint(), ['event_id' => 'evt-hop']);
    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('address_denied');
    Http::assertSentCount(1);
});

it('suppresses a redirect past the configured hop limit', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    securityDns(['hooks.test' => ['93.184.216.34']]);
    Http::fake([
        'https://hooks.test/receive' => Http::response('', 307, ['Location' => '/a']),
        'https://hooks.test/a' => Http::response('', 307, ['Location' => '/b']),
    ]);

    $delivery = securityDelivery(securityEndpoint(), ['event_id' => 'evt-2']);
    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('redirect_limit');
});

it('allows a trusted-global endpoint onto a private address only after profile assignment', function (): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', ['corp' => ['allowed_private_cidrs' => ['10.0.0.0/24'], 'allowed_hosts' => ['hooks.internal']]]);
    securityDns(['hooks.internal' => ['10.0.0.8']]);
    Http::fake(['https://hooks.internal/*' => Http::response('', 200)]);

    $endpoint = app(EndpointAudience::class)->create(
        url: 'https://hooks.test/receive',
        events: ['message.created'],
        secret: 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        scope: DeliveryScope::TrustedGlobal,
        scopeAllowlist: ['default'],
    );
    $audience = app(EndpointAudience::class);
    $audience->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true);
    $audience->update($endpoint, ['url' => 'https://hooks.internal/receive']);
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('delivered');
    Http::assertSentCount(1);
});

it('suppresses disabled, revoked, revised, and re-scoped endpoints before send', function (): void {
    Http::fake();
    securityDns([]);
    $audience = app(EndpointAudience::class);

    $disabled = securityEndpoint();
    $audience->disable($disabled);
    $disabledDelivery = securityDelivery($disabled);
    securityDeliver($disabledDelivery);
    expect($disabledDelivery->refresh()->failure_class)->toBe('endpoint_disabled');

    $revoked = securityEndpoint(['url' => 'https://hooks.test/revoked']);
    $audience->revoke($revoked);
    $revokedDelivery = securityDelivery($revoked, ['event_id' => 'evt-r']);
    securityDeliver($revokedDelivery);
    expect($revokedDelivery->refresh()->failure_class)->toBe('endpoint_revoked');

    $revised = securityEndpoint(['url' => 'https://hooks.test/revised']);
    $revisedDelivery = securityDelivery($revised, ['event_id' => 'evt-v']);
    $revised->forceFill(['revision' => 2])->save();
    securityDeliver($revisedDelivery);
    expect($revisedDelivery->refresh()->failure_class)->toBe('destination_revised');

    $rescope = securityEndpoint(['url' => 'https://hooks.test/scope']);
    $rescopeDelivery = securityDelivery($rescope, [
        'event_id' => 'evt-s',
        'destination_revision' => $rescope->getKey().':2',
    ]);
    $rescope->forceFill([
        'revision' => 2,
        'delivery_scope' => 'trusted_global',
        'scope_allowlist' => null,
        'allow_cross_scope' => true,
    ])->save();
    securityDeliver($rescopeDelivery);
    expect($rescopeDelivery->refresh()->failure_class)->toBe('scope_denied');

    Http::assertNothingSent();
});

it('strips viewer-private fields and refuses an unbounded cross-scope endpoint', function (): void {
    securityDns([]);
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);

    $endpoint = securityEndpoint([
        'data_allowlist' => ['message_id', 'viewer', 'unread_count'],
    ]);
    $delivery = securityDelivery($endpoint);
    securityDeliver($delivery);

    Http::assertSent(function ($request): bool {
        $body = $request->body();

        return str_contains($body, 'message_id')
            && ! str_contains($body, 'viewer')
            && ! str_contains($body, 'unread_count')
            && ! str_contains($body, 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=');
    });

    expect($delivery->refresh()->last_error)->toBeNull()
        ->and($delivery->failure_class)->toBeNull();

    $foreign = securityEndpoint([
        'url' => 'https://hooks.test/foreign',
        'storage_connection' => 'other',
        'allow_cross_scope' => true,
        'delivery_scope' => 'storage',
    ]);

    expect(app(DeliveryGate::class)->scopeAllows($foreign))->toBeFalse();
});

it('explicitly enables TLS certificate verification on outbound webhook HTTP requests', function (): void {
    securityDns(['hooks.test' => ['93.184.216.34']]);
    $capturedOptions = null;

    Http::fake(function ($request, array $options) use (&$capturedOptions) {
        $capturedOptions = $options;

        return Http::response('', 200);
    });

    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);
    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('delivered')
        ->and($capturedOptions)->toBeArray()
        ->and($capturedOptions['verify'] ?? null)->toBeTrue()
        ->and($capturedOptions['allow_redirects'] ?? null)->toBeFalse()
        ->and($capturedOptions['proxy'] ?? null)->toBe('');
});
