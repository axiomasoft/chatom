<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Internal\Pipeline\StoreReceiptGate;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;

beforeEach(function (): void {
    IsolatedSpaceDatabase::register('receipt_callback_testing');
    $this->space = spaceRegistryFixture(
        app(SpaceRegistry::class),
        (new Space)->id('p062_receipt')->connection('receipt_callback_testing')->tablePrefix('p062_receipt'),
    )->get('p062_receipt');
    $this->transactions = app(SpaceTransactions::class);
    $this->connection = $this->transactions->connection($this->space->spaceId());
    $this->connection->setTransactionManager(new DatabaseTransactionsManager);
    (new SchemaFixtures)->table(space: $this->space, entity: 'receipts');
    $this->connection->getSchemaBuilder()->create('receipt_callback_rows', function (Blueprint $table): void {
        $table->integer('id')->primary();
    });
});

afterEach(function (): void {
    $this->connection->rollBack(0);
    $this->connection->getSchemaBuilder()->dropIfExists('receipt_callback_rows');
    $this->connection->getSchemaBuilder()->dropIfExists($this->space->table('receipts'));
    IsolatedSpaceDatabase::tearDown();
});

function callbackReceiptIntent(): ReceiptIntent
{
    return new ReceiptIntent(
        actor: ActorRef::of('user', 'actor-1'), operation: 'message.send',
        targetKey: 'channel:1', clientKey: 'callback-work',
        fingerprint: OperationFingerprint::version1(['body' => 'callback']),
    );
}

it('discards after-commit callbacks registered by rolled-back receipt work', function (): void {
    $fired = 0;
    $result = app(IdempotencyReceiptStore::class)->execute(
        space: $this->space,
        intent: callbackReceiptIntent(),
        work: function () use (&$fired): never {
            $this->connection->table('receipt_callback_rows')->insert(['id' => 1]);
            $this->transactions->afterCommit($this->space->spaceId(), static function () use (&$fired): void {
                $fired++;
            });

            throw new RuntimeException('receipt work failed');
        },
    );

    expect($result->code)->toBe(ReceiptCode::RolledBack)
        ->and($result->receipt?->state)->toBe('rolled_back')
        ->and($this->connection->transactionLevel())->toBe(0)
        ->and($this->connection->table('receipt_callback_rows')->count())->toBe(0)
        ->and($fired)->toBe(0);
});

it('runs successful receipt callbacks once after the outer commit and never on replay', function (bool $outerRollback): void {
    $fired = 0;
    $calls = 0;
    $this->connection->beginTransaction();
    $work = function () use (&$fired, &$calls): ReceiptCompletion {
        $calls++;
        $this->connection->table('receipt_callback_rows')->insert(['id' => 1]);
        $this->transactions->afterCommit($this->space->spaceId(), static function () use (&$fired): void {
            $fired++;
        });

        return new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: '1');
    };
    $store = app(IdempotencyReceiptStore::class);
    $created = $store->execute(space: $this->space, intent: callbackReceiptIntent(), work: $work);
    $replayed = $store->execute(space: $this->space, intent: callbackReceiptIntent(), work: $work);
    expect($created->code)->toBe(ReceiptCode::Created)->and($replayed->code)->toBe(ReceiptCode::Replayed)
        ->and($calls)->toBe(1)->and($fired)->toBe(0)->and($this->connection->transactionLevel())->toBe(1);

    if ($outerRollback) {
        $this->connection->rollBack();
    } else {
        $this->connection->commit();
    }

    expect($fired)->toBe($outerRollback ? 0 : 1)
        ->and($this->connection->table('receipt_callback_rows')->count())->toBe($outerRollback ? 0 : 1)
        ->and($this->connection->table($this->space->table('receipts'))->count())->toBe($outerRollback ? 0 : 1);
})->with([false, true]);

it('discards leaked receipt levels and keeps the callers transaction and callback', function (): void {
    $seen = [];
    $this->connection->beginTransaction();
    $this->connection->afterCommit(static function () use (&$seen): void {
        $seen[] = 'outer';
    });
    $result = app(IdempotencyReceiptStore::class)->execute(
        space: $this->space, intent: callbackReceiptIntent(),
        work: function () use (&$seen): never {
            $this->connection->beginTransaction();
            $this->connection->table('receipt_callback_rows')->insert(['id' => 1]);
            $this->connection->afterCommit(static function () use (&$seen): void {
                $seen[] = 'leaked';
            });

            throw new RuntimeException('leaked receipt level');
        },
    );
    expect($result->code)->toBe(ReceiptCode::RolledBack)
        ->and($this->connection->transactionLevel())->toBe(1)
        ->and($this->connection->table('receipt_callback_rows')->count())->toBe(0)->and($seen)->toBe([]);
    $this->connection->commit();
    expect($seen)->toBe(['outer']);
});

it('discards failed SQL work callbacks before the caller can commit', function (): void {
    $fired = false;
    $this->connection->beginTransaction();
    expect(fn () => app(IdempotencyReceiptStore::class)->execute(
        space: $this->space, intent: callbackReceiptIntent(),
        work: function () use (&$fired): never {
            $this->connection->afterCommit(static function () use (&$fired): void {
                $fired = true;
            });
            $this->connection->table('receipt_callback_rows')->insert(['id' => 1]);
            $this->connection->table('receipt_callback_rows')->insert(['id' => 1]);

            throw new LogicException('Duplicate primary key must throw');
        },
    ))->toThrow(QueryException::class);
    expect($this->connection->transactionLevel())->toBe(1)
        ->and($this->connection->table('receipt_callback_rows')->count())->toBe(0)
        ->and($this->connection->table($this->space->table('receipts'))->count())->toBe(0);
    $this->connection->commit();
    expect($fired)->toBeFalse();
});

it('binds the real receipt gate and distinguishes fresh work from replay', function (bool $keyed): void {
    $gate = app(ReceiptGate::class);
    expect($gate)->toBeInstanceOf(StoreReceiptGate::class);
    $policy = new class($keyed) implements ReceiptStrategy
    {
        public int $replays = 0;

        public function __construct(private bool $keyed) {}

        public function intent(OperationContext $context): ?ReceiptIntent
        {
            return $this->keyed ? callbackReceiptIntent() : null;
        }

        public function completion(OperationContext $context): ReceiptCompletion
        {
            return new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: '1');
        }

        public function replay(OperationContext $context, ReceiptResult $result): void
        {
            $this->replays++;
        }
    };
    $command = new class($this->space->spaceId()) implements OperationCommand
    {
        public function __construct(private SpaceId $space) {}

        public function targetSpace(): ?string
        {
            return $this->space->value;
        }

        public function identity(): array
        {
            return [];
        }
    };
    $start = new OperationStart(
        operation: 'message.send', operationId: 'gate-test', space: $this->space->spaceId(),
        connection: $this->space->connectionName(), actor: ActorRef::of('user', 'actor-1'),
        origin: ActorKind::Human, command: $command,
    );
    $calls = 0;
    $work = static function () use (&$calls): void {
        $calls++;
    };
    $first = new RunningOperation($start);
    $second = new RunningOperation($start);
    $outcome = $this->transactions->run($this->space->spaceId(), fn () => $gate->execute($policy, $first, $work));
    $again = $this->transactions->run($this->space->spaceId(), fn () => $gate->execute($policy, $second, $work));

    expect($outcome->ran)->toBeTrue()->and($outcome->deferred)->toBeNull()
        ->and($first->get(ReceiptVerdict::class)->ranNow)->toBeTrue()
        ->and($again->ran)->toBe(! $keyed)->and($calls)->toBe($keyed ? 1 : 2)
        ->and($policy->replays)->toBe($keyed ? 1 : 0)
        ->and($second->get(ReceiptVerdict::class)->code)->toBe($keyed ? ReceiptCode::Replayed : ReceiptCode::Created);
})->with([false, true]);
