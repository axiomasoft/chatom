<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\RelayDoctor;
use Chatom\Outbox\Internal\RelayHeartbeat;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Tests\Support\Outbox\RelayFixture as F;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('filters unsupported versions without spending attempts and drains captured versions during rolling deploy', function (): void {
    F::stage('v1');
    F::$version = 2;
    F::$supported = [1, 2];
    F::reload();
    F::stage('v2');
    F::row()->where('source_id', 'v2')->update(['created_at' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(F::space()), -7200)]);
    app(RelayHeartbeat::class)->advertise(app(SpaceDefinitions::class)->default(), app(PluginContributions::class)->graph()->deliveries);
    F::$version = 1;
    F::$supported = [1];
    F::reload();
    app(DeliveryRelay::class)->processSpace(F::space(), 10);
    expect(F::row()->where('source_id', 'v1')->value('status'))->toBe('succeeded')
        ->and(F::row()->where('source_id', 'v2')->value('attempts'))->toBe(0)
        ->and(F::row()->where('source_id', 'v2')->value('status'))->toBe('pending');
    F::$version = 2;
    F::$supported = [1, 2];
    F::$maxAttempts = 9;
    F::reload();
    app(DeliveryRelay::class)->processSpace(F::space(), 10);
    expect(F::row()->where('status', 'succeeded')->count())->toBe(2)
        ->and(array_map(fn ($r) => $r->version, F::$sent))->toBe([1, 2]);
});

it('diagnoses removed support and recovers the same dead row after compatible support is restored', function (): void {
    $id = F::stage();
    F::row()->update(['created_at' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(F::space()), -7200)]);
    F::$version = 2;
    F::$supported = [2];
    F::reload();
    expect(app(DeliveryLeases::class)->claim(F::space()))->toBe([]);
    app(DeliveryLeases::class)->parkUnsupported(F::space(), 1, 1);
    expect(F::row()->value('last_error_code'))->toBe('DELIVERY_PAYLOAD_VERSION_UNSUPPORTED')
        ->and(F::row()->value('attempts'))->toBe(0);
    [$findings, $facts] = app(RelayDoctor::class)->slice(app(SpaceDefinitions::class)->default());
    expect($facts['oldest_unsupported_at'])->not->toBeNull();
    F::$supported = [1, 2];
    F::reload();
    // Horizon uses the DB clock; keep this fixture independent of today's calendar date.
    F::row()->update(['created_at' => DeliveryClock::now(app(SpaceTransactions::class)->connection(F::space()))]);
    app(DeliveryOperator::class)->redrive(F::space(), $id, 1, ActorRef::of('operator', 'ops'), 'SUPPORT_RESTORED');
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    expect(F::row()->value('delivery_id'))->toBe($id->value)->and(F::row()->value('handler_version'))->toBe(1)
        ->and(F::row()->value('status'))->toBe('succeeded');
});
