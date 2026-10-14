<?php

declare(strict_types=1);

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use StandardWebhooks\Exception\WebhookVerificationException;
use StandardWebhooks\Webhook;

uses(RefreshDatabase::class);

/**
 * F08 / O2.6: an endpoint id is unique only inside its space. Two spaces hold the same id with different secrets;
 * the store, rotation and delivery signing address the pair (SpaceId, WebhookEndpointId) and never cross.
 */
const SECRET_ISOLATION_BETA = 'whsec_oODJsZPu+PJV1jSfbbbiTM/S9Uf8sKG3akNw0D5kxHM=';
const SECRET_ISOLATION_DEFAULT = 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=';

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

/** @return array{beta: Space, id: WebhookEndpointId} */
function secretIsolationSpaces(): array
{
    IsolatedSpaceDatabase::register('secret_isolation');
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('beta')->connection('secret_isolation')->tablePrefix('beta_chat'));
    $beta = $registry->get('beta');
    (new SchemaFixtures)->migrate($beta);

    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);

    $created = app(EndpointAudience::class)->create(
        url: 'https://hooks.test/beta',
        events: ['message.created'],
        secret: SECRET_ISOLATION_BETA,
        scope: DeliveryScope::Space,
        space: 'beta',
        storageConnection: 'secret_isolation',
    );
    // The same endpoint id in the default space, with another secret.
    WebhookStorage::endpoint(app(SpaceDefinitions::class)->get(SpaceId::from('default')))->newQuery()->make([
        'url' => 'https://hooks.test/default',
        'events' => ['message.created'],
        'signing_secret' => SECRET_ISOLATION_DEFAULT,
        'secret_version' => 1,
        'is_active' => true,
        'revision' => 1,
        'space' => 'default',
        'delivery_scope' => DeliveryScope::Storage->value,
    ])->forceFill(['id' => $created->getKey()])->save();

    return ['beta' => $beta, 'id' => WebhookEndpointId::from((string) $created->getKey())];
}

it('serves the secret of the space that owns the endpoint', function (): void {
    ['id' => $id] = secretIsolationSpaces();
    $store = app(WebhookSecretStore::class);

    expect($store->current(SpaceId::from('beta'), $id)->reveal())->toBe(SECRET_ISOLATION_BETA)
        ->and($store->current(SpaceId::from('default'), $id)->reveal())->toBe(SECRET_ISOLATION_DEFAULT)
        ->and(fn () => $store->current(SpaceId::from('beta'), WebhookEndpointId::from('missing')))->toThrow(UnknownWebhookEndpointException::class)
        ->and(fn () => $store->previous(SpaceId::from('default'), WebhookEndpointId::from('missing'), new DateTimeImmutable))->toThrow(UnknownWebhookEndpointException::class);
});

it('keeps the other space untouched when a secret rotates', function (): void {
    ['id' => $id] = secretIsolationSpaces();
    $store = app(WebhookSecretStore::class);
    $grace = new DateTimeImmutable('+1 hour');

    $version = $store->rotate(SpaceId::from('default'), $id, Secret::fromString('whsec_FjZ6rLZ6SgF8jairlWgsyzkIY3gPcRTdoKDgxVZEx8Q=', 2), $grace);

    expect($version)->toBe(2)
        ->and($store->current(SpaceId::from('default'), $id)->version())->toBe(2)
        ->and($store->previous(SpaceId::from('default'), $id, new DateTimeImmutable)?->reveal())->toBe(SECRET_ISOLATION_DEFAULT)
        ->and($store->current(SpaceId::from('beta'), $id)->reveal())->toBe(SECRET_ISOLATION_BETA)
        ->and($store->current(SpaceId::from('beta'), $id)->version())->toBe(1)
        ->and($store->previous(SpaceId::from('beta'), $id, new DateTimeImmutable))->toBeNull();
});

it('signs a delivery of the beta space with the beta secret', function (): void {
    ['beta' => $beta, 'id' => $id] = secretIsolationSpaces();
    $captured = [];
    Http::fake(function (Request $request) use (&$captured) {
        $captured[] = $request;

        return Http::response('', 200);
    });
    $endpoint = WebhookStorage::endpoint($beta)->newQuery()->findOrFail($id->value);
    $delivery = WebhookStorage::delivery($beta)->newQuery()->create([
        'endpoint_id' => $endpoint->getKey(), 'event' => 'message.created', 'event_id' => 'evt-isolation',
        'destination_revision' => $endpoint->getKey().':'.$endpoint->revision,
        'payload' => ['id' => 'm-1', 'channel_id' => 'c-1', 'sender' => ['type' => 'user', 'id' => 'u-1'], 'type' => 'text'],
        'status' => 'pending', 'attempts' => 0, 'next_retry_at' => now(),
    ]);

    (new DeliverWebhook(deliveryId: (string) $delivery->getKey(), space: SpaceId::from('beta')))->handle(app(WebhookDispatcher::class));

    expect($delivery->refresh()->status)->toBe('delivered')
        ->and($captured)->toHaveCount(1);
    $headers = [
        'webhook-id' => $captured[0]->header('webhook-id')[0],
        'webhook-timestamp' => $captured[0]->header('webhook-timestamp')[0],
        'webhook-signature' => $captured[0]->header('webhook-signature')[0],
    ];
    expect((new Webhook(SECRET_ISOLATION_BETA))->verify($captured[0]->body(), $headers))->toBeArray()
        ->and(fn () => (new Webhook(SECRET_ISOLATION_DEFAULT))->verify($captured[0]->body(), $headers))->toThrow(WebhookVerificationException::class);
});
