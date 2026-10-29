<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Chatom\Webhooks\Tests\Fixtures\ProfileLedgerSpaceProvider;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Bus::fake();
    Http::fake();
    Http::preventStrayRequests();
    expect(app(GraphView::class)->order)->toContain(WebhooksPlugin::ID);
});

function dispatcherEndpoint(Space $space, array $attributes = []): WebhookEndpoint
{
    return WebhookStorage::endpoint($space)->newQuery()->create([
        'space' => $space->getId(),
        'storage_connection' => $space->connectionName(),
        'url' => 'https://hooks.test/events',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'revision' => 1,
        ...$attributes,
    ]);
}

it('durably stages the supplied event identity and returns only eligible deliveries on the first dispatch', function (): void {
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));
    $connection = app(SpaceTransactions::class)->connection($space->spaceId());
    $first = dispatcherEndpoint($space);
    $second = dispatcherEndpoint($space, ['revision' => 2]);
    dispatcherEndpoint($space, ['is_active' => false]);
    dispatcherEndpoint($space, ['events' => ['message.updated']]);
    dispatcherEndpoint($space, ['space' => 'another-space']);
    dispatcherEndpoint($space, ['storage_connection' => $space->connectionName().'-foreign']);
    $payload = ['event_id' => 'message.created:dispatcher', 'channel_id' => 'channel-1', 'message_id' => 'message-1'];
    $dispatcher = app(WebhookDispatcher::class);

    $outcome = $dispatcher->dispatch(OutboxEvent::MessageCreated, $payload);
    $intent = $connection->table($space->table('outbox'))->sole();
    $deliveries = WebhookStorage::delivery($space)->newQuery()->orderBy('id')->get();

    expect($outcome->eventId)->toBe($payload['event_id'])
        ->and($outcome->status)->toBe('fanned')
        ->and($outcome->replayed)->toBeFalse()
        ->and($outcome->eligibleCount)->toBe(2)
        ->and($outcome->deliveryIds)->toEqualCanonicalizing($deliveries->modelKeys())
        ->and($deliveries)->toHaveCount(2)
        ->and($deliveries->pluck('endpoint_id')->all())->toEqualCanonicalizing([(string) $first->getKey(), (string) $second->getKey()])
        ->and($intent->event_id)->toBe($payload['event_id'])
        ->and($intent->event)->toBe('message.created')
        ->and($intent->space)->toBe('default')
        ->and($intent->topic)->toBe('channel-1')
        ->and($intent->status)->toBe('fanned')
        ->and(json_decode($intent->payload, true, flags: JSON_THROW_ON_ERROR))->toEqual($payload);
    foreach ($deliveries as $delivery) {
        $revision = (string) $delivery->endpoint_id === (string) $first->getKey() ? 1 : 2;
        expect($delivery->event_id)->toBe($outcome->eventId)
            ->and($delivery->event)->toBe('message.created')
            ->and($delivery->destination_revision)->toBe($delivery->endpoint_id.':'.$revision)
            ->and($delivery->payload)->toEqual($payload)
            ->and($delivery->status)->toBe('pending')
            ->and($delivery->attempts)->toBe(0);
    }
    $before = $deliveries->map(static fn ($delivery): array => $delivery->getRawOriginal())->all();

    expect(fn () => $dispatcher->dispatch(OutboxEvent::MessageCreated, [
        ...$payload, 'channel_id' => 'changed-channel', 'message_id' => 'changed-message',
    ]))->toThrow(RuntimeException::class, 'OUTBOX_INTENT_CONFLICT');
    $replay = $dispatcher->dispatch(OutboxEvent::MessageCreated, $payload);

    expect($replay->eventId)->toBe($outcome->eventId)
        ->and($replay->status)->toBe('fanned')
        ->and($replay->replayed)->toBeTrue()
        ->and($replay->eligibleCount)->toBe(2)
        ->and($replay->deliveryIds)->toBe([])
        ->and((array) $connection->table($space->table('outbox'))->sole())->toBe((array) $intent)
        ->and(WebhookStorage::delivery($space)->newQuery()->orderBy('id')->get()->map(static fn ($delivery): array => $delivery->getRawOriginal())->all())->toBe($before);
    Http::assertNothingSent();
});

it('assigns a fresh identity to each event without a usable caller supplied identity', function (array $identity): void {
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));
    $connection = app(SpaceTransactions::class)->connection($space->spaceId());
    $endpoint = dispatcherEndpoint($space);
    $payload = [...$identity, 'message_id' => 'unkeyed-message'];
    $dispatcher = app(WebhookDispatcher::class);

    $first = $dispatcher->dispatch(OutboxEvent::MessageCreated, $payload);
    $second = $dispatcher->dispatch(OutboxEvent::MessageCreated, $payload);

    expect(Str::isUuid($first->eventId))->toBeTrue()
        ->and(Str::isUuid($second->eventId))->toBeTrue()
        ->and($first->eventId)->not->toBe($second->eventId)
        ->and($connection->table($space->table('outbox'))->count())->toBe(2)
        ->and(WebhookStorage::delivery($space)->newQuery()->count())->toBe(2);
    foreach ([$first, $second] as $outcome) {
        $intent = $connection->table($space->table('outbox'))->where('event_id', $outcome->eventId)->sole();
        $delivery = WebhookStorage::delivery($space)->newQuery()->where('event_id', $outcome->eventId)->sole();
        expect($outcome->status)->toBe('fanned')
            ->and($outcome->replayed)->toBeFalse()
            ->and($outcome->eligibleCount)->toBe(1)
            ->and($outcome->deliveryIds)->toBe([(string) $delivery->getKey()])
            ->and($delivery->endpoint_id)->toBe((string) $endpoint->getKey())
            ->and($delivery->payload)->toEqual($payload)
            ->and($intent->topic)->toBeNull()
            ->and(json_decode($intent->payload, true, flags: JSON_THROW_ON_ERROR))->toEqual($payload);
    }
    Http::assertNothingSent();
})->with([
    'absent' => [[]],
    'empty' => [['event_id' => '']],
    'null' => [['event_id' => null]],
    'non string' => [['event_id' => 42]],
]);

it('keeps the same caller supplied event identity independent in two owned space ledgers', function (): void {
    ChatomConfig::set('chatom.spaces', [ProfileLedgerSpaceProvider::class]);
    $spaces = app(SpaceDefinitions::class);
    $default = $spaces->get(SpaceId::from('default'));
    $ledger = $spaces->get(SpaceId::from('ledger'));
    (new SchemaFixtures)->migrate($ledger);
    $defaultEndpoint = dispatcherEndpoint($default);
    $ledgerEndpoint = dispatcherEndpoint($ledger);
    $eventId = 'message.created:shared-identity';
    $dispatcher = app(WebhookDispatcher::class);
    $defaultPayload = ['event_id' => $eventId, 'message_id' => 'default-message', 'channel_id' => 'default-channel'];
    $ledgerPayload = ['event_id' => $eventId, 'message_id' => 'ledger-message', 'channel_id' => 'ledger-channel'];

    $defaultOutcome = $dispatcher->dispatch(OutboxEvent::MessageCreated, $defaultPayload, 'default');
    $ledgerOutcome = $dispatcher->dispatch(OutboxEvent::MessageCreated, $ledgerPayload, 'ledger');

    expect($default->table('outbox'))->not->toBe($ledger->table('outbox'))
        ->and($defaultOutcome->deliveryIds)->not->toBe($ledgerOutcome->deliveryIds);
    foreach ([[$default, $defaultEndpoint, $defaultPayload, $defaultOutcome], [$ledger, $ledgerEndpoint, $ledgerPayload, $ledgerOutcome]] as [$space, $endpoint, $payload, $outcome]) {
        $connection = app(SpaceTransactions::class)->connection($space->spaceId());
        $intent = $connection->table($space->table('outbox'))->sole();
        $delivery = WebhookStorage::delivery($space)->newQuery()->sole();
        expect($outcome->eventId)->toBe($eventId)
            ->and($outcome->status)->toBe('fanned')
            ->and($outcome->replayed)->toBeFalse()
            ->and($outcome->eligibleCount)->toBe(1)
            ->and($outcome->deliveryIds)->toBe([(string) $delivery->getKey()])
            ->and($delivery->endpoint_id)->toBe((string) $endpoint->getKey())
            ->and($delivery->payload)->toEqual($payload)
            ->and($intent->event_id)->toBe($eventId)
            ->and($intent->space)->toBe($space->getId())
            ->and($intent->topic)->toBe($payload['channel_id'])
            ->and(json_decode($intent->payload, true, flags: JSON_THROW_ON_ERROR))->toEqual($payload);

        expect(fn () => $dispatcher->dispatch(OutboxEvent::MessageCreated, [...$payload, 'message_id' => 'replacement'], $space->getId()))
            ->toThrow(RuntimeException::class, 'OUTBOX_INTENT_CONFLICT');
        $replay = $dispatcher->dispatch(OutboxEvent::MessageCreated, $payload, $space->getId());

        expect($replay->eventId)->toBe($eventId)
            ->and($replay->replayed)->toBeTrue()
            ->and($replay->eligibleCount)->toBe(1)
            ->and($replay->deliveryIds)->toBe([])
            ->and((array) $connection->table($space->table('outbox'))->sole())->toBe((array) $intent)
            ->and(WebhookStorage::delivery($space)->newQuery()->sole()->getRawOriginal())->toBe($delivery->getRawOriginal());
    }
    Http::assertNothingSent();
});
