<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use LogicException;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;
use Orchestra\Testbench\TestCase as Orchestra;

use function Orchestra\Testbench\load_migration_paths;

#[Spi(kind: SpiKind::Call, since: '1.0')]
abstract class PackageTestCase extends Orchestra
{
    /** Fingerprint of the schema this process migrated for RefreshDatabase suites. */
    private static ?string $migratedSchema = null;

    /**
     * The test migrated (or reused) the per-process schema on SQLite in memory. Testbench forgets that database after
     * every test, so each RefreshDatabase test would rebuild the whole schema; keeping the connection gives SQLite the
     * same build-once, transaction-per-test cycle as the server engines.
     */
    private bool $keepsInMemorySchema = false;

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

    /**
     * Module providers of the chatom packages and the plugin id each one offers. The providers a test case lists run
     * only when `chatom.modules` names them, so the case switches on every module it installs.
     */
    private const array MODULE_PROVIDERS = [
        'Chatom\\Attachments\\AttachmentsServiceProvider' => 'chatom.attachments',
        'Chatom\\VoiceMessage\\VoiceMessageServiceProvider' => 'chatom.voice-message',
        'Chatom\\Poll\\PollServiceProvider' => 'chatom.poll',
        'Chatom\\Webhooks\\WebhooksServiceProvider' => 'chatom.webhooks',
        'Chatom\\Forum\\ForumServiceProvider' => 'chatom.forum',
    ];

    /**
     * Plugin ids of the modules this case runs: the module providers among the package providers.
     *
     * @param  list<class-string>  $providers
     * @return list<string>
     */
    private function chatomModules(array $providers): array
    {
        $modules = [];

        foreach ($providers as $provider) {
            if (isset(self::MODULE_PROVIDERS[$provider])) {
                $modules[] = self::MODULE_PROVIDERS[$provider];
            }
        }

        return $modules;
    }

    /**
     * Providers register right after the configuration loads, before defineEnvironment(): a module provider reads
     * `chatom.modules` while registering, so the list is set here.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app); // @phpstan-ignore method.internal (the hook Testbench documents for early configuration)
        /** @var list<class-string> $providers */
        $providers = $this->getPackageProviders($app);
        $app['config']->set('chatom.modules', $this->chatomModules($providers));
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

            if (static::usesRefreshDatabaseTestingConcern()) {
                $this->migrateOncePerProcess($directory);

                return;
            }

            // Testbench immediately migrates these paths for suites without RefreshDatabase.
            // Include provider migrations so external default-space steps follow their core dependencies.
            $this->loadMigrationsFrom(['--path' => $this->application()->make(Migrator::class)->paths(), '--realpath' => true]);
            $this->forgetMigratedAfterRollback();
        }
    }

    /**
     * RefreshDatabase suites build the schema once per process: the first test runs `migrate:fresh` and every later one only
     * opens its transaction, instead of Testbench migrating and rolling back through each test. A test whose generated
     * schema differs from the migrated one forces a fresh build.
     */
    private function migrateOncePerProcess(string $directory): void
    {
        $files = glob($directory.'/*.php');
        $fingerprint = hash('sha256', implode("\n", array_map(
            static fn (string $file): string => basename($file).':'.hash_file('sha256', $file),
            $files === false ? [] : $files,
        )));

        if (RefreshDatabaseState::$migrated && self::$migratedSchema !== $fingerprint) {
            ResetRefreshDatabaseState::run();
        }

        self::$migratedSchema = $fingerprint;
        $this->keepsInMemorySchema = $this->usesSqliteInMemoryDatabaseConnection();
        load_migration_paths($this->application(), $directory);
    }

    /**
     * RefreshDatabase already rolled the test back; the in-memory connection and its schema serve the next test, and
     * migrateOncePerProcess() rebuilds it when the generated schema differs.
     */
    protected function tearDownInteractsWithMigrations(): void
    {
        if ($this->keepsInMemorySchema && $this->cachedTestMigratorProcessors === []) {
            return;
        }

        parent::tearDownInteractsWithMigrations();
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
        ResetRefreshDatabaseState::run();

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
