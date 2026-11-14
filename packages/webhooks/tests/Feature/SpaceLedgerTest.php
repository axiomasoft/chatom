<?php

declare(strict_types=1);

use Chatom\Audit\Contracts\AuditRecorder;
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
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

// These cases create a second schema on the selected engine. MySQL DDL commits its transaction,
// so let the services own their transactions and reverse the additional schema explicitly.
beforeEach(function (): void {
    Bus::fake();
    Http::fake();
    Http::preventStrayRequests();
    ChatomConfig::override([
        'chatom.spaces' => [ProfileLedgerSpaceProvider::class],
        'chatom-webhooks.egress.profiles' => ['corp' => [
            'allowed_private_cidrs' => ['10.20.0.0/16'], 'allowed_hosts' => ['hooks.internal'],
        ]],
    ]);
    $spaces = app(SpaceDefinitions::class);
    $this->defaultSpace = $spaces->get(SpaceId::from('default'));
    $this->ledger = $spaces->get(SpaceId::from('ledger'));
    (new SchemaFixtures)->migrate($this->defaultSpace);
    (new SchemaFixtures)->migrate($this->ledger);
});

afterEach(function (): void {
    (new SchemaFixtures)->rollback($this->ledger);
    (new SchemaFixtures)->rollback($this->defaultSpace);
});

function ledgerEndpoint(Space $space): WebhookEndpoint
{
    return WebhookStorage::endpoint($space)->newQuery()->create([
        'space' => $space->getId(),
        'storage_connection' => $space->connectionName(),
        'url' => 'https://hooks.test/events',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'revision' => 1,
    ]);
}

it('assigns in the selected space ledger even when the subscription names a different space', function (): void {
    $space = $this->ledger;
    $endpoint = WebhookStorage::endpoint($space)->newQuery()->create([
        'space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'whsec_tKhJxjdGr1SaiDPaqm32FaOub40Ov3WxsfECko4oUXo=', 'delivery_scope' => 'trusted_global',
        'scope_allowlist' => ['default'], 'is_active' => true, 'revision' => 1,
    ]);

    $this->artisan('chatom:webhooks:egress-profile', [
        'endpoint' => $endpoint->getKey(), 'profile' => 'corp', '--space' => 'ledger',
    ])->assertExitCode(0);
    expect($endpoint->refresh()->egress_profile)->toBe('corp')->and($endpoint->revision)->toBe(2)
        ->and(WebhookEndpoint::query()->count())->toBe(0)
        ->and(resolve(AuditRecorder::class)->recorded())->toHaveCount(1);
});

it('keeps the same caller supplied event identity independent in two owned space ledgers', function (): void {
    expect(app(GraphView::class)->order)->toContain(WebhooksPlugin::ID);
    $default = $this->defaultSpace;
    $ledger = $this->ledger;
    $defaultEndpoint = ledgerEndpoint($default);
    $ledgerEndpoint = ledgerEndpoint($ledger);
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
