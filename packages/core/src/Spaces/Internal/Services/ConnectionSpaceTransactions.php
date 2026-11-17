<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\MixedConnectionException;
use Chatom\Spaces\Exceptions\UnknownSpaceConnectionException;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Throwable;

/**
 * The only space transaction boundary: every write runs on the space's named connection.
 * database.default is never read or changed.
 */
#[Internal]
final readonly class ConnectionSpaceTransactions implements OperationTransactions, SpaceTransactions
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private DatabaseManager $database,
    ) {}

    public function run(SpaceId $space, Closure $work): mixed
    {
        return $this->transaction($this->connectionName($space), $work);
    }

    /** @param  Closure(): void  $callback */
    public function afterCommit(SpaceId $space, Closure $callback): void
    {
        $this->afterCommitOnConnection($this->connectionName($space), $callback);
    }

    /** @param  Closure(): void  $callback */
    public function afterCommitOnConnection(string $connection, Closure $callback): void
    {
        $this->assertDeclared($connection);
        $this->database->connection($connection)->afterCommit($callback);
    }

    public function connection(SpaceId $space): Connection
    {
        return $this->database->connection($this->connectionName($space));
    }

    public function schema(SpaceId $space): Builder
    {
        return $this->database->connection($this->connectionName($space))->getSchemaBuilder();
    }

    public function assertSame(SpaceId $space, Model $model): void
    {
        $this->assertSameConnection($space, $model);
    }

    public function assertSameConnection(SpaceId $space, Model $model): void
    {
        $expected = $this->connectionName($space);
        $actual = $model->getConnectionName();

        if ($actual !== $expected) {
            throw MixedConnectionException::forMessage(
                'Model ['.$model::class.'] uses connection ['.($actual ?? '').'] but space ['.$space->value.'] requires ['.$expected.'].',
            );
        }
    }

    public function transaction(string $connection, Closure $work): mixed
    {
        $this->assertDeclared($connection);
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
        $this->assertDeclared($connection);

        return $this->database->connection($connection)->transactionLevel();
    }

    public function rollBackTo(string $connection, int $level): void
    {
        $this->assertDeclared($connection);
        $this->database->connection($connection)->rollBack($level);
    }

    private function connectionName(SpaceId $space): string
    {
        $name = $this->spaces->get($space)->connectionName();
        $this->assertDeclared($name);

        return $name;
    }

    private function assertDeclared(string $name): void
    {
        if ($name === '') {
            throw UnknownSpaceConnectionException::forMessage('Space connection name must not be empty.');
        }

        try {
            $this->database->connection($name);
        } catch (InvalidArgumentException) {
            throw UnknownSpaceConnectionException::forMessage("Unknown space database connection [{$name}].");
        }
    }
}
