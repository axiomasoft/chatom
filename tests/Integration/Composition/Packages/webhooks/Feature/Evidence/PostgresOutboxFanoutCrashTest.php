<?php

declare(strict_types=1);

use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('keeps one destination row when two PostgreSQL sessions insert the same identity', function (): void {
    Bus::fake();
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    $prefix = 'fan'.bin2hex(random_bytes(3));

    config()->set('database.connections.fanout_a', $config);
    config()->set('database.connections.fanout_b', $config);
    DB::purge('fanout_a');
    DB::purge('fanout_b');

    $space = (new Space)->id('fanout')->connection('fanout_a')->tablePrefix($prefix);
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->migrate($space);

    $left = DB::connection('fanout_a');
    $endpointId = (string) Str::uuid7();
    $left->table($space->table('webhook_endpoints'))->insert([
        'id' => $endpointId,
        'url' => 'https://hooks.test/pg',
        'events' => json_encode(['message.created']),
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'revision' => 1,
        'space' => 'fanout',
        'allow_cross_scope' => false,
        'failure_count' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $stage = function (string $connection) use ($prefix): void {
        $bound = (new Space)->id('fanout')->connection($connection)->tablePrefix($prefix);
        $registry = spaceRegistryFixture(app(SpaceRegistry::class), $bound);
        $bound = $registry->get('fanout');
        OutboundIntent::stage(
            space: $bound,
            event: OutboxEvent::MessageCreated,
            eventId: 'message.created:pg',
            payload: ['channel_id' => 'c-1'],
            topic: 'c-1',
        );
    };

    $stage('fanout_a');
    $stage('fanout_b');

    expect($left->table($space->table('outbox'))->where('event_id', 'message.created:pg')->count())->toBe(1)
        ->and($left->table($space->table('webhook_deliveries'))->where('event_id', 'message.created:pg')->count())->toBe(1);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->rollback($space);
    DB::purge('fanout_a');
    DB::purge('fanout_b');
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);
