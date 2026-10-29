<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Internal\Services\RepairService;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\ProjectionCode;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Telemetry\Signals;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Outbox\RelayFixture as F;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;

pest()->group('committed-baseline');

beforeEach(fn () => F::boot());

function operatorSpace(): SpaceId
{
    return SpaceId::from('default');
}

function operatorCall(string $action, array $options = []): array
{
    $exit = Artisan::call('chatom:outbox', ['action' => $action, '--json' => true, ...$options]);
    $decoded = json_decode(Artisan::output(), true);

    return ['exit' => $exit, 'json' => is_array($decoded) ? $decoded : null];
}

function operatorOutbox(): Builder
{
    $space = operatorSpace();

    return app(SpaceTransactions::class)->connection($space)->table(DeliveryStorage::table(app(SpaceDefinitions::class), $space, 'outbox'));
}

function operatorSeed(string $name, array $changes = []): DeliveryId
{
    $id = F::stage($name, 'dest-'.$name);

    if ($changes !== []) {
        F::row()->where('delivery_id', $id->value)->update($changes);
    }

    return $id;
}

it('dry-run redrive writes nothing', function (): void {
    $id = operatorSeed('dry', ['status' => 'dead', 'attempts' => 3, 'last_error_code' => 'DELIVERY_HANDLER_EXCEPTION']);
    $before = F::row()->where('delivery_id', $id->value)->first();
    $outbox = operatorOutbox()->count();
    $result = operatorCall('redrive', ['--id' => [$id->value]]);
    $after = F::row()->where('delivery_id', $id->value)->first();

    expect($result['exit'])->toBe(0)
        ->and($result['json']['apply'])->toBeFalse()
        ->and($result['json']['writes'])->toBeFalse()
        ->and($result['json']['rows'][0]['delivery_id'])->toBe($id->value)
        ->and($result['json']['rows'][0]['safe_action'])->toBe('redrive')
        ->and($after->status)->toBe('dead')
        ->and((int) $after->attempts)->toBe(3)
        ->and($after->updated_at)->toBe($before->updated_at)
        ->and($after->payload)->toBe($before->payload)
        ->and(operatorOutbox()->count())->toBe($outbox)
        ->and(operatorOutbox()->where('event', 'internal.delivery.operator')->count())->toBe(0);
    ConformanceProofControl::verify('tests/Integration/Outbox/OutboxOperatorContractTest.php::dry-run redrive writes nothing', 'outbox-operator/v1', ['exit' => $result['exit'], 'apply' => $result['json']['apply'], 'writes' => $result['json']['writes'],
        'reported_delivery_is_requested' => $result['json']['rows'][0]['delivery_id'] === $id->value, 'safe_action' => $result['json']['rows'][0]['safe_action'],
        'status' => $after->status, 'attempts' => (int) $after->attempts, 'updated_at_unchanged' => $after->updated_at === $before->updated_at,
        'payload_unchanged' => $after->payload === $before->payload, 'outbox_rows_added' => operatorOutbox()->count() - $outbox,
        'operator_audit_events' => operatorOutbox()->where('event', 'internal.delivery.operator')->count(),
        'outcome' => $result['json']['writes'] ? 'accepted' : 'rejected', 'diagnostic' => json_encode(['apply' => $result['json']['apply'], 'writes' => $result['json']['writes']], JSON_THROW_ON_ERROR)], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects redrive apply without stable ids and writes nothing', function (): void {
    operatorSeed('noid');
    $outbox = operatorOutbox()->count();
    $deliveries = F::row()->count();
    $exit = Artisan::call('chatom:outbox', ['action' => 'redrive', '--apply' => true, '--json' => true]);

    expect($exit)->toBe(2)
        ->and(F::row()->count())->toBe($deliveries)
        ->and(operatorOutbox()->count())->toBe($outbox);
});

it('preserves missing delivery reports beside eligible rows in json and text', function (bool $apply): void {
    $missing = DeliveryId::from('01932a7e-7b4a-7c3d-8e4f-0123456789ab');
    $id = operatorSeed('mixed-report', ['status' => 'dead']);
    $result = operatorCall('redrive', ['--id' => [$missing->value, $id->value], '--apply' => $apply]);

    expect($result['exit'])->toBe(0)
        ->and($result['json']['writes'])->toBe($apply)
        ->and($result['json']['rows'])->toHaveCount(2)
        ->and($result['json']['rows'][0])->toBe([
            'delivery_id' => $missing->value,
            'outcome' => 'missing',
            'eligible' => false,
            'reason' => 'missing',
            'safe_action' => 'inspect',
        ])
        ->and($result['json']['rows'][1]['delivery_id'])->toBe($id->value)
        ->and($result['json']['rows'][1]['outcome'])->toBe($apply ? 'applied' : 'eligible')
        ->and($result['json']['rows'][1]['attempt'])->toBeInt()
        ->and($result['json']['rows'][1]['handler_version'])->toBeInt()
        ->and($result['json']['rows'][1])->not->toHaveKeys(['destination_key', 'redrive_expired'])
        ->and(F::row()->count())->toBe(1)
        ->and(F::row()->where('delivery_id', $id->value)->value('status'))->toBe($apply ? 'pending' : 'dead')
        ->and(operatorOutbox()->where('event', 'internal.delivery.operator')->count())->toBe($apply ? 1 : 0)
        ->and(Artisan::call('chatom:outbox', ['action' => 'redrive', '--id' => [$missing->value, $id->value]]))->toBe(0)
        ->and(Artisan::output())->toContain($missing->value.' - - inspect -');
})->with([false, true]);

it('refuses redrive apply on a pending row and keeps its id', function (): void {
    $id = operatorSeed('pending-row');
    $before = F::row()->where('delivery_id', $id->value)->first();
    $result = operatorCall('redrive', ['--id' => [$id->value], '--apply' => true, '--actor' => 'ops']);
    $after = F::row()->where('delivery_id', $id->value)->first();

    expect($result['exit'])->toBe(0)
        ->and($result['json']['writes'])->toBeFalse()
        ->and($result['json']['rows'][0]['outcome'])->toBe('refused')
        ->and($result['json']['rows'][0]['delivery_id'])->toBe($id->value)
        ->and($after->status)->toBe('pending')
        ->and($after->delivery_id)->toBe($before->delivery_id)
        ->and(F::row()->where('delivery_id', $id->value)->count())->toBe(1)
        ->and(operatorOutbox()->where('event', 'internal.delivery.operator')->count())->toBe(0);
});

it('redrive apply keeps the same delivery id', function (): void {
    $id = operatorSeed('apply-dead', ['status' => 'dead', 'attempts' => 4, 'last_error_code' => 'DELIVERY_HANDLER_EXCEPTION']);
    $before = F::row()->where('delivery_id', $id->value)->first();
    $result = operatorCall('redrive', ['--id' => [$id->value], '--apply' => true, '--actor' => 'ops', '--reason' => 'OPERATOR_REDRIVE']);
    $after = F::row()->where('delivery_id', $id->value)->first();
    $audit = operatorOutbox()->where('event', 'internal.delivery.operator')->first();

    expect($result['exit'])->toBe(0)
        ->and($result['json']['writes'])->toBeTrue()
        ->and($result['json']['rows'][0]['delivery_id'])->toBe($id->value)
        ->and($result['json']['rows'][0]['outcome'])->toBe('applied')
        ->and($after->delivery_id)->toBe($before->delivery_id)
        ->and($after->payload)->toBe($before->payload)
        ->and($after->destination_key)->toBe($before->destination_key)
        ->and($after->status)->toBe('pending')
        ->and((int) $after->attempts)->toBe(0)
        ->and(F::row()->where('delivery_id', $id->value)->count())->toBe(1)
        ->and($audit)->not->toBeNull()
        ->and($audit->payload)->toContain($id->value)
        ->and($audit->payload)->toContain('AUD-REDRIVE');
    ConformanceProofControl::verify('tests/Integration/Outbox/OutboxOperatorContractTest.php::redrive apply keeps the same delivery id', 'outbox-operator/v1', ['exit' => $result['exit'], 'writes' => $result['json']['writes'],
        'reported_delivery_is_requested' => $result['json']['rows'][0]['delivery_id'] === $id->value, 'row_outcome' => $result['json']['rows'][0]['outcome'],
        'delivery_id_unchanged' => $after->delivery_id === $before->delivery_id, 'payload_unchanged' => $after->payload === $before->payload,
        'destination_unchanged' => $after->destination_key === $before->destination_key, 'status' => $after->status, 'attempts' => (int) $after->attempts,
        'rows_for_delivery' => F::row()->where('delivery_id', $id->value)->count(), 'audit_present' => $audit !== null,
        'audit_names_delivery' => str_contains($audit->payload, $id->value), 'audit_code_present' => str_contains($audit->payload, 'AUD-REDRIVE'),
        'outcome' => $result['json']['rows'][0]['outcome'] === 'applied' ? 'accepted' : 'rejected', 'diagnostic' => (string) $result['json']['rows'][0]['outcome']], $this->dataName() === '' ? null : $this->dataName());
});

it('honours redrive filters and limit in dry-run and apply', function (array $filters, int $expected, bool $apply): void {
    $other = app(SpaceTransactions::class)->run(operatorSpace(), fn () => app(DeliveryWriter::class)->stage(
        operatorSpace(), DeliverySource::event('filtered-other'), 'core.broadcast', 'dest-other', F::payload(),
    ));
    F::row()->where('delivery_id', $other->value)->update(['status' => 'dead']);
    $first = operatorSeed('filtered-first', ['status' => 'dead']);
    $second = operatorSeed('filtered-second', ['status' => 'dead']);
    $ids = [$other->value, $first->value, $second->value];
    $result = operatorCall('redrive', ['--id' => $ids, '--apply' => $apply, ...$filters]);
    $selected = array_column($result['json']['rows'], 'delivery_id');

    expect($result['exit'])->toBe(0)
        ->and($selected)->toHaveCount($expected)
        ->and($result['json']['writes'])->toBe($apply && $expected > 0)
        ->and(operatorOutbox()->where('event', 'internal.delivery.operator')->count())->toBe($apply ? $expected : 0);

    foreach ($ids as $id) {
        expect(F::row()->where('delivery_id', $id)->value('status'))
            ->toBe($apply && in_array($id, $selected, true) ? 'pending' : 'dead');
    }
})->with([
    'consumer' => [['--consumer' => 'test.relay.send'], 2],
    'status' => [['--status' => 'pending'], 0],
    'limit' => [['--limit' => 1], 1],
    'combined' => [['--consumer' => 'test.relay.send', '--status' => 'dead', '--limit' => 1], 1],
])->with([false, true]);

it('refuses a stale compatibility fingerprint until the captured scope is restored', function (): void {
    $id = operatorSeed('stale-compatibility', ['status' => 'dead']);
    $original = F::row()->where('delivery_id', $id->value)->value('scope');
    $scope = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    $scope['compatibility_fingerprint'] = str_repeat('0', 64);
    F::row()->where('delivery_id', $id->value)->update(['scope' => json_encode($scope, JSON_THROW_ON_ERROR)]);
    $doctorExit = Artisan::call('chatom:doctor', ['--json' => true, '--space' => 'default']);
    $doctor = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $status = operatorCall('status', ['--id' => [$id->value]]);
    $redrive = operatorCall('redrive', ['--id' => [$id->value], '--apply' => true]);

    expect($doctorExit)->toBe(0)
        ->and(array_column($doctor['findings'], 'code'))->toContain('DELIVERY_SCOPE_STALE')
        ->and($doctor['slices']['DOC-RELAY']['stale_scope'])->toBe(1)
        ->and($status['json']['rows'][0]['scope_stale'])->toBeTrue()
        ->and($status['json']['rows'][0]['safe_action'])->toBe('restore_scope')
        ->and($redrive['json']['writes'])->toBeFalse()
        ->and($redrive['json']['rows'][0]['reason'])->toBe('scope_stale')
        ->and(F::row()->where('delivery_id', $id->value)->value('status'))->toBe('dead')
        ->and(operatorOutbox()->where('event', 'internal.delivery.operator')->count())->toBe(0);

    F::row()->where('delivery_id', $id->value)->update(['scope' => $original]);
    expect(operatorCall('redrive', ['--id' => [$id->value], '--apply' => true])['json']['writes'])->toBeTrue();
    app(DeliveryRelay::class)->processSpace(operatorSpace(), 1);
    expect(F::row()->where('delivery_id', $id->value)->value('status'))->toBe('succeeded');
});

it('gives every delivery state one safe action', function (): void {
    $connection = app(SpaceTransactions::class)->connection(operatorSpace());
    $pending = operatorSeed('state-pending');
    $leased = operatorSeed('state-leased', [
        'status' => 'leased',
        'lease_token' => '01932a7e-7b4a-7c3d-8e4f-012345678901',
        'leased_until' => DeliveryClock::offset($connection, 120),
    ]);
    $expired = operatorSeed('state-expired', [
        'status' => 'leased',
        'lease_token' => '01932a7e-7b4a-7c3d-8e4f-012345678902',
        'leased_until' => DeliveryClock::offset($connection, -5),
    ]);
    $succeeded = operatorSeed('state-succeeded', ['status' => 'succeeded']);
    $cancelled = operatorSeed('state-cancelled', ['status' => 'cancelled']);
    $dead = operatorSeed('state-dead', ['status' => 'dead', 'attempts' => 2]);
    $old = operatorSeed('state-old', [
        'status' => 'dead',
        'attempts' => 2,
        'created_at' => DeliveryClock::offset($connection, -31 * 86400),
    ]);
    $result = operatorCall('status', ['--limit' => 50]);
    $actions = [];

    foreach ($result['json']['rows'] as $row) {
        $actions[$row['delivery_id']] = $row['safe_action'];
    }

    expect($result['exit'])->toBe(0)
        ->and($result['json']['writes'])->toBeFalse()
        ->and($actions[$pending->value])->toBe('wait')
        ->and($actions[$leased->value])->toBe('wait_lease')
        ->and($actions[$expired->value])->toBe('recover_lease')
        ->and($actions[$succeeded->value])->toBe('none')
        ->and($actions[$cancelled->value])->toBe('none')
        ->and($actions[$dead->value])->toBe('redrive')
        ->and($actions[$old->value])->toBe('redrive_expired');
});

it('omits payload secrets and lease tokens from status output', function (): void {
    $leaseToken = '01932a7e-7b4a-7c3d-8e4f-012345678903';
    $id = operatorSeed('secret-row', [
        'payload' => json_encode(['secret' => 'payload-secret-do-not-print'], JSON_THROW_ON_ERROR),
        'destination_key' => 'super-secret-destination',
        'lease_token' => $leaseToken,
        'status' => 'leased',
        'leased_until' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(operatorSpace()), 60),
    ]);
    $result = operatorCall('status', ['--id' => [$id->value]]);
    $encoded = json_encode($result['json'], JSON_THROW_ON_ERROR);

    expect($result['exit'])->toBe(0)
        ->and($encoded)->not->toContain('payload-secret-do-not-print')
        ->and($encoded)->not->toContain('super-secret-destination')
        ->and($encoded)->not->toContain($leaseToken)
        ->and($result['json']['rows'][0]['destination_hash'])->toBe(hash('sha256', 'super-secret-destination'));
});

it('doctor reports compiled handlers lag dead leases missing handler and stale scope', function (): void {
    operatorSeed('doctor-dead', ['status' => 'dead', 'attempts' => 2, 'last_error_code' => 'DELIVERY_HANDLER_EXCEPTION']);
    operatorSeed('doctor-lease', [
        'status' => 'leased',
        'lease_token' => '01932a7e-7b4a-7c3d-8e4f-012345678904',
        'leased_until' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(operatorSpace()), -5),
    ]);
    operatorSeed('doctor-missing', ['handler_version' => 99]);
    $stale = operatorSeed('doctor-stale');
    $scope = json_decode((string) F::row()->where('delivery_id', $stale->value)->value('scope'), true, flags: JSON_THROW_ON_ERROR);
    $scope['tenant_fingerprint'] = 'stale-fingerprint';
    F::row()->where('delivery_id', $stale->value)->update(['scope' => json_encode($scope, JSON_THROW_ON_ERROR)]);
    $exit = Artisan::call('chatom:doctor', ['--json' => true, '--space' => 'default']);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $codes = array_column($report['findings'], 'code');
    $slice = $report['slices']['DOC-RELAY'];
    $handler = array_values(array_filter($slice['compiled']['handlers'], static fn (array $row): bool => $row['consumer'] === 'test.relay.send'));
    $remediation = [];

    foreach ($report['findings'] as $finding) {
        $remediation[$finding['code']] = $finding['remediation'];
    }

    expect($exit)->toBe(0)
        ->and($codes)->toContain('DELIVERY_PAYLOAD_VERSION_UNSUPPORTED')
        ->and($codes)->toContain('DOC-RELAY-LEASE')
        ->and($codes)->toContain('DOC-RELAY-DEAD')
        ->and($codes)->toContain('DELIVERY_SCOPE_STALE')
        ->and($slice['pending'])->toBeGreaterThan(0)
        ->and($slice['dead'])->toBeGreaterThan(0)
        ->and($slice['expired_leases'])->toBeGreaterThan(0)
        ->and($slice['stale_scope'])->toBeGreaterThan(0)
        ->and($slice['oldest_required_age_seconds'])->toBeGreaterThanOrEqual(0)
        ->and($handler)->toHaveCount(1)
        ->and($handler[0]['version'])->toBe(1)
        ->and($remediation['DELIVERY_PAYLOAD_VERSION_UNSUPPORTED'])->toContain('redrive the same dead row')
        ->and($remediation['DELIVERY_SCOPE_STALE'])->toContain('same delivery id')
        ->and($remediation['DOC-RELAY-DEAD'])->toContain('--apply');
});

it('prints compiled pipeline owners as json and keeps the text path', function (): void {
    expect(Artisan::call('chatom:pipelines', ['operation' => 'message.send', '--json' => true]))->toBe(0);
    $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($json['operations'][0]['operation'])->toBe('message.send')
        ->and($json['operations'][0]['owner'])->toBe('core')
        ->and($json['operations'][0]['stages'][0])->toHaveKeys(['phase', 'id', 'handler']);
    expect(Artisan::call('chatom:pipelines', ['operation' => 'message.send']))->toBe(0)
        ->and(Artisan::output())->toContain('message.send')
        ->and(Artisan::output())->not->toContain('"operations"');
});

it('records an inspect signal for a write-free repair scan', function (): void {
    $recorder = new RecordingSignalRecorder;
    app()->instance(SignalRecorder::class, $recorder);
    app()->forgetInstance(Signals::class);
    app()->forgetInstance(RepairService::class);
    $before = operatorOutbox()->count();
    app(RepairService::class)->scan(new RepairScope(
        spaceId: 'default',
        projection: ProjectionCode::ThreadRoot,
        ids: [],
        actor: ActorRef::of('operator', 'ops'),
    ), 5, null);
    $operation = array_values(array_filter(
        $recorder->events(),
        static fn (array $event): bool => ($event['signal'] ?? '') === SignalName::Operation->value,
    ));

    expect($operation)->not->toBeEmpty()
        ->and($operation[0]['labels']['phase'])->toBe('inspect')
        ->and($operation[0]['labels'])->not->toHaveKey('user')
        ->and(operatorOutbox()->count())->toBe($before);
});

it('records a bounded delivery signal when the relay settles a row', function (): void {
    $recorder = new RecordingSignalRecorder;
    app()->instance(SignalRecorder::class, $recorder);
    app()->forgetInstance(Signals::class);
    app()->forgetInstance(DeliveryRelay::class);
    $id = F::stage('relay-signal', 'endpoint-signal');
    F::due();
    app(DeliveryRelay::class)->processSpace(operatorSpace(), 1);
    $delivery = array_values(array_filter(
        $recorder->events(),
        static fn (array $event): bool => ($event['type'] ?? '') === 'count' && ($event['signal'] ?? '') === SignalName::DeliveryState->value,
    ));
    $encoded = json_encode($delivery, JSON_THROW_ON_ERROR);

    expect(F::row()->where('delivery_id', $id->value)->value('status'))->toBe('succeeded')
        ->and($delivery)->not->toBeEmpty()
        ->and($delivery[0]['labels']['consumer'])->toBe('test.relay.send')
        ->and($delivery[0]['labels']['status'])->toBe('succeeded')
        ->and($encoded)->not->toContain('endpoint-signal')
        ->and($encoded)->not->toContain($id->value);
});
