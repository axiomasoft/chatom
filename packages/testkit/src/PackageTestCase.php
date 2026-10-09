<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Attributes\Spi;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use LogicException;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;
use Orchestra\Testbench\TestCase as Orchestra;

#[Spi(kind: Spi::CALL, since: '1.0')]
abstract class PackageTestCase extends Orchestra
{
    protected function application(): Application
    {
        if ($this->app === null) {
            throw new LogicException('The test application has not been initialized.');
        }

        return $this->app;
    }

    /** @return list<class-string> */
    abstract protected function chatomProviders(): array;

    /** @param Application $app */
    protected function getPackageProviders($app): array
    {
        return $this->chatomProviders();
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->databaseConnection());
    }

    public static function supportFile(string $file): string
    {
        return __DIR__.'/'.$file;
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->wipeGuardedDatabase();
        $compiled = $this->application()->make(CompiledSchema::class);
        $directory = sys_get_temp_dir().'/chatom-package-schema-'.getmypid();
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $this->application()->instance(SchemaPaths::class, new SchemaPaths($directory));
        new SchemaMigrationFiles($files)->sync(
            $compiled, $directory, $this->application()->make(MigrationJournal::class)->files(), dryRun: false,
        );

        if (is_dir($directory)) {
            $this->application()->make(Migrator::class)->path($directory);
            // Testbench immediately migrates these paths for suites without RefreshDatabase.
            // Include provider migrations so external default-space steps follow their core dependencies.
            $this->loadMigrationsFrom(static::usesRefreshDatabaseTestingConcern()
                ? $directory
                : ['--path' => $this->application()->make(Migrator::class)->paths(), '--realpath' => true]);
            $this->forgetMigratedAfterRollback();
        }
    }

    /**
     * Testbench rolls loaded migrations back on teardown but forgets RefreshDatabase's "migrated" state only for
     * RefreshDatabase suites: after any other suite the next RefreshDatabase test would find an empty database.
     */
    private function forgetMigratedAfterRollback(): void
    {
        if ($this->cachedTestMigratorProcessors !== []) {
            $this->beforeApplicationDestroyed(static fn () => ResetRefreshDatabaseState::run());
        }
    }

    /**
     * A suite without RefreshDatabase builds its own schema, so a guarded PostgreSQL or MySQL database starts empty:
     * tables another suite left behind would otherwise fail the build or its definition-drift check. SQLite is
     * in-memory and already empty.
     */
    private function wipeGuardedDatabase(): void
    {
        $connection = $this->application()->make('db')->connection();

        if (static::usesRefreshDatabaseTestingConcern() || ! in_array($connection->getDriverName(), ['pgsql', 'mysql'], true)) {
            return;
        }

        TestDatabaseGuard::assertSafeForDestructiveWork($this->databaseConnection());
        $this->artisan('db:wipe', ['--force' => true]);

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        // PostgreSQL keeps plain functions when the tables are dropped.
        $functions = $connection->select("select p.oid::regprocedure::text as signature from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = current_schema() and p.prokind = 'f' and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')");

        foreach ($functions as $function) {
            $signature = is_object($function) ? ($function->signature ?? null) : null;

            if (is_string($signature)) {
                $connection->statement('drop function if exists '.$signature.' cascade');
            }
        }
    }

    /**
     * The `testing` connection config: a real Postgres connection from the DB_*
     * environment when DB_CONNECTION=pgsql, otherwise SQLite in-memory.
     *
     * @return array<string, mixed>
     */
    protected function databaseConnection(): array
    {
        $config = TestDatabaseGuard::connectionConfigFromEnvironment();

        if (in_array($config['driver'] ?? '', ['pgsql', 'mysql'], true)) {
            TestDatabaseGuard::assertSafeForDestructiveWork($config);
        }

        return $config;
    }
}
