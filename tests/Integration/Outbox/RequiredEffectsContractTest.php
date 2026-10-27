<?php

declare(strict_types=1);

use Chatom\Messages\Models\Message;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Tests\Fixtures\Api\PushFixture;
use Chatom\Tests\Support\Outbox\RelayFixture as F;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('records configured published push before commit and recovers its bounded recipients without a wake', function (): void {
    PushFixture::boot();
    $fixture = PushFixture::class;
    $channel = $fixture::channel();
    $fixture::db()->beginTransaction();
    $result = $fixture::send($channel);
    expect($fixture::rows()->count())->toBe(1)->and($fixture::rows()->value('source_id'))->toBe('message.created:'.$result->message->id->value)
        ->and($fixture::$sent)->toBe([])->and($fixture::$bulk)->toBe([]);
    $fixture::db()->commit();
    $fixture::drain();
    expect($fixture::$sent)->toHaveCount(1)->and($fixture::rows()->value('status'))->toBe('succeeded');
});

it('rolls back the accepted message when its configured required push intent cannot persist', function (): void {
    PushFixture::boot();
    $fixture = PushFixture::class;
    $channel = $fixture::channel();
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'outbox_deliveries')) {
            $fail = false;

            throw new RuntimeException('required push intent failure');
        }
    });
    expect(fn () => $fixture::send($channel))->toThrow(RuntimeException::class, 'required push intent failure');
    expect(Message::query()->count())->toBe(0)->and($fixture::rows()->count())->toBe(0)
        ->and($fixture::db()->table('chatom_outbox')->where('event_id', 'like', 'message.created:%')->count())->toBe(0);
});

it('atomically stages every required destination before commit and rolls back partial fanout', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    F::$failFanout = true;
    expect(fn () => app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'required', []))
        ->toThrow(RuntimeException::class, 'third consumer staging fault');
    expect(F::row()->count())->toBe(0)
        ->and(app(SpaceTransactions::class)->connection(F::space())->table($space->table('outbox'))->count())->toBe(0);
    F::$failFanout = false;
    $result = app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'required', []);
    expect($result->status)->toBe('fanned')->and($result->consumers)->toContain('test.relay')
        ->and(F::row()->where('status', 'pending')->count())->toBe(3)->and(F::$sent)->toBe([]);
    // Delivery mode applies only to future producers; an arbitrary legacy-mode setting cannot suppress debts.
    config(['chatom.push.delivery_mode' => 'legacy_after_commit']);
    $this->artisan('chatom:relay', ['--central' => true])->assertSuccessful();
    expect(F::row()->where('status', 'succeeded')->count())->toBe(3)->and(F::$sent)->toHaveCount(3);
});

it('retains event provenance while required work is pending leased or dead and prunes after terminal cancellation', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'retained', []);
    $db = app(SpaceTransactions::class)->connection(F::space());
    $db->table($space->table('outbox'))->update(['created_at' => '2000-01-01 00:00:00']);
    $claims = app(DeliveryLeases::class)->claim(F::space(), 2);
    app(DeliveryLeases::class)->settle($claims[0], DeliveryResult::permanentFailure('POISON'));
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();
    expect($db->table($space->table('outbox'))->where('event_id', 'retained')->exists())->toBeTrue()
        ->and(F::row()->pluck('status')->all())->toEqualCanonicalizing(['dead', 'leased', 'pending']);
    F::row()->update(['status' => 'cancelled']);
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();
    expect($db->table($space->table('outbox'))->where('event_id', 'retained')->exists())->toBeFalse();
    // Payload is self-contained even after source pruning.
    expect(json_decode(F::row()->value('payload'), true)['destination_revision'])->toBe('endpoint-v1');
});

it('rejects changed canonical facts under an existing event identity without creating replacement work', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'immutable', ['fact' => 'original']);
    expect(fn () => app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'immutable', ['fact' => 'replacement']))
        ->toThrow(RuntimeException::class, 'OUTBOX_INTENT_CONFLICT');
    expect(F::row()->count())->toBe(3)
        ->and(json_decode(app(SpaceTransactions::class)->connection(F::space())->table($space->table('outbox'))->value('payload'), true))->toBe(['fact' => 'original']);
});
