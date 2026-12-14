<?php

declare(strict_types=1);

namespace Chatom\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Http\Enums\EndpointGroup;
use Chatom\Plugins\Plugins;
use Chatom\Poll\PollServiceProvider;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\PackageTestCase;
use Chatom\Tests\Support\Schema\MysqlBaseline;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;
use Orchestra\Testbench\Database\MigrateProcessor;
use ReflectionClass;
use Throwable;

use function Orchestra\Testbench\default_skeleton_path;
use function Orchestra\Testbench\load_migration_paths;

abstract class TestCase extends PackageTestCase
{
    /** @var array{config: array<string, mixed>, plugins: list<string>}|null chatom as booted, before the test changed it */
    private ?array $bootedChatom = null;

    /** Fingerprint of the schema this process migrated for RefreshDatabase suites. */
    private static ?string $migratedSchema = null;

    /** True while a `shared-baseline` test runs: the schema outlives it, so its helpers must not roll the application back. */
    public static bool $sharedBaseline = false;

    /**
     * The test migrated (or reused) the per-process schema on SQLite in memory. Testbench forgets that database after every
     * test, so each RefreshDatabase test rebuilt the whole schema (about 80% of a SQLite run); keeping the connection
     * gives SQLite the same build-once, transaction-per-test cycle as the server engines.
     */
    private bool $keepsInMemorySchema = false;

    /** A shared-baseline suite left its application schema in the database. */
    private static bool $leftSharedSchema = false;

    /** Per-process copy of the Testbench skeleton: tests that publish into the application never touch vendor/. */
    private static ?string $skeleton = null;

    /**
     * The Testbench skeleton under vendor/ is shared by every process, so a test that publishes or deletes files in it
     * (chatom:install writes config/chatom.php) would race parallel workers. Each process works on its own copy,
     * without the 70 MB of storage and with the framework's vendor directory linked.
     */
    public static function applicationBasePath(): string
    {
        if (isset($_ENV['APP_BASE_PATH']) || isset($_ENV['TESTBENCH_APP_BASE_PATH'])) {
            return parent::applicationBasePath();
        }

        if (self::$skeleton !== null) {
            return self::$skeleton;
        }

        $source = default_skeleton_path();
        $files = new Filesystem;
        $base = sys_get_temp_dir().'/chatom-skeleton-'.getmypid();
        $files->deleteDirectory($base);
        self::copySkeleton($files, $source, $base);

        symlink(dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2), $base.'/vendor');
        register_shutdown_function(static fn () => (new Filesystem)->deleteDirectory($base));

        return self::$skeleton = $base;
    }

    private static function copySkeleton(Filesystem $files, string $source, string $base): void
    {
        foreach (['app', 'config', 'database', 'lang', 'migrations', 'public', 'resources', 'routes'] as $directory) {
            if (is_dir($source.'/'.$directory)) {
                $files->copyDirectory($source.'/'.$directory, $base.'/'.$directory);
            }
        }

        // Shared cache temp files can vanish between discovery and copy; never traverse that directory.
        if (is_dir($source.'/bootstrap')) {
            $files->ensureDirectoryExists($base.'/bootstrap');

            foreach (new FilesystemIterator($source.'/bootstrap', FilesystemIterator::SKIP_DOTS) as $entry) {
                if ($entry->getFilename() === 'cache') {
                    continue;
                }

                $target = $base.'/bootstrap/'.$entry->getFilename();

                if ($entry->isDir()) {
                    $files->copyDirectory($entry->getPathname(), $target);
                } else {
                    $files->copy($entry->getPathname(), $target);
                }
            }
        }

        foreach (['storage/app', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $directory) {
            $files->ensureDirectoryExists($base.'/'.$directory);
        }

        // Files an earlier run published into the shared skeleton are not part of the defaults.
        foreach ($files->glob($base.'/config/chatom.php') as $stale) {
            $files->delete($stale);
        }
    }

    /**
     * The test app boots EXACTLY like a real consumer that installed both the core
     * package and the axiomasoft/chatom-poll companion: ChatomServiceProvider wires the domain,
     * PollServiceProvider then declares the chatom.poll node through its plugin definition
     * (before the plugin graph compiles into the NodeRegistry) and
     * loadMigrationsFrom() its two migrations, so RefreshDatabase applies
     * chatom_polls + chatom_poll_votes alongside core's default-space schema.
     *
     * Adding the companion provider here keeps the harness conventions intact (one
     * shared TestCase, no parallel base-class hierarchy) and is inert for the core
     * suites: it only adds the chatom.poll slug to the registry (no core test asserts
     * an exact registry size) and two extra tables (no core test asserts an exact
     * table count). Provider order matters — PollServiceProvider must register so its
     * register() runs before anything resolves the RuntimeDefinitions; Testbench registers
     * both before the first boot, so this declared order is the only requirement.
     *
     * ForumServiceProvider joins on the same terms on the channel-type axis: its
     * register() PUSHES the forum_topic definition onto chatom.channel_types before
     * the ChannelTypeRegistry singleton lazily hydrates from config, and boot()
     * loadMigrationsFrom()/loadRoutesFrom() its (currently empty) schema and route
     * group. It is inert for the core suites: it only adds the forum_topic type (no
     * core test asserts an exact channel-type count) and no tables yet.
     *
     * VoiceMessageServiceProvider joins on the extension axis like PollServiceProvider: its
     * register() declares the chatom.voice-message node through its plugin definition and binds
     * the real MediaProbe (FfprobeMediaProbe) of MediaKind::Voice. It ships no migration;
     * the harness resolves FakeMediaProbe for voice-message uploads so no ffprobe binary is needed.
     *
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            WebhooksServiceProvider::class,
            AttachmentsServiceProvider::class,
            PollServiceProvider::class,
            ForumServiceProvider::class,
            VoiceMessageServiceProvider::class,
        ];
    }

    /**
     * Wire the `testing` connection. Defaults to SQLite in-memory (the fast,
     * zero-dependency path every local/CI run uses). When DB_CONNECTION=pgsql is
     * present (the Postgres CI job), the suite runs against the real Postgres
     * service instead — proving the package's Postgres-first portability.
     *
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        tap($app['config'], function ($config): void {
            $config->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
            $config->set('chatom.actors.providers', [TestActorProvider::class]);
            // The harness exposes every optional endpoint group (presence, typing, search).
            $config->set('chatom.route.endpoints', array_column(EndpointGroup::cases(), 'value'));
            // ... and selects the shipped presence and search drivers, as a host that wants them does.
            $config->set('chatom.drivers.presence', 'cache');
            $config->set('chatom.drivers.search', 'database');
            $config->set('database.default', 'testing');
            $config->set('database.connections.testing', $this->databaseConnection());

            if (getenv('CHATOM_TEST_FORUM_CONNECTION') === 'forum_testing') {
                $forumDatabase = getenv('CHATOM_TEST_FORUM_DATABASE');
                $forumConnection = $this->databaseConnection();

                if (is_string($forumDatabase) && $forumDatabase !== '') {
                    $forumConnection['database'] = $forumDatabase;
                }

                TestDatabaseGuard::assertSafeForDestructiveWork($forumConnection);
                $config->set('database.connections.forum_testing', $forumConnection);
                $config->set('chatom-forum.connection', 'forum_testing');
            }
        });

        // The voice-message plugin registers the real FfprobeMediaProbe for MediaKind::Voice, which would need an
        // ffprobe binary (and real audio bytes) to run. The suite has neither, so the probe registry resolves the
        // deterministic FakeMediaProbe instead: a Voice upload gets a canned duration_ms and any other kind passes
        // through untouched — keeping the whole suite (including the core attachment path) hermetic.
        $app->bind(MediaProbes::class, static fn (Application $app): MediaProbes => new MediaProbes($app, [MediaKind::Voice->value => FakeMediaProbe::class]));
    }

    /**
     * Thin migration files of the non-default spaces: the chatom:schema:sync service writes into a per-process
     * temporary directory the migrator is pointed at. It is called directly, not through Artisan: bootstrapping the
     * console here would instantiate every command before a test can change the settings they capture.
     *
     * Testbench migrates that path now and rolls it back on teardown, so the path is only loaded once there are files:
     * while the plan is empty (before the baseline components exist) the teardown rollback would needlessly resolve the
     * then-current default connection, which suites that swap `database.default` cannot survive.
     */
    protected function defineDatabaseMigrations(): void
    {
        // A file marked `pest()->group('database-free')` never touches the database: without this it would drop and
        // rebuild the whole schema before every test, which on a server database is seconds per test.
        if (in_array('database-free', $this->groups(), true)) {
            return;
        }

        $directory = sys_get_temp_dir().'/chatom-schema-'.getmypid();

        (new Filesystem)->deleteDirectory($directory);
        $this->app->instance(SchemaPaths::class, new SchemaPaths($directory));
        (new SchemaMigrationFiles(new Filesystem))->sync(
            $this->app->make(CompiledSchema::class),
            $directory,
            $this->app->make(MigrationJournal::class)->files(),
            dryRun: false,
        );

        if (is_dir($directory)) {
            $this->app['migrator']->path($directory);
        }
        $this->bootedChatom = [
            'config' => array_filter($this->app['config']->all(), static fn (string $key): bool => str_starts_with($key, 'chatom'), ARRAY_FILTER_USE_KEY),
            'plugins' => Plugins::registered($this->app),
        ];

        if (static::usesRefreshDatabaseTestingConcern()) {
            $this->migrateOncePerProcess($directory);

            return;
        }

        if (is_dir($directory)) {
            $baseline = match (true) {
                in_array('shared-baseline', $this->groups(), true) => 'plain',
                in_array('committed-baseline', $this->groups(), true) => 'full',
                default => null,
            };

            if ($baseline !== null && $this->app['db']->connection()->getDriverName() === 'mysql') {
                $this->useSharedBaseline($directory, full: $baseline === 'full');

                return;
            }

            $this->wipeSchemaLeftByRefresh();
            $this->loadMigrationsFrom($directory);

            // Testbench rolls these back on teardown but forgets RefreshDatabase's "migrated" state only for
            // RefreshDatabase suites: after any other suite the next RefreshDatabase test would find an empty database.
            if ($this->cachedTestMigratorProcessors !== []) {
                $this->beforeApplicationDestroyed(static fn () => ResetRefreshDatabaseState::run());
            }
        }
    }

    /**
     * RefreshDatabase suites build the schema once per process: the first test runs `migrate:fresh` and every later one only
     * opens its transaction, instead of Testbench migrating and rolling back through each test. The provider and generated
     * migrations must match, and their journal rows must still be applied after another harness used the worker database.
     */
    private function migrateOncePerProcess(string $directory): void
    {
        $fingerprint = $this->schemaFingerprint($directory);

        if (RefreshDatabaseState::$migrated && (self::$migratedSchema !== $fingerprint || ! $this->migrationsStillApplied())) {
            ResetRefreshDatabaseState::run();
        }

        self::$migratedSchema = $fingerprint;
        self::$leftSharedSchema = false;
        $this->keepsInMemorySchema = $this->usesSqliteInMemoryDatabaseConnection();
        $this->restoreMysqlBaseline($fingerprint);

        if (is_dir($directory)) {
            load_migration_paths($this->app, $directory);
        }
    }

    /**
     * A file marked `pest()->group('shared-baseline')` runs on the plain application schema Testbench would migrate for
     * it, but on MySQL builds that schema once per process: every later test starts by putting the database back at it
     * (dropping what the previous test created, truncating what it filled) instead of migrating and rolling back the
     * whole schema around each test. Anything that does not match is migrated from scratch, so a test never sees leftovers.
     *
     * The `committed-baseline` group is the same for tests that need rows other connections can see (forked workers, an
     * upload that refuses to run in a transaction): it starts from the schema RefreshDatabase would migrate, `migrate:fresh`
     * with every registered path, instead of the plain one.
     */
    private function useSharedBaseline(string $directory, bool $full = false): void
    {
        $connection = $this->app['db']->connection();
        $fingerprint = $this->schemaFingerprint($directory).($full ? '|full' : '|plain');

        if (! MysqlBaseline::restore($connection, $fingerprint)) {
            if ($full) {
                $this->artisan('migrate:fresh', ['--force' => true]);
                $this->app[Kernel::class]->setArtisan(null);
            } else {
                $this->artisan('db:wipe', ['--force' => true]);
                (new MigrateProcessor($this, $this->resolvePackageMigrationsOptions($directory)))->up();
            }

            MysqlBaseline::remember($connection, $fingerprint);
        }

        $this->resetApplicationArtisanCommands($this->app);
        ResetRefreshDatabaseState::run();
        self::$leftSharedSchema = true;
        self::$sharedBaseline = true;
        $this->beforeApplicationDestroyed(static function (): void {
            self::$sharedBaseline = false;
        });
    }

    private function schemaFingerprint(string $directory): string
    {
        $files = $this->app['migrator']->getMigrationFiles([$this->app->databasePath('migrations'), ...$this->app['migrator']->paths(), $directory]);
        ksort($files);

        return hash('sha256', implode("\n", array_map(
            static fn (string $name, string $file): string => $name.':'.hash_file('sha256', $file),
            array_keys($files),
            array_values($files),
        )));
    }

    /** Another package's suite can rebuild the shared worker database while this harness retains its fingerprint. */
    private function migrationsStillApplied(): bool
    {
        if ($this->usesSqliteInMemoryDatabaseConnection()) {
            // Testbench calls this before RefreshDatabase restores its saved SQLite connection.
            $connection = $this->app['db']->connection();
            $pdo = RefreshDatabaseState::$inMemoryConnections[$connection->getName()] ?? RefreshDatabaseState::$inMemoryConnections[null] ?? null;

            if ($pdo !== null) {
                $connection->setPdo($pdo);
            }
        }
        $journal = $this->app->make(MigrationJournal::class);

        return array_diff(array_keys($journal->files()), $journal->ran()) === [];
    }

    /**
     * MySQL commits DDL implicitly, so a test that created a table leaves Laravel believing the schema is gone and the
     * next test rebuilds all of it. The baseline is remembered while it is intact; after DDL it is put back by dropping
     * what the test added and truncating what it touched, and `migrate:fresh` stays the answer to anything else.
     */
    private function restoreMysqlBaseline(string $fingerprint): void
    {
        $connection = $this->app['db']->connection();

        if ($connection->getDriverName() !== 'mysql') {
            return;
        }

        if (! RefreshDatabaseState::$migrated && MysqlBaseline::restore($connection, $fingerprint)) {
            RefreshDatabaseState::$migrated = true;
        }
    }

    /** The first test after a fresh migration finds the baseline intact: remember it before the test can change it. */
    protected function setUpTraits()
    {
        $uses = parent::setUpTraits();

        // Off MySQL a committed-baseline test is a plain DatabaseMigrations test: its schema is migrated and rolled back around it.
        if (in_array('committed-baseline', $this->groups(), true) && $this->app['db']->connection()->getDriverName() !== 'mysql') {
            $this->artisan('migrate:fresh', ['--drop-views' => false, '--drop-types' => false]);
            $this->app[Kernel::class]->setArtisan(null);
            $this->beforeApplicationDestroyed(function (): void {
                $this->artisan('migrate:rollback');
                RefreshDatabaseState::$migrated = false;
            });
        }

        if (static::usesRefreshDatabaseTestingConcern() && RefreshDatabaseState::$migrated && self::$migratedSchema !== null) {
            $connection = $this->app['db']->connection();

            if ($connection->getDriverName() === 'mysql') {
                MysqlBaseline::remember($connection, self::$migratedSchema);
            }
        }

        return $uses;
    }

    /**
     * Suites without RefreshDatabase expect an empty server database, but RefreshDatabase suites now leave their schema in
     * place between tests: drop it (and the PostgreSQL functions that survive a wipe) and forget the migrated state. A
     * server database another kind of test left tables or functions in (a rollback that did not undo everything) is
     * wiped the same way.
     */
    private function wipeSchemaLeftByRefresh(): void
    {
        $connection = $this->app['db']->connection();
        $server = in_array($connection->getDriverName(), ['pgsql', 'mysql'], true);

        if (! RefreshDatabaseState::$migrated && ! self::$leftSharedSchema && ! ($server && $this->serverSchemaLeft($connection))) {
            return;
        }

        self::$leftSharedSchema = false;

        if ($server) {
            $this->artisan('db:wipe', ['--force' => true]);
        }

        // db:wipe drops tables, views and types; a PostgreSQL step's trigger function (the forum cycle guard) stays.
        foreach ($this->serverFunctions($connection) as $signature) {
            $connection->statement('drop function if exists '.$signature.' cascade');
        }

        ResetRefreshDatabaseState::run();
    }

    private function serverSchemaLeft(Connection $connection): bool
    {
        return $connection->getSchemaBuilder()->getTableListing(schemaQualified: false) !== [] || $this->serverFunctions($connection) !== [];
    }

    /** @return list<string> the PostgreSQL functions of the current schema that no extension owns */
    private function serverFunctions(Connection $connection): array
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return [];
        }

        return array_map(
            static fn (object $row): string => $row->signature,
            $connection->select("select p.oid::regprocedure::text as signature from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = current_schema() and p.prokind = 'f' and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')"),
        );
    }

    /**
     * Testbench rolls the loaded migrations back through the console, which compiles the chatom definitions. A test
     * that left an invalid configuration on purpose gets the booted one back first, so its teardown does not fail; a
     * valid one stays, since its spaces own the generated migrations being rolled back.
     */
    protected function tearDownInteractsWithMigrations(): void
    {
        if ($this->bootedChatom !== null && $this->app !== null) {
            try {
                $this->app->make(RuntimeDefinitions::class);
            } catch (Throwable) {
                $this->app->instance('chatom.plugins', $this->bootedChatom['plugins']);
                ChatomConfig::override($this->bootedChatom['config']);
            }
        }

        // RefreshDatabase already rolled this test back; the in-memory connection and its schema serve the next test,
        // and migrateOncePerProcess() rebuilds it when the generated schema differs.
        if ($this->keepsInMemorySchema && $this->cachedTestMigratorProcessors === []) {
            return;
        }

        parent::tearDownInteractsWithMigrations();
    }
}
