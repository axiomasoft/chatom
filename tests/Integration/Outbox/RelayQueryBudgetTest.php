<?php

declare(strict_types=1);

use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\OutboxRelay;
use Chatom\Outbox\Internal\OutboxRowStatus;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Testkit\Internal\Services\QueryProbe;
use Chatom\Tests\Support\Outbox\RelayFixture as F;
use Illuminate\Support\Str;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('relays open outbox rows without insertOrIgnore, redundant SELECT FOR UPDATE, or single-origin CASE sort', function (): void {
    $space = app(SpaceDefinitions::class)->get(F::space());
    $connection = app(SpaceTransactions::class)->connection(F::space());
    $table = $space->table('outbox');
    $now = DeliveryClock::now($connection);

    // Warm up readyTables cache on the same relay instance.
    $relay = app(OutboxRelay::class);
    $relay->process(limit: 10);

    $connection->table($table)->insert([
        'id' => (string) Str::uuid7(),
        'event_id' => 'evt-relay-budget-1',
        'space' => 'default',
        'topic' => 'chan-1',
        'event' => 'test.relay.event',
        'payload' => json_encode(['hello' => 'world'], JSON_THROW_ON_ERROR),
        'available_at' => $now,
        'status' => OutboxRowStatus::Open->value,
        'attempts' => 0,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $trace = QueryProbe::capture(function () use ($relay): void {
        expect($relay->process(limit: 10))->toBe(1);
    });

    $outboxSql = array_values(array_filter(
        array_map(static fn (array $q): string => str_replace(['"', '`'], '', strtolower($q['sql'])), $trace->queries),
        static fn (string $sql): bool => str_contains($sql, 'chatom_outbox') && ! str_contains($sql, 'chatom_outbox_deliveries'),
    ));

    // Exactly 1 claim SELECT + 1 finalize UPDATE (no failing INSERT, no redundant lockExisting SELECT).
    expect($outboxSql)->toHaveCount(2)
        ->and($outboxSql[0])->toStartWith('select')
        ->and($outboxSql[0])->not->toContain('order by case')
        ->and($outboxSql[1])->toStartWith('update');
});

it('claims, dispatches, and settles a delivery with inline clock, single beforeSend, and single atomic settle UPDATE', function (): void {
    F::stage('budget-source', 'budget-endpoint');

    $claim = null;
    $claimTrace = QueryProbe::capture(function () use (&$claim): void {
        $claims = app(DeliveryLeases::class)->claim(F::space(), limit: 1, allOrigins: true);
        expect($claims)->toHaveCount(1);
        $claim = $claims[0];
    });

    $claimSql = array_map(static fn (array $q): string => str_replace(['"', '`'], '', strtolower($q['sql'])), $claimTrace->queries);

    // 1 claim SELECT (with inline __db_now and no ORDER BY CASE on single origin) + 1 lease UPDATE.
    expect($claimSql)->toHaveCount(2)
        ->and($claimSql[0])->toContain('__db_now')
        ->and($claimSql[0])->not->toContain('order by case')
        ->and($claimSql[1])->toStartWith('update');

    $dispatchTrace = QueryProbe::capture(function () use ($claim): void {
        expect(app(DeliveryRelay::class)->dispatch($claim))->toBeTrue();
    });

    $dispatchSql = array_map(static fn (array $q): string => str_replace(['"', '`'], '', strtolower($q['sql'])), $dispatchTrace->queries);

    // 1 post-construction beforeSend SELECT + 1 atomic settle UPDATE (no second beforeSend, no settle SELECT FOR UPDATE).
    expect($dispatchSql)->toHaveCount(2)
        ->and($dispatchSql[0])->toStartWith('select')
        ->and($dispatchSql[1])->toStartWith('update')
        ->and(F::row()->value('status'))->toBe('succeeded');
});

it('settles retry and exhausted outcomes atomically in one UPDATE without SELECT FOR UPDATE', function (): void {
    F::$maxAttempts = 2;
    F::stage('retry-source', 'retry-endpoint');
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];

    $retryTrace = QueryProbe::capture(function () use ($claim): void {
        expect(app(DeliveryLeases::class)->settle($claim, DeliveryResult::retry(new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')), 'TEMP_FAIL')))->toBeTrue();
    });

    expect($retryTrace->queries)->toHaveCount(1)
        ->and(strtolower($retryTrace->queries[0]['sql']))->toStartWith('update')
        ->and(F::row()->value('status'))->toBe('pending')
        ->and(F::row()->value('last_error_code'))->toBe('TEMP_FAIL');

    F::row()->update(['available_at' => '2000-01-01 00:00:00']);
    $second = app(DeliveryLeases::class)->claim(F::space())[0];

    $deadTrace = QueryProbe::capture(function () use ($second): void {
        expect(app(DeliveryLeases::class)->settle($second, DeliveryResult::retry(new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')), 'FINAL_FAIL')))->toBeTrue();
    });

    expect($deadTrace->queries)->toHaveCount(1)
        ->and(strtolower($deadTrace->queries[0]['sql']))->toStartWith('update')
        ->and(F::row()->value('status'))->toBe('dead')
        ->and(F::row()->value('last_error_code'))->toBe('FINAL_FAIL')
        ->and(F::row()->value('completed_at'))->not->toBeNull();
});
