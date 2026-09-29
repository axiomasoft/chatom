<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Spaces\Exceptions\MixedConnectionException;
use Chatom\Spaces\Exceptions\UnknownSpaceConnectionException;
use Chatom\Spaces\Space;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Narrow runner for a space's named connection (CH-005). Does not mutate
 * `database.default`. Global outbox/delivery stays on its own connection until
 * P06 supplies a same-boundary design.
 */
final class SpaceTransaction
{
    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function run(Space $space, Closure $callback): mixed
    {
        return app(OperationTransactions::class)->transaction($space->connectionName(), $callback);
    }

    public static function afterCommit(Space $space, Closure $callback): void
    {
        app(OperationTransactions::class)->afterCommitOnConnection($space->connectionName(), $callback);
    }

    public static function connection(Space $space): Connection
    {
        $name = $space->connectionName();
        self::assertDeclared($name);

        return DB::connection($name);
    }

    public static function schema(Space $space): SchemaBuilder
    {
        return self::connection($space)->getSchemaBuilder();
    }

    public static function assertDeclared(string $name): void
    {
        if ($name === '') {
            throw UnknownSpaceConnectionException::forMessage(
                'Space connection name must not be empty.',
            );
        }

        $connections = config('database.connections');

        if (! is_array($connections) || ! array_key_exists($name, $connections)) {
            throw UnknownSpaceConnectionException::forMessage(
                "Unknown space database connection [{$name}].",
            );
        }
    }

    public static function assertSame(Space $space, Model $model): void
    {
        $expected = $space->connectionName();
        $actual = $model->getConnectionName() ?? (string) config('database.default');

        if ($actual !== $expected) {
            throw MixedConnectionException::forMessage(
                'Model ['.$model::class.'] uses connection ['.$actual.'] but space ['.$space->getId().'] requires ['.$expected.'].',
            );
        }
    }
}
