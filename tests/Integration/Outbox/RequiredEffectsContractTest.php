<?php

declare(strict_types=1);

use Chatom\Messages\Models\Message;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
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
    $staged = ['rows' => $fixture::rows()->count(), 'source_id_is_message_created' => $fixture::rows()->value('source_id') === 'message.created:'.$result->message->id->value,
        'sent' => $fixture::$sent, 'bulk' => $fixture::$bulk];
    expect($fixture::rows()->count())->toBe(1)->and($fixture::rows()->value('source_id'))->toBe('message.created:'.$result->message->id->value)
        ->and($fixture::$sent)->toBe([])->and($fixture::$bulk)->toBe([]);
    $fixture::db()->commit();
    $fixture::drain();
    $drained = ['sent' => count($fixture::$sent), 'status' => $fixture::rows()->value('status')];
    expect($fixture::$sent)->toHaveCount(1)->and($fixture::rows()->value('status'))->toBe('succeeded');
    ConformanceProofControl::verify('tests/Integration/Outbox/RequiredEffectsContractTest.php::records configured published push before commit and recovers its bounded recipients without a wake', 'required-effects/v1', ['staged' => $staged, 'drained' => $drained,
        'outcome' => $drained['status'] === 'succeeded' ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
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
    $rejections = [];
    expect(ConformanceProofControl::observeException(fn () => $fixture::send($channel), $rejections, 'required_push'))->toThrow(RuntimeException::class, 'required push intent failure');
    expect(Message::query()->count())->toBe(0)->and($fixture::rows()->count())->toBe(0)
        ->and($fixture::db()->table('chatom_outbox')->where('event_id', 'like', 'message.created:%')->count())->toBe(0);
    ConformanceProofControl::verify('tests/Integration/Outbox/RequiredEffectsContractTest.php::rolls back the accepted message when its configured required push intent cannot persist', 'required-effects/v1', [
        'messages' => Message::query()->count(), 'deliveries' => $fixture::rows()->count(), 'events' => $fixture::db()->table('chatom_outbox')->where('event_id', 'like', 'message.created:%')->count(),
        'rejection' => $rejections, 'outcome' => ($rejections['required_push'] ?? null) !== null ? 'rejected' : 'accepted', 'diagnostic' => $rejections['required_push']['message'] ?? '',
    ]);

});

it('atomically stages every required destination before commit and rolls back partial fanout', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    F::$failFanout = true;
    $rejections = [];
    expect(ConformanceProofControl::observeException(fn () => app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'required', []), $rejections, 'partial_fanout'))
        ->toThrow(RuntimeException::class, 'third consumer staging fault');
    expect(F::row()->count())->toBe(0)
        ->and(app(SpaceTransactions::class)->connection(F::space())->table($space->table('outbox'))->count())->toBe(0);
    $rolledBack = ['deliveries' => F::row()->count(), 'events' => app(SpaceTransactions::class)->connection(F::space())->table($space->table('outbox'))->count()];
    F::$failFanout = false;
    $result = app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'required', []);
    expect($result->status)->toBe('fanned')->and($result->consumers)->toContain('test.relay')
        ->and(F::row()->where('status', 'pending')->count())->toBe(3)->and(F::$sent)->toBe([]);
    // Delivery mode applies only to future producers; an arbitrary legacy-mode setting cannot suppress debts.
    config(['chatom.push.delivery_mode' => 'legacy_after_commit']);
    $this->artisan('chatom:relay', ['--central' => true])->assertSuccessful();
    expect(F::row()->where('status', 'succeeded')->count())->toBe(3)->and(F::$sent)->toHaveCount(3);
    ConformanceProofControl::verify('tests/Integration/Outbox/RequiredEffectsContractTest.php::atomically stages every required destination before commit and rolls back partial fanout', 'required-effects/v1', ['partial_fanout' => $rejections, 'rolled_back' => $rolledBack, 'event_status' => $result->status, 'consumers' => $result->consumers, 'succeeded' => F::row()->where('status', 'succeeded')->count(), 'sent_count' => count(F::$sent), 'outcome' => F::row()->where('status', 'succeeded')->count() === 3 && $rolledBack === ['deliveries' => 0, 'events' => 0] ? 'accepted' : 'rejected', 'diagnostic' => '']);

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
    $rejections = [];
    expect(ConformanceProofControl::observeException(fn () => app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'immutable', ['fact' => 'replacement']), $rejections, 'immutable_fact'))
        ->toThrow(RuntimeException::class, 'OUTBOX_INTENT_CONFLICT');
    expect(F::row()->count())->toBe(3)
        ->and(json_decode(app(SpaceTransactions::class)->connection(F::space())->table($space->table('outbox'))->value('payload'), true))->toBe(['fact' => 'original']);
    ConformanceProofControl::verify('tests/Integration/Outbox/RequiredEffectsContractTest.php::rejects changed canonical facts under an existing event identity without creating replacement work', 'required-effects/v1', ['deliveries' => F::row()->count(), 'payload' => json_decode(app(SpaceTransactions::class)->connection(F::space())->table($space->table('outbox'))->value('payload'), true), 'rejections' => $rejections, 'outcome' => ($rejections['immutable_fact'] ?? null) !== null ? 'rejected' : 'accepted', 'diagnostic' => $rejections['immutable_fact']['message'] ?? '']);

});
