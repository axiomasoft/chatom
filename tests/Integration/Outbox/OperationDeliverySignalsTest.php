<?php

declare(strict_types=1);

use Chatom\Notifications\Internal\PushFanout;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Telemetry\Signals;
use Chatom\Tests\Fixtures\Api\PushFixture as F;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

pest()->group('committed-baseline');

beforeEach(function (): void {
    F::boot();
    app()->instance(SignalRecorder::class, new RecordingSignalRecorder);
    app()->forgetInstance(Signals::class);
});

it('reports a repeated message send as replayed without another delivery', function (): void {
    $channel = F::channel();
    F::send($channel, client: 'signal-replay');
    $deliveries = F::rows()->count();
    F::send($channel, client: 'signal-replay');
    $events = app(SignalRecorder::class)->events();
    $counts = array_values(array_filter($events, static fn (array $event): bool => ($event['signal'] ?? '') === 'SIG-OPERATION'));
    $traces = array_values(array_filter($events, static fn (array $event): bool => ($event['name'] ?? '') === 'SIG-OPERATION'));

    expect($counts)->toHaveCount(2)
        ->and($counts[0]['labels']['outcome'])->toBe('created')
        ->and($counts[1]['labels']['outcome'])->toBe('replayed')
        ->and($traces[1]['fields']['outcome'])->toBe('replayed')
        ->and($traces[1]['fields']['receipt'])->toBe('replayed')
        ->and(F::rows()->count())->toBe($deliveries);
});

it('measures elapsed operation time across a slow persist stage', function (): void {
    $channel = F::channel();
    $delayed = false;
    DB::listen(static function (QueryExecuted $query) use (&$delayed): void {
        if (! $delayed && str_starts_with(strtolower($query->sql), 'insert into') && str_contains($query->sql, 'chatom_messages')) {
            $delayed = true;
            usleep(120000);
        }
    });
    F::send($channel);
    $traces = array_values(array_filter(app(SignalRecorder::class)->events(), static fn (array $event): bool => ($event['name'] ?? '') === 'SIG-OPERATION'));

    expect($delayed)->toBeTrue()
        ->and($traces)->toHaveCount(1)
        ->and($traces[0]['fields']['duration'])->toBeGreaterThanOrEqual(100);
});

it('records lifecycle telemetry for a real push fanout delivery', function (bool $fail): void {
    F::send();
    $parent = F::rows()->sole();

    if ($fail) {
        app()->bind(PushFanout::class, fn () => new class implements DeliveryHandler
        {
            public function deliver(DeliveryRecord $delivery): DeliveryResult
            {
                return DeliveryResult::permanentFailure('DELIVERY_HANDLER_EXCEPTION');
            }
        });
    }
    app()->forgetInstance(DeliveryRelay::class);
    F::drain(1);
    $events = app(SignalRecorder::class)->events();
    $traces = array_values(array_filter($events, static fn (array $event): bool => ($event['name'] ?? '') === 'SIG-DELIVERY'
        && ($event['fields']['delivery'] ?? '') === $parent->delivery_id));
    $counts = array_values(array_filter($events, static fn (array $event): bool => ($event['signal'] ?? '') === 'SIG-DELIVERY'
        && ($event['labels']['consumer'] ?? '') === 'core.push.fanout'));

    expect(F::rows()->value('status'))->toBe($fail ? 'dead' : 'succeeded')
        ->and($traces)->toHaveCount(1)
        ->and($counts)->toHaveCount(1)
        ->and($traces[0]['fields']['event'])->toBe($parent->source_event_id)
        ->and($traces[0]['fields']['consumer'])->toBe('core.push.fanout')
        ->and($traces[0]['fields']['attempt'])->toBe(1)
        ->and($traces[0]['fields']['status'])->toBe($fail ? 'dead' : 'succeeded')
        ->and($traces[0]['fields']['lease'])->toBe('none')
        ->and($traces[0]['fields']['latency'])->toBeGreaterThanOrEqual(0)
        ->and($traces[0]['fields']['error_code'])->toBe($fail ? 'handler_exception' : 'none')
        ->and($traces[0]['fields']['destination_hash'])->toBe(hash('sha256', $parent->destination_key));
})->with([false, true]);
