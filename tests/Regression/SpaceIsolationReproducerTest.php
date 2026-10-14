<?php

declare(strict_types=1);

use Chatom\Broadcasting\Internal\Drivers\LaravelEchoBroadcastDriver;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

/**
 * Webhook secret lookup is addressed by endpoint id alone. An id that lives only in
 * another space must not be served to a caller of this space, and the same id in two
 * spaces must still resolve to the secret of the space that owns the delivery.
 * Lookup by SpaceId + EndpointId (promoted in P2.16).
 */
it('REG-F08: secret lookup stays inside the owning space', function (): void {
    IsolatedSpaceDatabase::register('reg_f08');
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('beta')->connection('reg_f08')->tablePrefix('beta_chat'));
    (new SchemaFixtures)->migrate($registry->get('beta'));

    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);

    $betaSecret = 'whsec_oODJsZPu+PJV1jSfbbbiTM/S9Uf8sKG3akNw0D5kxHM=';
    $defaultSecret = 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=';
    $beta = app(EndpointAudience::class)->create(
        url: 'https://hooks.test/beta',
        events: ['message.created'],
        secret: $betaSecret,
        scope: DeliveryScope::Space,
        space: 'beta',
        storageConnection: 'reg_f08',
    );
    // The same endpoint id in the default space with another secret.
    $default = WebhookStorage::endpoint(app(SpaceDefinitions::class)->get(SpaceId::from('default')))->newQuery()->make([
        'url' => 'https://hooks.test/default',
        'events' => ['message.created'],
        'signing_secret' => $defaultSecret,
        'secret_version' => 1,
        'is_active' => true,
        'revision' => 1,
        'space' => 'default',
        'delivery_scope' => DeliveryScope::Storage->value,
    ]);
    $default->forceFill(['id' => $beta->getKey()])->save();

    // The lookup of the default space's endpoint must return the default secret, never the beta one and never fail.
    try {
        $served = app(WebhookSecretStore::class)->current(SpaceId::from('default'), WebhookEndpointId::from((string) $default->getKey()))->reveal();
        $observed = $served === $defaultSecret
            ? 'isolated'
            : 'cross-space-secret-lookup: the store served the secret of another space';
    } catch (UnknownWebhookEndpointException) {
        $observed = 'cross-space-secret-lookup: the same endpoint id in two spaces is ambiguous';
    }

    expect($observed)->toBe('isolated');
});

/**
 * Two spaces may hold a channel with the same id. The driver contract carries the space, so
 * non-default spaces publish on space-qualified realtime channel names (promoted in P2.14).
 */
it('REG-F23: equal channel ids of two spaces publish to distinct realtime channels', function (): void {
    $captured = [];
    $spy = new class($captured) implements Broadcaster
    {
        /** @param  list<string>  $captured */
        public function __construct(public array &$captured) {}

        public function auth($request) {}

        public function validAuthenticationResponse($request, $result) {}

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            foreach ($channels as $channel) {
                $this->captured[] = (string) $channel;
            }
        }
    };
    Broadcast::extend('reg-f23-spy', static fn (): Broadcaster => $spy);
    config()->set('broadcasting.connections.reg-f23-spy', ['driver' => 'reg-f23-spy']);
    config()->set('broadcasting.default', 'reg-f23-spy');

    // The payload stays empty because event data is not the space of a channel: the name alone must differ.
    $driver = new LaravelEchoBroadcastDriver(app(ChannelNamer::class));
    $driver->toChannel(SpaceId::from('alpha'), '1', 'chatom.message.created', []);
    $driver->toChannel(SpaceId::from('beta'), '1', 'chatom.message.created', []);

    $observed = count(array_unique($captured)) === 2
        ? 'distinct'
        : 'realtime-channel-collision: '.implode(' = ', $captured);

    expect($observed)->toBe('distinct');
});
