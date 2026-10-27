<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Tests\Fixtures\Api\PushFixture as F;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('keeps send independent of roster size and each claimed page within a constant query budget', function (): void {
    $sendCounts = [];
    $measurements = [];
    $budget = json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/Architecture/effect-budgets.json'), true)['push'];
    foreach ([1, 100, 10000] as $count) {
        $channel = F::channel($count);
        F::db()->enableQueryLog();
        F::db()->flushQueryLog();
        F::send($channel);
        $send = F::db()->getQueryLog();
        F::db()->disableQueryLog();
        $sendCounts[] = count($send);
        ChatomConfig::override(['chatom.drivers.push' => 'null']);
        $nullChannel = F::channel(0);
        F::db()->enableQueryLog();
        F::db()->flushQueryLog();
        F::send($nullChannel);
        $nullCount = count(F::db()->getQueryLog());
        F::db()->disableQueryLog();
        ChatomConfig::override(['chatom.drivers.push' => 'probe']);
        expect(count($send) - $nullCount)->toBe(1);
        $parentWrites = array_filter($send, static fn ($q): bool => str_starts_with(strtolower($q['query']), 'insert') && str_contains($q['query'], 'outbox_deliveries'));
        expect($parentWrites)->toHaveCount(1);
        $claims = app(DeliveryLeases::class)->claim(F::space());
        $claim = $claims[0];
        F::db()->enableQueryLog();
        F::db()->flushQueryLog();
        $started = hrtime(true);
        app(DeliveryRelay::class)->dispatch($claim);
        $duration = (hrtime(true) - $started) / 1e6;
        $queries = F::db()->getQueryLog();
        F::db()->disableQueryLog();
        $staged = F::rows('core.push')->where('source_id', $claim->record->source->sourceId)->count();
        expect(count($queries))->toBeLessThanOrEqual($budget['fanout_after_claim']['normal_sql_max'])
            ->and($staged)->toBeLessThanOrEqual($budget['fanout_after_claim']['staged_children_max']);
        $measurements[] = ['recipients' => $count, 'send_sql' => count($send), 'null_send_sql' => $nullCount, 'parent_inserts' => count($parentWrites), 'page_sql' => count($queries), 'children' => $staged, 'page_ms' => $duration];
        // Remove this fixture's remaining work so the next iteration claims its own parent.
        F::rows()->delete();
        F::rows('core.push')->delete();
    }
    expect(array_unique($sendCounts))->toHaveCount(1);
    $directory = dirname(__DIR__, 3).'/var/quality/p3-9';

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    file_put_contents($directory.'/budget-'.F::db()->getDriverName().'.json', json_encode($measurements, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
});

it('does zero delivery and roster SQL for the null transport', function (): void {
    ChatomConfig::override(['chatom.drivers.push' => 'null']);
    $channel = F::channel(100);
    F::db()->enableQueryLog();
    F::db()->flushQueryLog();
    F::send($channel);
    $queries = F::db()->getQueryLog();
    F::db()->disableQueryLog();
    expect(array_filter($queries, static fn ($q): bool => str_contains($q['query'], 'outbox_deliveries')))->toBe([]);
});

it('settles continuation without progress in one CAS and rolls back a failed page within the same SQL budget', function (): void {
    F::send(F::channel(201));
    $leases = app(DeliveryLeases::class);
    $claim = $leases->claim(F::space())[0];
    F::db()->enableQueryLog();
    F::db()->flushQueryLog();
    expect($leases->settle($claim, DeliveryResult::continued(new DateTimeImmutable('@0'))))->toBeTrue();
    $queries = F::db()->getQueryLog();
    F::db()->disableQueryLog();
    expect($queries)->toHaveCount(1)->and(F::rows()->value('last_error_code'))->toBe('DELIVERY_CONTINUATION_WITHOUT_PROGRESS')
        ->and(F::rows()->value('attempts'))->toBe(1);
    F::retry();
    $claim = $leases->claim(F::space())[0];
    $fail = true;
    DB::listen(static function (QueryExecuted $q) use (&$fail): void {
        if ($fail && str_starts_with(strtolower($q->sql), 'update') && str_contains($q->sql, 'progress') && ! str_contains($q->sql, 'CASE')) {
            $fail = false;

            throw new RuntimeException('page checkpoint failure');
        }
    });
    F::db()->enableQueryLog();
    F::db()->flushQueryLog();
    app(DeliveryRelay::class)->dispatch($claim);
    $queries = F::db()->getQueryLog();
    F::db()->disableQueryLog();
    expect($fail)->toBeFalse()->and(count($queries))->toBeLessThanOrEqual(5)
        ->and(F::rows('core.push')->count())->toBe(0)->and(F::rows()->value('progress'))->toBeNull()
        ->and(F::rows()->value('status'))->toBe('pending')->and(F::rows()->value('attempts'))->toBe(2);
});
