<?php

declare(strict_types=1);

namespace Chatom\Tests;

use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;

abstract class TestCase extends Orchestra
{
    /**
     * The test app boots EXACTLY like a real consumer that installed both the core
     * package and the chatom/poll companion: ChatomServiceProvider wires the domain,
     * PollServiceProvider then PUSHES the chatom.poll definition into chatom.extensions
     * (before the ExtensionRegistry singleton lazily hydrates from config) and
     * loadMigrationsFrom() its two migrations, so RefreshDatabase applies
     * chatom_poll_extensions + chatom_poll_votes alongside core's default-panel schema.
     *
     * Adding the companion provider here keeps the harness conventions intact (one
     * shared TestCase, no parallel base-class hierarchy) and is inert for the core
     * suites: it only adds the chatom.poll slug to the registry (no core test asserts
     * an exact registry size) and two extra tables (no core test asserts an exact
     * table count). Provider order matters — PollServiceProvider must register so its
     * register() runs before anything resolves ExtensionRegistry; Testbench registers
     * both before the first boot, so this declared order is the only requirement.
     *
     * ForumServiceProvider joins on the same terms on the channel-type axis: its
     * register() PUSHES the forum_topic definition onto chatom.channel_types before
     * the ChannelTypeRegistry singleton lazily hydrates from config, and boot()
     * loadMigrationsFrom()/loadRoutesFrom() its (currently empty) schema and route
     * group. It is inert for the core suites: it only adds the forum_topic type (no
     * core test asserts an exact channel-type count) and no tables yet.
     *
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ChatomServiceProvider::class,
            PollServiceProvider::class,
            ForumServiceProvider::class,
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
