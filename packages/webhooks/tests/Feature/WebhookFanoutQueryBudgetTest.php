<?php

declare(strict_types=1);

use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Bus::fake();
    Http::fake();
    Http::preventStrayRequests();
});

it('fans out to 10 active endpoints in at most 2 webhook_deliveries statements with zero nested savepoints', function (): void {
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));

    foreach (range(1, 10) as $i) {
        WebhookStorage::endpoint($space)->newQuery()->create([
            'space' => $space->getId(),
            'storage_connection' => $space->connectionName(),
            'url' => "https://hooks.test/endpoint-{$i}",
            'events' => ['message.created'],
            'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
            'is_active' => true,
            'revision' => 1,
        ]);
    }

    $dispatcher = app(WebhookDispatcher::class);
    $payload = ['event_id' => 'message.created:fanout-budget-10', 'channel_id' => 'chan-1', 'message_id' => 'msg-1'];

    $connection = DB::connection($space->connectionName());
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $outcome = $dispatcher->dispatch(OutboxEvent::MessageCreated, $payload);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }

    $deliverySql = array_values(array_filter(
        array_map(static fn (array $q): string => str_replace(['"', '`'], '', strtolower((string) $q['query'])), $queries),
        static fn (string $sql): bool => str_contains($sql, 'chatom_webhook_deliveries'),
    ));
    $savepoints = array_values(array_filter(
        array_map(static fn (array $q): string => strtolower((string) $q['query']), $queries),
        static fn (string $sql): bool => str_contains($sql, 'savepoint'),
    ));

    expect($outcome->eligibleCount)->toBe(10)
        ->and($outcome->deliveryIds)->toHaveCount(10)
        ->and(WebhookStorage::delivery($space)->newQuery()->count())->toBe(10)
        ->and(count($deliverySql))->toBeLessThanOrEqual(2)
        ->and($savepoints)->toBe([]);
});
