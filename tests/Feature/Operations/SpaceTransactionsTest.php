<?php

declare(strict_types=1);

use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Services\ConnectionSpaceTransactions;
use Chatom\Spaces\Space;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;

it('routes both real transaction ports and discards callbacks for nested and outer rollbacks', function (): void {
    $database = app(DatabaseManager::class);
    $connection = $database->connection('testing');
    $connection->setTransactionManager(new DatabaseTransactionsManager);
    config(['database.default' => 'unrelated-default']);
    $space = new Space(id: 'space-not-connection', connection: 'testing', frozen: true);
    $definitions = new class($space) implements SpaceDefinitions
    {
        public function __construct(private Space $space) {}

        public function get(SpaceId $space): Space
        {
            if (! $this->has($space)) {
                throw new LogicException('Unknown fixture space');
            }

            return $this->space;
        }

        public function has(SpaceId $space): bool
        {
            return $space->value === $this->space->getId();
        }

        public function all(): array
        {
            return [$this->space];
        }

        public function default(): Space
        {
            return $this->space;
        }
    };
    $adapter = new ConnectionSpaceTransactions($definitions, $database);
    expect($adapter)->toBeInstanceOf(SpaceTransactions::class)->toBeInstanceOf(OperationTransactions::class);
    $id = SpaceId::from('space-not-connection');
    $seen = [];
    $callback = static function (string $name) use (&$seen): Closure {
        return static function () use (&$seen, $name): void {
            $seen[] = $name;
        };
    };
    $adapter->run($id, function () use ($adapter, $id, &$seen, $callback): void {
        $adapter->afterCommit($id, $callback('space'));
        $adapter->afterCommitOnConnection('testing', $callback('connection'));

        try {
            $adapter->run($id, function () use ($adapter, $id, $callback): void {
                $adapter->afterCommit($id, $callback('discard-space'));
                $adapter->afterCommitOnConnection('testing', $callback('discard-connection'));

                throw new RuntimeException('rollback-savepoint');
            });
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe('rollback-savepoint');
        }
        expect($seen)->toBe([]);
    });
    expect($seen)->toBe(['space', 'connection'])->and($adapter->level('testing'))->toBe(0);

    try {
        $adapter->transaction('testing', function () use ($adapter, $id, $callback): void {
            $adapter->afterCommit($id, $callback('discard-outer-space'));
            $adapter->afterCommitOnConnection('testing', $callback('discard-outer-connection'));

            throw new RuntimeException('rollback-outer');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback-outer');
    }
    expect($seen)->toBe(['space', 'connection']);
    $adapter->afterCommit($id, $callback('immediate'));
    expect($seen)->toBe(['space', 'connection', 'immediate'])->and($database->getDefaultConnection())->toBe('unrelated-default');

    // The Testbench teardown rolls the chatom migrations back on the default connection.
    config(['database.default' => 'testing']);
});

it('rolls back leaked stage writes while preserving already committed operation rows', function (): void {
    $connection = app(DatabaseManager::class)->connection('testing');
    $connection->setTransactionManager(new DatabaseTransactionsManager);
    $adapter = app(OperationTransactions::class);
    $schema = $connection->getSchemaBuilder();
    $schema->create('p061_stage_rows', function (Blueprint $table): void {
        $table->integer('id');
    });

    try {
        $adapter->transaction('testing', fn () => $connection->table('p061_stage_rows')->insert(['id' => 1]));
        $connection->beginTransaction();
        $connection->table('p061_stage_rows')->insert(['id' => 2]);
        $seen = false;
        $adapter->afterCommitOnConnection('testing', static function () use (&$seen): void {
            $seen = true;
        });
        $adapter->rollBackTo('testing', 0);
        expect($connection->table('p061_stage_rows')->pluck('id')->all())->toBe([1])
            ->and($adapter->level('testing'))->toBe(0)->and($seen)->toBeFalse();
    } finally {
        $adapter->rollBackTo('testing', 0);
        $schema->drop('p061_stage_rows');
    }
});

it('rolls back every level leaked by a failing run without touching caller writes', function (bool $nested): void {
    $transactions = app(SpaceTransactions::class);
    $space = app(SpaceDefinitions::class)->default()->spaceId();
    $connection = $transactions->connection($space);
    $connection->setTransactionManager(new DatabaseTransactionsManager);
    $schema = $transactions->schema($space);
    $schema->create('p062_leaked_rows', function (Blueprint $table): void {
        $table->integer('id');
    });
    $seen = [];

    try {
        if ($nested) {
            $connection->beginTransaction();
            $connection->table('p062_leaked_rows')->insert(['id' => 1]);
            $transactions->afterCommit($space, static function () use (&$seen): void {
                $seen[] = 'caller';
            });
        }
        $baseline = $connection->transactionLevel();
        expect(fn () => $transactions->run($space, function () use ($connection, &$seen): never {
            $connection->beginTransaction();
            $connection->beginTransaction();
            $connection->table('p062_leaked_rows')->insert(['id' => 2]);
            $connection->afterCommit(static function () use (&$seen): void {
                $seen[] = 'leaked';
            });

            throw new RuntimeException('leaked levels');
        }))->toThrow(RuntimeException::class, 'leaked levels');

        expect($connection->transactionLevel())->toBe($baseline)
            ->and($connection->table('p062_leaked_rows')->pluck('id')->all())->toBe($nested ? [1] : [])
            ->and($seen)->toBe([]);

        if ($nested) {
            $connection->commit();
            expect($seen)->toBe(['caller']);
        }
    } finally {
        $connection->rollBack(0);
        $schema->drop('p062_leaked_rows');
    }
})->with([false, true]);
