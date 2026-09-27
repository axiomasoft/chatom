<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Operations\Internal\Pipeline\Contracts\OperationTransactions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\MixedConnectionException;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;
use Throwable;

/**
 * The only transaction boundary of chatom: every write runs on the space's named connection through
 * run()/transaction(), never through DB::transaction() or a raw SAVEPOINT (nested levels are framework
 * savepoints, so afterCommit callbacks registered inside a rolled-back level are discarded).
 * database.default is never read or changed.
 */
final readonly class ConnectionSpaceTransactions implements SpaceTransactions, OperationTransactions
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private DatabaseManager $database,
    ) {}

    public function run(SpaceId $space, Closure $work): mixed
    {
        return $this->transaction($this->connectionName($space), $work);
    }

    public function afterCommit(SpaceId $space, Closure $callback): void
    {
        $this->afterCommitOnConnection($this->connectionName($space), $callback);
    }

    /** Internal operation port: the argument is already a resolved connection name, never a space ID. */
    public function afterCommitOnConnection(string $connection, Closure $callback): void
    {
        $this->database->connection($connection)->afterCommit($callback);
    }

    public function connection(SpaceId $space): ConnectionInterface
    {
        return $this->database->connection($this->connectionName($space));
    }

    public function schema(SpaceId $space): Builder
    {
        return $this->database->connection($this->connectionName($space))->getSchemaBuilder();
    }

    /** @throws MixedConnectionException when the model lives on another connection than the space */
    public function assertSameConnection(SpaceId $space, Model $model): void
    {
        $expected = $this->connectionName($space);
        $actual = $model->getConnectionName() ?? $this->database->getDefaultConnection();

        if ($actual !== $expected) {
            throw new MixedConnectionException(
                'Model ['.$model::class.'] uses connection ['.$actual.'] but space ['.$space->value.'] requires ['.$expected.'].',
            );
        }
    }

    /**
     * Runs $work in a transaction (a savepoint when one is open). On failure every level opened since the
     * start is rolled back, including one a misbehaving callback leaked, so the connection is never left
     * inside a transaction.
     */
    public function transaction(string $connection, Closure $work): mixed
    {
        $db = $this->database->connection($connection);
        $start = $db->transactionLevel();

        try {
            return $db->transaction($work);
        } catch (Throwable $exception) {
            if ($db->transactionLevel() > $start) {
                $db->rollBack($start);
            }

            throw $exception;
        }
    }

    public function level(string $connection): int
    {
        return $this->database->connection($connection)->transactionLevel();
    }

    private function connectionName(SpaceId $space): string
    {
        return $this->spaces->get($space)->connectionName();
    }
}
