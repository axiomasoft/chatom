<?php

declare(strict_types=1);

use Chatom\Outbox\Data\OutboundIntent;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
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

    $panel = (new Panel)->id('fanout')->connection('fanout_a')->tablePrefix($prefix);
    (new PanelTablesBuilder)->createAll($panel);

    $left = DB::connection('fanout_a');
    $endpointId = (string) Str::uuid7();
    $left->table($panel->table('webhook_endpoints'))->insert([
        'id' => $endpointId,
        'url' => 'https://hooks.test/pg',
        'events' => json_encode(['message.created']),
        'signing_secret' => 'topsecret',
        'is_active' => true,
        'revision' => 1,
        'panel' => 'fanout',
        'allow_cross_scope' => false,
        'failure_count' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $stage = function (string $connection) use ($prefix): void {
        $bound = (new Panel)->id('fanout')->connection($connection)->tablePrefix($prefix);
        app(PanelRegistry::class)->register($bound);
        OutboundIntent::stage(
            panel: $bound,
            event: OutboxEvent::MessageCreated,
            eventId: 'message.created:pg',
            payload: ['channel_id' => 'c-1'],
            topic: 'c-1',
        );
    };

    $stage('fanout_a');
    $stage('fanout_b');

    expect($left->table($panel->table('outbox'))->where('event_id', 'message.created:pg')->count())->toBe(1)
        ->and($left->table($panel->table('webhook_deliveries'))->where('event_id', 'message.created:pg')->count())->toBe(1);

    PanelTransaction::connection($panel);
    (new PanelTablesBuilder)->dropAll($panel);
    DB::purge('fanout_a');
    DB::purge('fanout_b');
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);
