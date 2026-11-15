<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Exceptions\ReceiptIsolationException;
use Chatom\Operations\Internal\Contracts\CommittedReceiptReader;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Chatom\Schema\Internal\Services\SchemaNames;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

// These cases create probe tables and must observe real top-level commits.
// MySQL DDL commits implicitly, so an enclosing RefreshDatabase transaction would lose its savepoints.
uses(DatabaseMigrations::class);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
    Schema::dropIfExists('receipt_probe_side');
});

function receiptSpace(): Space
{
    return app(SpaceRegistry::class)->get('default');
}

function receiptIntent(string $key = 'client-1', string $body = 'same', int $version = 1): ReceiptIntent
{
    $fingerprint = $version === 1
        ? OperationFingerprint::version1(['body' => $body, 'target' => 'channel:1'])
        : OperationFingerprint::fromDigest($version, hash('sha256', 'version-'.$version.'-'.$body));

    return new ReceiptIntent(
        actor: ActorRef::of('user', 'actor-1'),
        operation: 'message.send',
        targetKey: 'channel:1',
        clientKey: $key,
        fingerprint: $fingerprint,
    );
}

function receiptStore(): IdempotencyReceiptStore
{
    return app(IdempotencyReceiptStore::class);
}

/**
 * @param  Closure(IdempotencyReceipt):ReceiptCompletion  $work
 */
function receiptRun(ReceiptIntent $intent, Closure $work, ?Space $space = null): ReceiptResult
{
    return receiptStore()->execute($space ?? receiptSpace(), $intent, $work);
}

it('reads only a matching committed receipt inside a transaction without changing receipts', function (): void {
    $reader = receiptStore();
    expect($reader)->toBeInstanceOf(CommittedReceiptReader::class);
    assert($reader instanceof CommittedReceiptReader);

    $created = receiptIntent('read-created');
    $unchanged = receiptIntent('read-unchanged');
    receiptRun($created, fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'm-1'));
    receiptRun($unchanged, fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Unchanged, resourceType: 'message', resourceId: 'm-2'));
    $before = DB::table(receiptSpace()->table('receipts'))->orderBy('client_key')->get()->toArray();

    expect(fn () => $reader->readCommitted(receiptSpace(), $created))->toThrow(ReceiptIntentException::class);
    DB::transaction(function () use ($reader, $created, $unchanged): void {
        $otherActor = new ReceiptIntent(actor: ActorRef::of('user', 'actor-2'), operation: $created->operation, targetKey: $created->targetKey, clientKey: $created->clientKey, fingerprint: $created->fingerprint);
        $otherTarget = new ReceiptIntent(actor: $created->actor, operation: $created->operation, targetKey: 'channel:2', clientKey: $created->clientKey, fingerprint: $created->fingerprint);
        expect($reader->readCommitted(receiptSpace(), $created)->code)->toBe(ReceiptCode::Replayed)
            ->and($reader->readCommitted(receiptSpace(), $unchanged)->code)->toBe(ReceiptCode::Unchanged)
            ->and($reader->readCommitted(receiptSpace(), receiptIntent('read-created', 'different'))->code)->toBe(ReceiptCode::FingerprintMismatch)
            ->and($reader->readCommitted(receiptSpace(), receiptIntent('read-created', 'same', 2))->code)->toBe(ReceiptCode::FingerprintVersion);
        expect(fn () => $reader->readCommitted(receiptSpace(), receiptIntent('missing')))->toThrow(ReceiptIntentException::class);
        expect(fn () => $reader->readCommitted(receiptSpace(), $otherActor))->toThrow(ReceiptIntentException::class);
        expect(fn () => $reader->readCommitted(receiptSpace(), $otherTarget))->toThrow(ReceiptIntentException::class);
    });

    expect(DB::table(receiptSpace()->table('receipts'))->orderBy('client_key')->get()->toArray())->toEqual($before);
});

it('does not resume a rolled back or in flight receipt when reading committed receipts', function (): void {
    $reader = receiptStore();
    expect($reader)->toBeInstanceOf(CommittedReceiptReader::class);
    assert($reader instanceof CommittedReceiptReader);

    $rolledBack = receiptIntent('read-rolled-back');
    receiptRun($rolledBack, function (): ReceiptCompletion {
        throw new RuntimeException('test failure');
    });
    $inFlight = receiptIntent('read-in-flight');
    receiptRun($inFlight, fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'm-3'));
    DB::table(receiptSpace()->table('receipts'))->where('client_key', 'read-in-flight')->update(['state' => 'in_flight']);
    $before = DB::table(receiptSpace()->table('receipts'))->orderBy('client_key')->get()->toArray();

    DB::transaction(function () use ($reader, $rolledBack, $inFlight): void {
        expect(fn () => $reader->readCommitted(receiptSpace(), $rolledBack))->toThrow(ReceiptIntentException::class);
        expect(fn () => $reader->readCommitted(receiptSpace(), $inFlight))->toThrow(ReceiptIntentException::class);
    });
    expect(DB::table(receiptSpace()->table('receipts'))->orderBy('client_key')->get()->toArray())->toEqual($before);
});

it('does not read or create a receipt in another space with an identical key', function (): void {
    $connectionName = receiptSpace()->connectionName();
    $alpha = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('alpha')->connection($connectionName)->tablePrefix('alpha'))->get('alpha');
    $beta = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('beta')->connection($connectionName)->tablePrefix('beta'))->get('beta');
    (new SchemaFixtures)->table($alpha, 'receipts');
    (new SchemaFixtures)->table($beta, 'receipts');
    $intent = receiptIntent('same-space-key');
    $reader = receiptStore();
    expect($reader)->toBeInstanceOf(CommittedReceiptReader::class);
    assert($reader instanceof CommittedReceiptReader);
    receiptRun($intent, fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'alpha-row'), $alpha);

    DB::transaction(function () use ($reader, $alpha, $beta, $intent): void {
        expect($reader->readCommitted($alpha, $intent)->receipt?->resource_id)->toBe('alpha-row')
            ->and(fn () => $reader->readCommitted($beta, $intent))->toThrow(ReceiptIntentException::class)
            ->and(DB::table($beta->table('receipts'))->count())->toBe(0);
    });

    receiptRun($intent, fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'beta-row'), $beta);
    DB::transaction(function () use ($reader, $alpha, $beta, $intent): void {
        expect($reader->readCommitted($alpha, $intent)->receipt?->resource_id)->toBe('alpha-row')
            ->and($reader->readCommitted($beta, $intent)->receipt?->resource_id)->toBe('beta-row')
            ->and(DB::table($alpha->table('receipts'))->count())->toBe(1)
            ->and(DB::table($beta->table('receipts'))->count())->toBe(1);
    });
});

it('reads the committed receipt through the current locking view', function (): void {
    $reader = receiptStore();
    expect($reader)->toBeInstanceOf(CommittedReceiptReader::class);
    assert($reader instanceof CommittedReceiptReader);
    $intent = receiptIntent('read-current-view');
    receiptRun($intent, fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'm-4'));
    $table = receiptSpace()->table('receipts');
    DB::table($table)->where('client_key', $intent->clientKey)->update(['state' => 'rolled_back']);
    config(['database.connections.receipt_reader_other' => DB::connection()->getConfig()]);

    DB::beginTransaction();

    try {
        expect(DB::table($table)->where('client_key', $intent->clientKey)->value('state'))->toBe('rolled_back');
        DB::connection('receipt_reader_other')->table($table)->where('client_key', $intent->clientKey)->update(['state' => 'committed']);
        expect($reader->readCommitted(receiptSpace(), $intent)->code)->toBe(ReceiptCode::Replayed);
    } finally {
        DB::rollBack();
        DB::purge('receipt_reader_other');
    }
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'The control needs independent server connections.');

it('stores the named receipt key on the space connection', function (): void {
    $space = receiptSpace();
    $name = SchemaNames::identifier($space->table('receipts'), 'receipt_key');
    $table = $space->table('receipts');

    expect(Schema::hasTable($table))->toBeTrue()
        ->and(collect(Schema::getIndexes($table))->contains(
            fn (array $index): bool => ($index['name'] ?? null) === $name && ($index['unique'] ?? false) === true,
        ))->toBeTrue()
        ->and($space->connectionName())->toBe(app(SpaceTransactions::class)->connection($space->spaceId())->getName());
});

it('commits the receipt and the business row together and replays without a second write', function (): void {
    Schema::create('receipt_probe_side', function ($table): void {
        $table->string('id')->primary();
    });
    $calls = 0;
    $work = function () use (&$calls): ReceiptCompletion {
        $calls++;
        app(SpaceTransactions::class)->connection(receiptSpace()->spaceId())->table('receipt_probe_side')->insert(['id' => 'row-1']);

        return new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: 'row-1',
            deliveryIntentId: 'intent-1',
        );
    };

    $created = receiptRun(receiptIntent(), $work);
    $replayed = receiptRun(receiptIntent(), $work);

    expect($created->code)->toBe(ReceiptCode::Created)
        ->and($created->ranDomainWork())->toBeTrue()
        ->and($replayed->code)->toBe(ReceiptCode::Replayed)
        ->and($replayed->ranDomainWork())->toBeFalse()
        ->and($calls)->toBe(1)
        ->and(DB::table('receipt_probe_side')->count())->toBe(1)
        ->and(DB::table(receiptSpace()->table('receipts'))->count())->toBe(1)
        ->and($replayed->receipt?->delivery_intent_id)->toBe('intent-1')
        ->and($replayed->receipt?->state)->toBe('committed');
});

it('reads the winner through the write PDO', function (): void {
    $selects = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$selects): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')
            && str_contains($query->sql, receiptSpace()->table('receipts'))) {
            $selects[] = $query->readWriteType;
        }
    });

    $work = fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'm-1');
    receiptRun(receiptIntent('write-pdo'), $work);
    receiptRun(receiptIntent('write-pdo'), $work);

    expect($selects)->not->toBeEmpty()
        ->and($selects)->each->toBe('write');
})->skip(
    ! property_exists(QueryExecuted::class, 'readWriteType'),
    'QueryExecuted::$readWriteType reports the write PDO from Laravel 13.',
);

it('rejects an empty caller key before writing a row', function (): void {
    expect(fn () => new ReceiptIntent(
        actor: ActorRef::of('user', 'actor-1'),
        operation: 'message.send',
        targetKey: 'channel:1',
        clientKey: '',
        fingerprint: OperationFingerprint::version1(['body' => 'x']),
    ))->toThrow(ReceiptIntentException::class)
        ->and(DB::table(receiptSpace()->table('receipts'))->count())->toBe(0);
});

it('does not write when the fingerprint or its version differs', function (): void {
    $calls = 0;
    $work = function () use (&$calls): ReceiptCompletion {
        $calls++;

        return new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'm-1');
    };

    receiptRun(receiptIntent('conflict', 'original'), $work);
    $mismatch = receiptRun(receiptIntent('conflict', 'other'), $work);
    $version = receiptRun(receiptIntent('conflict', 'original', 2), $work);

    expect($mismatch->code)->toBe(ReceiptCode::FingerprintMismatch)
        ->and($mismatch->code->conflicts())->toBeTrue()
        ->and($version->code)->toBe(ReceiptCode::FingerprintVersion)
        ->and($calls)->toBe(1)
        ->and(DB::table(receiptSpace()->table('receipts'))->count())->toBe(1)
        ->and(DB::table(receiptSpace()->table('receipts'))->value('resource_id'))->toBe('m-1');
});

it('rolls a domain failure back to one rolled_back row and allows a later attempt', function (): void {
    Schema::create('receipt_probe_side', function ($table): void {
        $table->string('id')->primary();
    });
    $calls = 0;
    $work = function () use (&$calls): ReceiptCompletion {
        $calls++;
        app(SpaceTransactions::class)->connection(receiptSpace()->spaceId())->table('receipt_probe_side')->insert(['id' => 'side-'.$calls]);

        if ($calls === 1) {
            throw new RuntimeException('domain failed');
        }

        return new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'side-2');
    };

    $failed = receiptRun(receiptIntent('retry'), $work);
    $created = receiptRun(receiptIntent('retry'), $work);

    expect($failed->code)->toBe(ReceiptCode::RolledBack)
        ->and($failed->cause)->toBeInstanceOf(RuntimeException::class)
        ->and($failed->receipt?->attempt)->toBe(1)
        ->and($failed->receipt?->outcome)->toBeNull()
        ->and($failed->receipt?->resource_id)->toBeNull()
        ->and($created->code)->toBe(ReceiptCode::Created)
        ->and($created->receipt?->attempt)->toBe(2)
        ->and(DB::table('receipt_probe_side')->count())->toBe(1)
        ->and(DB::table('receipt_probe_side')->value('id'))->toBe('side-2');
});

it('lets a fully rolled-back winner be claimed again', function (): void {
    $connection = app(SpaceTransactions::class)->connection(receiptSpace()->spaceId());
    $connection->beginTransaction();

    try {
        $result = receiptRun(
            receiptIntent('abort'),
            fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'doomed'),
        );
        expect($result->code)->toBe(ReceiptCode::Created);
        $connection->rollBack();
    } catch (Throwable $exception) {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        throw $exception;
    }

    $again = receiptRun(
        receiptIntent('abort'),
        fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'after'),
    );

    expect(DB::table(receiptSpace()->table('receipts'))->count())->toBe(1)
        ->and($again->code)->toBe(ReceiptCode::Created)
        ->and($again->receipt?->attempt)->toBe(1)
        ->and($again->receipt?->resource_id)->toBe('after');
});

it('rethrows another unique, foreign-key or check failure', function (string $kind): void {
    $space = receiptSpace();

    if ($kind === 'check' && DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('SQLite cannot enforce the baseline named CHECK objects.');
    }

    if ($kind === 'unique') {
        Schema::create('receipt_probe_side', function ($table): void {
            $table->string('id')->primary();
        });
    }

    if ($kind === 'fk') {
        IsolatedSpaceDatabase::register('fk_probe');
        $space = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('fk')->connection('fk_probe')->tablePrefix('fk_probe'))->get('fk');
        (new SchemaFixtures)->table(space: $space, entity: 'receipts');
        Schema::connection('fk_probe')->create('receipt_probe_parent', function ($table): void {
            $table->string('id')->primary();
        });
        Schema::connection('fk_probe')->create('receipt_probe_child', function ($table): void {
            $table->string('id')->primary();
            $table->string('parent_id');
            $table->foreign('parent_id')->references('id')->on('receipt_probe_parent');
        });
    }

    $thrown = null;

    try {
        receiptStore()->execute(
            space: $space,
            intent: receiptIntent('integrity-'.$kind),
            work: function () use ($kind, $space): ReceiptCompletion {
                $connection = app(SpaceTransactions::class)->connection($space->spaceId());

                if ($kind === 'unique') {
                    $connection->table('receipt_probe_side')->insert(['id' => 'dup']);
                    $connection->table('receipt_probe_side')->insert(['id' => 'dup']);
                }

                if ($kind === 'fk') {
                    $connection->table('receipt_probe_child')->insert([
                        'id' => 'child-1',
                        'parent_id' => 'missing-parent',
                    ]);
                }

                if ($kind === 'check') {
                    $connection->table($space->table('receipts'))
                        ->where('client_key', 'integrity-check')
                        ->update(['state' => 'bogus']);
                }

                return new ReceiptCompletion(outcome: ReceiptCode::Created);
            },
        );
    } catch (QueryException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(QueryException::class)
        ->and(app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table('receipts'))->where('client_key', 'integrity-'.$kind)->count())->toBe(0);
})->with(['unique', 'fk', 'check']);

it('keeps two space ids and two connections from sharing a receipt', function (): void {
    $connectionName = receiptSpace()->connectionName();
    $alpha = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('alpha')->connection($connectionName)->tablePrefix('alpha'))->get('alpha');
    $beta = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('beta')->connection($connectionName)->tablePrefix('beta'))->get('beta');
    (new SchemaFixtures)->table($alpha, 'receipts');
    (new SchemaFixtures)->table($beta, 'receipts');
    $intent = receiptIntent('spaces');
    $ok = fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'row');

    expect(receiptStore()->execute($alpha, $intent, $ok)->code)->toBe(ReceiptCode::Created)
        ->and(receiptStore()->execute($beta, $intent, $ok)->code)->toBe(ReceiptCode::Created)
        ->and(DB::table($alpha->table('receipts'))->count())->toBe(1)
        ->and(DB::table($beta->table('receipts'))->count())->toBe(1);

    IsolatedSpaceDatabase::register('left');
    IsolatedSpaceDatabase::register('right');
    $left = materializeSpaceFixture((new Space)->id('same')->connection('left')->tablePrefix('iso_left'));
    $right = materializeSpaceFixture((new Space)->id('same')->connection('right')->tablePrefix('iso_right'));
    $builder = new SchemaFixtures;
    spaceRegistryFixture(app(SpaceRegistry::class), $left);
    $leftConnection = app(SpaceTransactions::class)->connection($left->spaceId());
    $builder->table(space: $left, entity: 'receipts');
    spaceRegistryFixture(app(SpaceRegistry::class), $right);
    $rightConnection = app(SpaceTransactions::class)->connection($right->spaceId());
    $builder->table(space: $right, entity: 'receipts');
    $intent = receiptIntent('overlap');
    $ok = fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'one');

    spaceRegistryFixture(app(SpaceRegistry::class), $left);
    $leftResult = receiptStore()->execute($left, $intent, $ok);
    spaceRegistryFixture(app(SpaceRegistry::class), $right);
    $rightResult = receiptStore()->execute($right, $intent, $ok);

    expect($leftResult->code)->toBe(ReceiptCode::Created)
        ->and($rightResult->code)->toBe(ReceiptCode::Created)
        ->and($leftConnection->table($left->table('receipts'))->count())->toBe(1)
        ->and($rightConnection->table($right->table('receipts'))->count())->toBe(1);
});

it('states the sqlite isolation limit instead of claiming a postgres result', function (): void {
    expect(fn () => receiptStore()->execute(
        receiptSpace(),
        receiptIntent('iso'),
        fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created),
        'serializable',
    ))->toThrow(ReceiptIsolationException::class);
})->skip(
    fn (): bool => DB::connection()->getDriverName() === 'pgsql',
    'PostgreSQL isolation is covered by the receipt race proof.',
);
