<?php

declare(strict_types=1);

namespace Chatom\Tests;

use Chatom\ChatomServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;

abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ChatomServiceProvider::class,
        ];
    }

    /**
     * Wire the `testing` connection. Defaults to SQLite in-memory (the fast,
     * zero-dependency path every local/CI run uses). When DB_CONNECTION=pgsql is
     * present (the Postgres CI job), the suite runs against the real Postgres
     * service instead — proving the package's Postgres-first portability (D5).
     *
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        tap($app['config'], function ($config): void {
            $config->set('database.default', 'testing');
            $config->set('database.connections.testing', $this->databaseConnection());
        });
    }

    /**
     * The `testing` connection config: a real Postgres connection from the DB_*
     * environment when DB_CONNECTION=pgsql, otherwise SQLite in-memory.
     *
     * @return array<string, mixed>
     */
    private function databaseConnection(): array
    {
        if (env('DB_CONNECTION') !== 'pgsql') {
            return [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ];
        }

        $database = (string) env('DB_DATABASE', 'chatom_test');

        // Isolation guard (test-isolation-guard): never run the destructive
        // RefreshDatabase suite against a non-test database.
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Refusing to run tests against Postgres database [{$database}]: its name must end with _test.",
            );
        }

        return [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', 5432),
            'database' => $database,
            'username' => (string) env('DB_USERNAME', 'postgres'),
            'password' => (string) env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];
    }
}
