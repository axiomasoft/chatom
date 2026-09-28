<?php

declare(strict_types=1);

use Chatom\Operations\Contracts\OperationReceiptStore;
use Chatom\Operations\Data\ReceiptCompletion;
use Chatom\Operations\Data\ReceiptIntent;
use Chatom\Operations\Data\ReceiptResult;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Exceptions\ReceiptIsolationException;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Chatom\Operations\Models\OperationReceipt;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Chatom\Testkit\Internal\Services\IsolatedPanelDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedPanelDatabase::tearDown();
    Schema::dropIfExists('receipt_probe_side');
});

function receiptPanel(): Panel
{
    return app(PanelRegistry::class)->get('default');
}

function receiptIntent(string $key = 'client-1', string $body = 'same', int $version = 1): ReceiptIntent
{
    $fingerprint = $version === 1
        ? OperationFingerprint::version1(['body' => $body, 'target' => 'channel:1'])
        : OperationFingerprint::fromDigest($version, hash('sha256', 'version-'.$version.'-'.$body));

    return new ReceiptIntent(
        actorNamespace: 'user',
        actorId: 'actor-1',
        operation: 'message.send',
        targetKey: 'channel:1',
        clientKey: $key,
        fingerprint: $fingerprint,
    );
}

function receiptStore(): OperationReceiptStore
{
    return app(OperationReceiptStore::class);
}

/**
 * @param  Closure(OperationReceipt):ReceiptCompletion  $work
 */
function receiptRun(ReceiptIntent $intent, Closure $work, ?Panel $panel = null): ReceiptResult
{
    return receiptStore()->execute($panel ?? receiptPanel(), $intent, $work);
}

it('stores the named receipt key on the panel connection', function (): void {
    $panel = receiptPanel();
    $name = (new PanelTablesBuilder)->receiptKeyConstraint($panel);
    $table = $panel->table('receipts');

    expect(Schema::hasTable($table))->toBeTrue()
        ->and(collect(Schema::getIndexes($table))->contains(
            fn (array $index): bool => ($index['name'] ?? null) === $name && ($index['unique'] ?? false) === true,
        ))->toBeTrue()
        ->and($panel->connectionName())->toBe(PanelTransaction::connection($panel)->getName());
});

it('commits the receipt and the business row together and replays without a second write', function (): void {
    Schema::create('receipt_probe_side', function ($table): void {
        $table->string('id')->primary();
    });
    $calls = 0;
    $work = function () use (&$calls): ReceiptCompletion {
        $calls++;
        PanelTransaction::connection(receiptPanel())->table('receipt_probe_side')->insert(['id' => 'row-1']);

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
        ->and(DB::table(receiptPanel()->table('receipts'))->count())->toBe(1)
        ->and($replayed->receipt?->delivery_intent_id)->toBe('intent-1')
        ->and($replayed->receipt?->state)->toBe('committed');
});

it('reads the winner through the write PDO', function (): void {
    $selects = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$selects): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')
            && str_contains($query->sql, receiptPanel()->table('receipts'))) {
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
        actorNamespace: 'user',
        actorId: 'actor-1',
        operation: 'message.send',
        targetKey: 'channel:1',
        clientKey: '',
        fingerprint: OperationFingerprint::version1(['body' => 'x']),
    ))->toThrow(ReceiptIntentException::class)
        ->and(DB::table(receiptPanel()->table('receipts'))->count())->toBe(0);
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
        ->and(DB::table(receiptPanel()->table('receipts'))->count())->toBe(1)
        ->and(DB::table(receiptPanel()->table('receipts'))->value('resource_id'))->toBe('m-1');
});

it('rolls a domain failure back to one rolled_back row and allows a later attempt', function (): void {
    Schema::create('receipt_probe_side', function ($table): void {
        $table->string('id')->primary();
    });
    $calls = 0;
    $work = function () use (&$calls): ReceiptCompletion {
        $calls++;
        PanelTransaction::connection(receiptPanel())->table('receipt_probe_side')->insert(['id' => 'side-'.$calls]);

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
    $connection = PanelTransaction::connection(receiptPanel());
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

    expect(DB::table(receiptPanel()->table('receipts'))->count())->toBe(1)
        ->and($again->code)->toBe(ReceiptCode::Created)
        ->and($again->receipt?->attempt)->toBe(1)
        ->and($again->receipt?->resource_id)->toBe('after');
});

it('rethrows another unique, foreign-key or check failure', function (string $kind): void {
    $panel = receiptPanel();

    if ($kind === 'unique') {
        Schema::create('receipt_probe_side', function ($table): void {
            $table->string('id')->primary();
        });
    }

    if ($kind === 'fk') {
        IsolatedPanelDatabase::register('fk_probe');
        $panel = (new Panel)->id('fk')->connection('fk_probe')->tablePrefix('fk_probe');
        (new PanelTablesBuilder)->createTable(panel: $panel, entity: 'receipts');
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
            panel: $panel,
            intent: receiptIntent('integrity-'.$kind),
            work: function () use ($kind, $panel): ReceiptCompletion {
                $connection = PanelTransaction::connection($panel);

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
                    $connection->table($panel->table('receipts'))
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
        ->and(PanelTransaction::connection($panel)->table($panel->table('receipts'))->where('client_key', 'integrity-'.$kind)->count())->toBe(0);
})->with(['unique', 'fk', 'check']);

it('keeps two panel ids and two connections from sharing a receipt', function (): void {
    $connectionName = receiptPanel()->connectionName();
    $alpha = (new Panel)->id('alpha')->connection($connectionName);
    $beta = (new Panel)->id('beta')->connection($connectionName);
    $intent = receiptIntent('panels');
    $ok = fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'row');

    expect(receiptStore()->execute($alpha, $intent, $ok)->code)->toBe(ReceiptCode::Created)
        ->and(receiptStore()->execute($beta, $intent, $ok)->code)->toBe(ReceiptCode::Created)
        ->and(DB::table(receiptPanel()->table('receipts'))->count())->toBe(2);

    IsolatedPanelDatabase::register('left');
    IsolatedPanelDatabase::register('right');
    $left = (new Panel)->id('same')->connection('left')->tablePrefix('iso_left');
    $right = (new Panel)->id('same')->connection('right')->tablePrefix('iso_right');
    $builder = new PanelTablesBuilder;
    $builder->createTable(panel: $left, entity: 'receipts');
    $builder->createTable(panel: $right, entity: 'receipts');
    $intent = receiptIntent('overlap');
    $ok = fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'one');

    expect(receiptStore()->execute($left, $intent, $ok)->code)->toBe(ReceiptCode::Created)
        ->and(receiptStore()->execute($right, $intent, $ok)->code)->toBe(ReceiptCode::Created)
        ->and(PanelTransaction::connection($left)->table($left->table('receipts'))->count())->toBe(1)
        ->and(PanelTransaction::connection($right)->table($right->table('receipts'))->count())->toBe(1);
});

it('states the sqlite isolation limit instead of claiming a postgres result', function (): void {
    expect(fn () => receiptStore()->execute(
        receiptPanel(),
        receiptIntent('iso'),
        fn (): ReceiptCompletion => new ReceiptCompletion(outcome: ReceiptCode::Created),
        'serializable',
    ))->toThrow(ReceiptIsolationException::class);
})->skip(
    fn (): bool => DB::connection()->getDriverName() === 'pgsql',
    'PostgreSQL isolation is covered by the receipt race proof.',
);
