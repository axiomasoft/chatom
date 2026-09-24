<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Exceptions\Configuration\UnknownPanelConnectionException;
use Chatom\Exceptions\Storage\MixedConnectionException;
use Chatom\Panels\Panel;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Narrow runner for a panel's named connection (CH-005). Does not mutate
 * `database.default`. Global outbox/delivery stays on its own connection until
 * P06 supplies a same-boundary design.
 */
final class PanelTransaction
{
    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function run(Panel $panel, Closure $callback): mixed
    {
        return self::connection($panel)->transaction($callback);
    }

    public static function afterCommit(Panel $panel, Closure $callback): void
    {
        self::connection($panel)->afterCommit($callback);
    }

    public static function connection(Panel $panel): Connection
    {
        $name = $panel->connectionName();
        self::assertDeclared($name);

        return DB::connection($name);
    }

    public static function schema(Panel $panel): SchemaBuilder
    {
        return Schema::connection(self::connection($panel)->getName());
    }

    public static function assertDeclared(string $name): void
    {
        if ($name === '') {
            throw new UnknownPanelConnectionException(
                'Panel connection name must not be empty.',
            );
        }

        $connections = config('database.connections');

        if (! is_array($connections) || ! array_key_exists($name, $connections)) {
            throw new UnknownPanelConnectionException(
                "Unknown panel database connection [{$name}].",
            );
        }
    }

    public static function assertSame(Panel $panel, Model $model): void
    {
        $expected = $panel->connectionName();
        $actual = $model->getConnectionName() ?? (string) config('database.default');

        if ($actual !== $expected) {
            throw new MixedConnectionException(
                'Model ['.$model::class.'] uses connection ['.$actual.'] but panel ['.$panel->getId().'] requires ['.$expected.'].',
            );
        }
    }
}
