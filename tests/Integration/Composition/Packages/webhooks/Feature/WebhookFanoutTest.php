<?php

declare(strict_types=1);

use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Webhooks\Internal\Services\WebhookFanout;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('refuses an endpoint stored for another connection unless that revision is allowlisted', function (): void {
    $space = app(SpaceRegistry::class)->get('default');
    $connection = $space->connectionName();

    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/foreign',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'storage_connection' => $connection.'-other',
        'allow_cross_scope' => false,
    ]);
    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/allowed',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'storage_connection' => $connection.'-other',
        'delivery_scope' => 'trusted_global',
        'scope_allowlist' => ['default'],
        'allow_cross_scope' => true,
    ]);

    OutboundIntent::stage(
        space: $space,
        event: OutboxEvent::MessageCreated,
        eventId: 'message.created:scope',
        payload: ['channel_id' => 'c-1'],
    );

    expect(WebhookDelivery::query()->count())->toBe(1)
        ->and(DB::table('chatom_webhook_deliveries')->where('event_id', 'message.created:scope')->count())->toBe(1);
});

it('does not swallow integrity errors while creating an eligible delivery', function (bool $unique): void {
    $space = app(SpaceRegistry::class)->get('default');
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/receive', 'events' => ['message.created'],
        'signing_secret' => 'whsec_'.base64_encode(random_bytes(32)), 'is_active' => true,
    ]);
    $realConnection = app(SpaceTransactions::class)->connection($space->spaceId());
    $previous = new PDOException('injected integrity failure');
    $previous->errorInfo = ['23000', $unique ? 1062 : 1452, 'injected integrity failure'];
    $class = $unique ? UniqueConstraintViolationException::class : QueryException::class;
    $exception = new $class($space->connectionName(), 'insert into deliveries', [], $previous);

    $deliveriesBuilder = Mockery::mock(Builder::class);
    $deliveriesBuilder->shouldReceive('insertOrIgnore')->once()->andThrow($exception);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('table')
        ->with($space->table('webhook_endpoints'))
        ->andReturnUsing(static fn (): Builder => $realConnection->table($space->table('webhook_endpoints')));
    $connection->shouldReceive('table')
        ->with($space->table('webhook_deliveries'))
        ->andReturn($deliveriesBuilder);

    $transactions = Mockery::mock(SpaceTransactions::class);
    $transactions->shouldReceive('connection')->andReturn($connection);

    expect(fn () => (new WebhookFanout($transactions))->consume($space, new OutboxRecord(
        'integrity-failure', 'message.created', ['channel_id' => 'c-1'], null,
    )))->toThrow($class)
        ->and(WebhookDelivery::query()->count())->toBe(0);

    // Also verify a silent unrelated collision (0 inserted with no matching event_id/destination_revision) throws.
    $silentBuilder = Mockery::mock(Builder::class);
    $silentBuilder->shouldReceive('insertOrIgnore')->once()->andReturn(0);
    $silentBuilder->shouldReceive('where')->with('event_id', 'silent-collision')->andReturnSelf();
    $silentBuilder->shouldReceive('whereIn')->with('destination_revision', [(string) $endpoint->getKey().':1'])->andReturnSelf();
    $silentBuilder->shouldReceive('get')->with(['id', 'destination_revision'])->andReturn(collect());

    $silentConnection = Mockery::mock(Connection::class);
    $silentConnection->shouldReceive('table')
        ->with($space->table('webhook_endpoints'))
        ->andReturnUsing(static fn (): Builder => $realConnection->table($space->table('webhook_endpoints')));
    $silentConnection->shouldReceive('table')
        ->with($space->table('webhook_deliveries'))
        ->andReturn($silentBuilder);

    $silentTransactions = Mockery::mock(SpaceTransactions::class);
    $silentTransactions->shouldReceive('connection')->andReturn($silentConnection);

    expect(fn () => (new WebhookFanout($silentTransactions))->consume($space, new OutboxRecord(
        'silent-collision', 'message.created', ['channel_id' => 'c-1'], null,
    )))->toThrow(RuntimeException::class, 'WEBHOOK_DELIVERY_INSERT_FAILED');
})->with(['foreign key' => false, 'unrelated unique key' => true]);
