<?php

declare(strict_types=1);

namespace Chatom\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Broadcasting\BroadcastingServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Plugins\Plugins;
use Chatom\Poll\PollServiceProvider;
use Chatom\Presence\PresenceServiceProvider;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Search\SearchServiceProvider;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\PackageTestCase;
use Chatom\Tests\Support\Schema\MigratedSchema;
use Chatom\VoiceMessage\Testing\FakeAttachmentProbe;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use Composer\Autoload\ClassLoader;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;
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

        foreach (['app', 'bootstrap', 'config', 'database', 'lang', 'migrations', 'public', 'resources', 'routes'] as $directory) {
            if (is_dir($source.'/'.$directory)) {
                $files->copyDirectory($source.'/'.$directory, $base.'/'.$directory);
            }
        }

        foreach (['storage/app', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $directory) {
            $files->ensureDirectoryExists($base.'/'.$directory);
        }

        // Files an earlier run published into the shared skeleton, and its cached package manifest, are not part of the defaults.
        foreach ([...$files->glob($base.'/config/chatom.php'), ...$files->glob($base.'/bootstrap/cache/*.php')] as $stale) {
            $files->delete($stale);
        }

        symlink(dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2), $base.'/vendor');
        register_shutdown_function(static fn () => (new Filesystem)->deleteDirectory($base));

        return self::$skeleton = $base;
    }

    /**
     * The test app boots EXACTLY like a real consumer that installed both the core
     * package and the axiomasoft/chatom-poll companion: ChatomServiceProvider wires the domain,
     * PollServiceProvider then declares the chatom.poll node through the legacy bridge
     * (before the plugin graph compiles into the NodeRegistry) and
     * loadMigrationsFrom() its two migrations, so RefreshDatabase applies
     * chatom_poll_extensions + chatom_poll_votes alongside core's default-space schema.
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
     * register() declares the chatom.voice-message node through the legacy bridge and binds
     * a real AttachmentProbe (FfprobeAttachmentProbe) over core's Null default. It
     * ships no migration; suites that upload voice re-bind FakeAttachmentProbe so no
     * ffprobe binary is needed.
     *
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            WebhooksServiceProvider::class, BroadcastingServiceProvider::class,
            AttachmentsServiceProvider::class,
            PresenceServiceProvider::class,
            SearchServiceProvider::class,
            PollServiceProvider::class,
            ForumServiceProvider::class,
            VoiceMessageServiceProvider::class,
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
            $config->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
            $config->set('chatom.actors.providers', [TestActorProvider::class]);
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

        $app['events']->listen(MigrationsStarted::class, fn () => $this->dropOrphanedPostgresFunctions());

        // VoiceMessageServiceProvider binds the real FfprobeAttachmentProbe app-wide, which
        // would need an ffprobe binary (and real audio bytes) to run. The suite has
        // neither, so swap in the deterministic FakeAttachmentProbe: a Voice upload
        // gets a canned duration_ms and any other type passes through untouched —
        // keeping the whole suite (including the core attachment path) hermetic.
        $app->bind(AttachmentProbe::class, FakeAttachmentProbe::class);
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
            $this->bootedChatom = [
                'config' => array_filter($this->app['config']->all(), static fn (string $key): bool => str_starts_with($key, 'chatom'), ARRAY_FILTER_USE_KEY),
                'plugins' => Plugins::registered($this->app),
            ];

            if (static::usesRefreshDatabaseTestingConcern()) {
                $this->migrateOncePerProcess($directory);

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
     * opens its transaction, instead of Testbench migrating and rolling back through each test. A test whose generated
     * schema differs from the migrated one forces a fresh build.
     */
    private function migrateOncePerProcess(string $directory): void
    {
        $fingerprint = hash('sha256', implode("\n", array_map(
            static fn (string $file): string => basename($file).':'.hash_file('sha256', $file),
            glob($directory.'/*.php') ?: [],
        )));

        if (RefreshDatabaseState::$migrated && self::$migratedSchema !== $fingerprint) {
            ResetRefreshDatabaseState::run();
        }

        self::$migratedSchema = $fingerprint;
        load_migration_paths($this->app, $directory);
    }

    /**
     * Suites without RefreshDatabase expect an empty server database, but RefreshDatabase suites now leave their schema in
     * place between tests: drop it (and the PostgreSQL functions that survive a wipe) and forget the migrated state.
     */
    private function wipeSchemaLeftByRefresh(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            return;
        }

        $connection = $this->app['db']->connection();

        if (in_array($connection->getDriverName(), ['pgsql', 'mysql'], true)) {
            $this->artisan('db:wipe', ['--force' => true]);
            $this->dropOrphanedPostgresFunctions(force: true);
        }

        ResetRefreshDatabaseState::run();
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

        parent::tearDownInteractsWithMigrations();
    }

    /**
     * PostgreSQL keeps functions when `migrate:fresh` wipes the tables, so the next schema build would stop at
     * "function already exists" (the forum cycle guard creates plain functions). When a wipe left no table behind, the
     * remaining non-extension functions of the disposable test database are orphans: drop them before migrations run.
     */
    private function dropOrphanedPostgresFunctions(bool $force = false): void
    {
        $db = $this->app['db']->connection();

        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        $tables = $db->scalar("select count(*) from pg_tables where schemaname = current_schema() and tablename <> 'migrations'");

        if (! $force && (int) $tables !== 0) {
            return;
        }

        $orphans = $db->select("select p.oid::regprocedure::text as signature from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = current_schema() and p.prokind = 'f' and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')");

        foreach ($orphans as $function) {
            $db->statement('drop function if exists '.$function->signature.' cascade');
        }
    }
}
