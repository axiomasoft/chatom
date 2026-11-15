<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryProgress;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\DeliveryTimeout;
use Chatom\Outbox\Internal\RelayDoctor;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Outbox\RelayFixture as F;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('resumes each bounded work budget at its next owner under sustained backlog', function (string $backlog): void {
    $original = app(SpaceRegistry::class);
    $registry = new SpaceRegistry(['default' => $original->default()]);
    app()->instance(SpaceRegistry::class, $registry);
    $owners = [$registry->default()];
    $transactions = app(SpaceTransactions::class);

    try {
        for ($i = 1; $i < 4; $i++) {
            $registry = spaceRegistryFixture($registry, (new Space)->id('relay-'.$i)->tablePrefix('relay_'.$i)
                ->tables(['webhook_endpoints' => $original->default()->table('webhook_endpoints')]));
            $owner = $registry->get('relay-'.$i);
            $owners[] = $owner;
            foreach (['outbox', 'outbox_deliveries'] as $entity) {
                (new SchemaFixtures)->table($owner, $entity);
            }
        }
        foreach ($owners as $index => $owner) {
            for ($row = 0; $row < 3; $row++) {
                if ($backlog !== 'deliveries') {
                    app(OutboxWriter::class)->stage($owner, 'test.relay.fair', 'fair-'.$row, []);
                }

                if ($backlog !== 'events') {
                    F::stage('fair-'.$row, space: $owner->spaceId());
                }
            }
            $transactions->connection($owner->spaceId())->table($owner->table('outbox'))->update([
                'status' => 'open',
                'available_at' => DeliveryClock::offset($transactions->connection($owner->spaceId()), $backlog === 'asymmetric' && $index === 0 ? 3600 : -1),
            ]);
        }

        for ($tick = 1; $tick <= 2; $tick++) {
            $this->artisan('chatom:relay', ['--central' => true, '--limit' => 2])->assertSuccessful();
            $eventCounts = $deliveryCounts = [];
            foreach ($owners as $owner) {
                $eventCounts[] = $transactions->connection($owner->spaceId())->table($owner->table('outbox'))->where('status', 'settled')->count();
                $deliveryCounts[] = F::row($owner->spaceId())->where('status', 'succeeded')->count();
                [, $facts] = app(RelayDoctor::class)->slice($owner);
                expect($facts['polling_qualified'])->toBeTrue();
            }
            $window = $tick === 1 ? [1, 1, 0, 0] : [1, 1, 1, 1];
            expect($eventCounts)->toBe($backlog === 'deliveries' ? [0, 0, 0, 0] : ($backlog === 'asymmetric' && $tick === 1 ? [0, 1, 1, 0] : $window))
                ->and($deliveryCounts)->toBe($backlog === 'events' ? [0, 0, 0, 0] : $window);

            if ($backlog === 'asymmetric' && $tick === 1) {
                $owner = $owners[0];
                $transactions->connection($owner->spaceId())->table($owner->table('outbox'))->update(['available_at' => DeliveryClock::now($transactions->connection($owner->spaceId()))]);
            }
        }
    } finally {
        foreach (array_slice($owners, 1) as $owner) {
            foreach (['outbox_deliveries', 'outbox'] as $entity) {
                $transactions->connection($owner->spaceId())->getSchemaBuilder()->dropIfExists($owner->table($entity));
            }
        }
        app()->instance(SpaceRegistry::class, $original);
    }
})->with(['events', 'deliveries', 'both', 'asymmetric']);

it('preserves untouched deliveries when worker timeout functions are unavailable', function (): void {
    $snapshot = getenv('CHATOM_TEST_TIMEOUT_ROW');

    if (is_string($snapshot) && $snapshot !== '') {
        $row = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        F::row()->insert($row);
        for ($i = 0; $i < 4; $i++) {
            expect(fn () => app(DeliveryRelay::class)->processSpace(F::space(), 1))
                ->toThrow(RuntimeException::class, 'DELIVERY_WORKER_TIMEOUT_UNAVAILABLE');
            expect((array) F::row()->first())->toBe($row)->and(F::$sent)->toBe([]);
        }
        file_put_contents(getenv('CHATOM_TEST_TIMEOUT_RESULT'), json_encode((array) F::row()->first(), JSON_THROW_ON_ERROR));

        return;
    }

    $id = F::stage();
    $row = (array) F::row()->first();
    $result = tempnam(sys_get_temp_dir(), 'chatom-timeout-');
    $functions = ['pcntl_alarm', 'pcntl_async_signals', 'pcntl_signal', 'pcntl_signal_get_handler'];

    try {
        foreach ($functions as $disabled) {
            // PHPUnit itself needs pcntl_signal when pcntl_alarm is present; probe partial support directly.
            $probe = new Process([PHP_BINARY, '-d', 'disable_functions='.$disabled, '-r', <<<'PHP'
require getcwd().'/vendor/autoload.php';
try {
    \Chatom\Outbox\Internal\DeliveryTimeout::run(1, fn () => \Chatom\Outbox\Data\DeliveryResult::succeeded());
} catch (\RuntimeException $error) {
    echo $error->getMessage();
}
PHP,
            ], dirname(__DIR__, 3));
            $probe->setTimeout(10);
            $probe->run();
            expect($probe->getExitCode())->toBe(0, $probe->getErrorOutput())
                ->and($probe->getOutput())->toBe('DELIVERY_WORKER_TIMEOUT_UNAVAILABLE');
        }
        // Transfer the identical durable row through an isolated SQLite :memory: worker.
        $worker = new Process([PHP_BINARY, 'scripts/with-clean-testbench.php', '-d', 'disable_functions='.implode(',', $functions),
            'vendor/bin/pest', 'tests/Integration/Outbox/DeliveryLeaseRecoveryTest.php',
            '--filter', 'preserves untouched deliveries', '--do-not-record-test-run-history', '--colors=never',
        ], dirname(__DIR__, 3), [
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
            'AUTH_MODEL' => User::class, 'CHATOM_USER_MODEL' => User::class,
            'CHATOM_TEST_TIMEOUT_ROW' => json_encode($row, JSON_THROW_ON_ERROR), 'CHATOM_TEST_TIMEOUT_RESULT' => $result,
        ]);
        $worker->setTimeout(60);
        $worker->run();
        expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput().$worker->getOutput());
        $resumed = json_decode(file_get_contents($result), true, flags: JSON_THROW_ON_ERROR);
        expect($resumed)->toBe($row);
        // A capable worker resumes that row without a redrive or a replacement identity.
        F::row()->where('delivery_id', $id->value)->update($resumed);
        expect(app(DeliveryRelay::class)->processSpace(F::space(), 1))->toBe(1)
            ->and(F::row()->value('status'))->toBe('succeeded')->and(F::row()->value('attempts'))->toBe(1)
            ->and(F::$sent[0]->deliveryId)->toEqual($id);
    } finally {
        unlink($result);
    }
});

it('retains bounded handler execution and restores worker signal settings', function (): void {
    $handler = pcntl_signal_get_handler(SIGALRM);
    $async = pcntl_async_signals();
    expect(fn () => DeliveryTimeout::run(1, static function (): DeliveryResult {
        usleep(1_500_000);

        return DeliveryResult::succeeded();
    }))->toThrow(RuntimeException::class, 'DELIVERY_HANDLER_TIMEOUT');
    expect(pcntl_signal_get_handler(SIGALRM))->toBe($handler)->and(pcntl_async_signals())->toBe($async);
});

it('recovers a committed lost wake and repeats an unacknowledged send with the same stable key', function (): void {
    $id = F::stage(); // No wakeup is invoked.
    $leases = app(DeliveryLeases::class);
    $first = $leases->claim(F::space())[0]; // Crash before send is still a leased durable row.
    F::expire();
    expect($leases->recover(F::space()))->toBe(1);
    $second = $leases->claim(F::space())[0];
    // Simulate provider acceptance followed by process death before acknowledgement.
    $sink = [$second->record->idempotencyKey];
    F::expire();
    $leases->recover(F::space());
    $third = $leases->claim(F::space())[0];
    $sink[] = $third->record->idempotencyKey;
    expect($sink[0])->toBe($sink[1])->and($third->record->deliveryId)->toEqual($id)
        ->and($first->token)->not->toBe($third->token);
    $staleSettled = $leases->settle($first, DeliveryResult::succeeded());
    expect($staleSettled)->toBeFalse();
    expect(app(DeliveryRelay::class)->dispatch($third))->toBeTrue()
        ->and(F::row()->value('status'))->toBe('succeeded');
    ConformanceProofControl::verify('tests/Integration/Outbox/DeliveryLeaseRecoveryTest.php::recovers a committed lost wake and repeats an unacknowledged send with the same stable key', 'delivery-leases/v1', ['same_key' => $sink[0] === $sink[1], 'same_identity' => $third->record->deliveryId->value === $id->value, 'new_token' => $first->token !== $third->token, 'stale_settled' => $staleSettled, 'status' => F::row()->value('status'), 'outcome' => $staleSettled ? 'accepted' : 'rejected', 'diagnostic' => json_encode(['stale_settled' => $staleSettled], JSON_THROW_ON_ERROR)]);

});

it('fences every stale lease transition including retry dead cancel continuation renewal and success', function (): void {
    F::stage();
    $leases = app(DeliveryLeases::class);
    $old = $leases->claim(F::space())[0];
    F::expire();
    $leases->recover(F::space());
    $new = $leases->claim(F::space())[0];
    $before = (array) F::row()->first();
    $clock = DeliveryClock::read(app(SpaceTransactions::class)->connection(F::space()));
    $settled = [];
    foreach ([DeliveryResult::succeeded(), DeliveryResult::retry($clock, 'RETRY'), DeliveryResult::permanentFailure('DEAD'),
        DeliveryResult::cancelled('CANCEL'), DeliveryResult::continued($clock)] as $result) {
        $settled[] = $leases->settle($old, $result);
        expect($settled[array_key_last($settled)])->toBeFalse();
    }
    $renewed = $leases->renew($old, 60);
    $unchanged = (array) F::row()->first() === $before;
    expect($renewed)->toBeFalse()
        ->and((array) F::row()->first())->toBe($before)
        ->and($leases->settle($new, DeliveryResult::succeeded()))->toBeTrue();
    ConformanceProofControl::verify('tests/Integration/Outbox/DeliveryLeaseRecoveryTest.php::fences every stale lease transition including retry dead cancel continuation renewal and success', 'delivery-leases/v1', ['stale_settled' => $settled, 'stale_renewed' => $renewed, 'unchanged' => $unchanged, 'current_status' => F::row()->value('status'), 'outcome' => ! in_array(true, $settled, true) && ! $renewed ? 'rejected' : 'accepted', 'diagnostic' => json_encode(['stale_settled' => $settled, 'stale_renewed' => $renewed], JSON_THROW_ON_ERROR)]);

});

it('bounds poison retries by DB clock and redrives the same immutable identity with an audit', function (): void {
    $id = F::stage();
    $immutable = (array) F::row()->first(['delivery_id', 'payload', 'scope', 'content_hash', 'handler_version', 'created_at']);
    F::$handler = function (): never {
        throw new RuntimeException('secret=canary private body');
    };
    for ($i = 0; $i < 3; $i++) {
        $claim = app(DeliveryLeases::class)->claim(F::space())[0];
        app(DeliveryRelay::class)->dispatch($claim);

        if ($i < 2) {
            expect(F::row()->value('status'))->toBe('pending')->and(app(DeliveryLeases::class)->claim(F::space()))->toBe([]);
            F::due();
        }
    }
    $poison = (array) F::row()->first(['status', 'last_error_code', 'last_error_summary', 'attempts']);
    expect(F::row()->value('status'))->toBe('dead')->and(F::row()->value('last_error_summary'))->toBeNull();
    expect(app(DeliveryOperator::class)->redrive(F::space(), $id, 1, ActorRef::of('operator', 'ops'), 'FIXED'))->toBeTrue();
    expect((array) F::row()->first(array_keys($immutable)))->toBe($immutable)->and(F::row()->value('attempts'))->toBe(0);
    $audit = app(SpaceTransactions::class)->connection(F::space())->table('chatom_outbox')->where('event', 'internal.delivery.operator')->first();
    expect(json_decode($audit->payload, true)['delivery_id'])->toBe($id->value);
    F::$handler = null;
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    expect(F::row()->value('status'))->toBe('succeeded')->and(F::$sent[0]->idempotencyKey)->toBe('chatom.delivery:'.$id->value);
    ConformanceProofControl::verify('tests/Integration/Outbox/DeliveryLeaseRecoveryTest.php::bounds poison retries by DB clock and redrives the same immutable identity with an audit', 'delivery-leases/v1', ['poison' => $poison, 'immutable' => (array) F::row()->first(array_keys($immutable)) === $immutable, 'audit_matches' => json_decode($audit->payload, true)['delivery_id'] === $id->value, 'stable_key' => F::$sent[0]->idempotencyKey === 'chatom.delivery:'.$id->value, 'status' => F::row()->value('status'), 'outcome' => $poison['status'] === 'dead' ? 'rejected' : 'accepted', 'diagnostic' => $poison['last_error_code'] ?? $poison['status']]);

});

it('uses database time despite a skewed application clock and refuses redrive outside its horizon', function (): void {
    F::stage();
    Carbon::setTestNow('2099-01-01');

    try {
        $claim = app(DeliveryLeases::class)->claim(F::space())[0];
        expect($claim->record->attempt)->toBe(1)->and(app(DeliveryLeases::class)->recover(F::space()))->toBe(0);
        app(DeliveryLeases::class)->settle($claim, DeliveryResult::permanentFailure('POISON'));
        F::row()->update(['created_at' => '2000-01-01 00:00:00']);
        expect(fn () => app(DeliveryOperator::class)->redrive(F::space(), $claim->record->deliveryId, 1, ActorRef::of('operator', 'ops'), 'FIXED'))
            ->toThrow(LogicException::class, 'DELIVERY_REDRIVE_EXPIRED');
        expect(F::row()->value('status'))->toBe('dead');
    } finally {
        Carbon::setTestNow();
    }
});

it('renews only a live uncancelled token within the captured runtime budget', function (): void {
    F::stage();
    $leases = app(DeliveryLeases::class);
    $claim = $leases->claim(F::space())[0];
    $connection = app(SpaceTransactions::class)->connection(F::space());
    F::row()->update(['leased_until' => DeliveryClock::offset($connection, 10)]);
    expect($leases->renew($claim, 60))->toBeTrue()
        ->and(fn () => $leases->renew($claim, 121))->toThrow(LogicException::class, 'DELIVERY_RENEWAL_BUDGET_EXCEEDED');
    F::expire();
    expect($leases->renew($claim, 60))->toBeFalse();
});

it('refuses transport inside an application transaction including an unmanaged PDO transaction', function (): void {
    F::stage();
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $db = app(SpaceTransactions::class)->connection(F::space());
    $db->getPdo()->beginTransaction();

    try {
        expect(fn () => app(DeliveryRelay::class)->dispatch($claim))->toThrow(LogicException::class, 'DELIVERY_SEND_INSIDE_TRANSACTION');
        expect(F::$sent)->toBe([]);
    } finally {
        $db->getPdo()->rollBack();
    }
});

it('skips a locked oldest server row and resumes it after release while SQLite enforces a serial claim', function (): void {
    $first = F::stage('oldest');
    $second = F::stage('next');
    $db = app(SpaceTransactions::class)->connection(F::space());
    $leases = app(DeliveryLeases::class);

    if ($db->getDriverName() === 'sqlite') {
        $db->beginTransaction();

        try {
            expect(fn () => $leases->claim(F::space()))->toThrow(LogicException::class, 'DELIVERY_CLAIM_REQUIRES_COMMITTED_CONTEXT');
        } finally {
            $db->rollBack();
        }
        expect($leases->claim(F::space(), 2))->toHaveCount(2);

        return;
    }
    config(['database.connections.relay_locker' => $db->getConfig()]);
    $locker = app('db')->connection('relay_locker');
    $locker->beginTransaction();

    try {
        $table = DeliveryStorage::table(app(SpaceDefinitions::class), F::space());
        $locker->table($table)->where('delivery_id', $first->value)->lockForUpdate()->first();
        $claim = $leases->claim(F::space())[0];
        expect($claim->record->deliveryId)->toEqual($second)
            ->and(F::row()->where('delivery_id', $first->value)->value('status'))->toBe('pending');
    } finally {
        $locker->rollBack();
        app('db')->purge('relay_locker');
    }
    expect($leases->claim(F::space())[0]->record->deliveryId)->toEqual($first);
});

it('rolls back children and checkpoint together and rejects stale checkpoint writers', function (): void {
    $id = F::stage();
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    F::row()->update(['consumer_key' => 'core.push.fanout']);
    $transactions = app(SpaceTransactions::class);
    expect(fn () => $transactions->run(F::space(), function () use ($id, $claim): void {
        F::stage('source', 'child-1');
        expect(app(DeliveryProgress::class)->store(F::space(), $id, $claim->token, ['last_member_id' => F::cursor(100)]))->toBeTrue();

        throw new RuntimeException('crash before page commit');
    }))->toThrow(RuntimeException::class, 'crash before page commit');
    expect(F::row()->count())->toBe(1)->and(F::row()->value('progress'))->toBeNull();
    $transactions->run(F::space(), function () use ($id, $claim): void {
        F::stage('source', 'child-1');
        expect(app(DeliveryProgress::class)->store(F::space(), $id, $claim->token, ['last_member_id' => F::cursor(100)]))->toBeTrue();
    });
    F::expire();
    expect($transactions->run(F::space(), fn () => app(DeliveryProgress::class)->store(F::space(), $id, $claim->token, ['last_member_id' => F::cursor(101)])))->toBeFalse();
    app(DeliveryLeases::class)->recover(F::space());
    expect(F::row()->count())->toBe(2)
        ->and(json_decode(F::row()->where('delivery_id', $id->value)->value('progress'), true))->toBe(['last_member_id' => F::cursor(100)])
        ->and(F::row()->where('delivery_id', $id->value)->value('attempts'))->toBe(0);
});

it('honours continued availability after checkpoint advancement using the owning database UTC clock', function (int $delay): void {
    $id = F::stage();
    $leases = app(DeliveryLeases::class);
    $original = $leases->claim(F::space())[0];
    // Seed the reserved internal checkpoint protocol directly; no page handler is registered for it here.
    F::row()->update(['consumer_key' => 'core.push.fanout']);
    $record = $original->record;
    $record = new DeliveryRecord($record->deliveryId, $record->source, $record->sourceEventId, $record->space,
        'core.push.fanout', $record->destinationKey, $record->version, $record->attempt, $record->payload, $record->scope);
    $claim = new DeliveryClaim($record, $original->token, $original->definition, $original->tenant, $original->renewalDeadline);
    $progress = ['last_member_id' => F::cursor(100)];
    $transactions = app(SpaceTransactions::class);
    $transactions->run(F::space(), function () use ($id, $claim, $progress): void {
        expect(app(DeliveryProgress::class)->store(F::space(), $id, $claim->token, $progress))->toBeTrue();
    });
    $connection = $transactions->connection(F::space());
    $before = DeliveryClock::read($connection);
    $requested = $before->modify(($delay > 0 ? '+' : '').$delay.' seconds')
        ->setTimezone(new DateTimeZone('Asia/Kolkata'))->modify('+654321 microseconds');
    Carbon::setTestNow('2099-01-01');

    try {
        expect($leases->settle($claim, DeliveryResult::continued($requested)))->toBeTrue()
            ->and(F::row()->value('status'))->toBe('pending')->and(F::row()->value('attempts'))->toBe(0)
            ->and(F::row()->value('lease_token'))->toBeNull()->and(F::row()->value('leased_until'))->toBeNull()
            ->and(F::row()->value('last_error_code'))->toBeNull()
            ->and(json_decode(F::row()->value('progress'), true))->toBe($progress);
        $available = F::row()->value('available_at');

        if ($delay > 0) {
            expect($available)->toBe($before->modify('+300 seconds')->format('Y-m-d H:i:s'));
        } else {
            expect($available)->toBeGreaterThanOrEqual($before->format('Y-m-d H:i:s'))
                ->toBeLessThanOrEqual(DeliveryClock::read($connection)->format('Y-m-d H:i:s'));
        }
        $settled = (array) F::row()->first();
        expect($leases->settle($claim, DeliveryResult::continued($before)))->toBeFalse()
            ->and((array) F::row()->first())->toBe($settled);
        // Restore the registered fixture consumer so claim eligibility is real, not an unsupported-key exclusion.
        F::row()->update(['consumer_key' => $original->record->key]);

        if ($delay > 0) {
            expect($leases->claim(F::space()))->toBe([])
                ->and(F::row()->value('attempts'))->toBe(0)->and(F::row()->value('available_at'))->toBe($available);
            F::due();
        }
        $next = $leases->claim(F::space());
        expect($next)->toHaveCount(1)->and($next[0]->record->deliveryId)->toEqual($id)
            ->and($next[0]->record->progress)->toBe($progress)->and($next[0]->record->attempt)->toBe(1)
            ->and($next[0]->token)->not->toBe($claim->token)
            ->and($leases->settle($claim, DeliveryResult::succeeded()))->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
})->with(['future (+300 seconds)' => [300], 'past (-300 seconds)' => [-300]]);

it('continues more pages than maxAttempts only after strict atomic checkpoint advancement', function (): void {
    F::$maxAttempts = 12;
    F::reload();
    F::stage();
    $leases = app(DeliveryLeases::class);
    $claim = $leases->claim(F::space())[0];
    // Seed the reserved internal checkpoint protocol, not a plugin key; the page handler is not under test.
    F::row()->update(['consumer_key' => 'core.push.fanout']);
    $record = $claim->record;
    $record = new DeliveryRecord($record->deliveryId, $record->source, $record->sourceEventId, $record->space,
        'core.push.fanout', $record->destinationKey, $record->version, $record->attempt, $record->payload, $record->scope);
    $claim = new DeliveryClaim($record, $claim->token, $claim->definition, $claim->tenant, $claim->renewalDeadline);
    $clock = DeliveryClock::read(app(SpaceTransactions::class)->connection(F::space()));
    for ($i = 1; $i <= 14; $i++) {
        // Raw pages may stage zero children; their advancing cursor still commits and yields.
        app(SpaceTransactions::class)->run(F::space(), function () use ($claim, $i): void {
            expect(app(DeliveryProgress::class)->store(F::space(), $claim->record->deliveryId, $claim->token, ['last_member_id' => F::cursor($i)]))->toBeTrue();
            expect(app(DeliveryProgress::class)->store(F::space(), $claim->record->deliveryId, $claim->token, ['last_member_id' => F::cursor($i)]))->toBeFalse();
        });
        expect($leases->settle($claim, DeliveryResult::continued($clock)))->toBeTrue()
            ->and(F::row()->value('status'))->toBe('pending')->and(F::row()->value('attempts'))->toBe(0);
        // Simulate the next internal fanout claim with its captured previous checkpoint.
        $previous = json_decode(F::row()->value('progress'), true);
        $token = (string) Str::uuid7();
        F::row()->update(['status' => 'leased', 'attempts' => 1, 'lease_token' => $token, 'leased_until' => '2099-01-01 00:00:00']);
        $record = new DeliveryRecord($record->deliveryId, $record->source, $record->sourceEventId, $record->space,
            $record->key, $record->destinationKey, $record->version, 1, $record->payload, $record->scope, $previous);
        $claim = new DeliveryClaim($record, $token, $claim->definition, $claim->tenant, $claim->renewalDeadline);
    }
    expect($leases->settle($claim, DeliveryResult::continued($clock)))->toBeTrue()
        ->and(F::row()->value('last_error_code'))->toBe('DELIVERY_CONTINUATION_WITHOUT_PROGRESS')
        ->and(F::row()->value('attempts'))->toBe(1);
});
