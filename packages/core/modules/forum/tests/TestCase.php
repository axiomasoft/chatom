<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Orchestra\Testbench\Database\MigrateProcessor;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            AttachmentsServiceProvider::class,
            ForumServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [TestActorProvider::class]);

        if (getenv('CHATOM_TEST_FORUM_CONNECTION') === 'forum_testing') {
            $connection = $this->databaseConnection();
            $database = getenv('CHATOM_TEST_FORUM_DATABASE');

            if (is_string($database) && $database !== '') {
                $connection['database'] = $database;
            }
            TestDatabaseGuard::assertSafeForDestructiveWork($connection);
            $app['config']->set('database.connections.forum_testing', $connection);
            $app['config']->set('chatom-forum.connection', 'forum_testing');
        }
    }

    /**
     * A file marked `pest()->group('committed-schema')` commits its own rows and empties the tables itself, so on a server
     * database it only needs the schema to exist: it is built when it is missing and then kept for the following tests of
     * the file, instead of being dropped, migrated and rolled back around every one of them.
     */
    protected function defineDatabaseMigrations(): void
    {
        if (! in_array('committed-schema', $this->groups(), true) || ! in_array($this->databaseConnection()['driver'] ?? '', ['pgsql', 'mysql'], true)) {
            parent::defineDatabaseMigrations();

            return;
        }

        $directory = sys_get_temp_dir().'/chatom-package-schema-'.getmypid();
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $this->application()->instance(SchemaPaths::class, new SchemaPaths($directory));
        new SchemaMigrationFiles($files)->sync(
            $this->application()->make(CompiledSchema::class), $directory, $this->application()->make(MigrationJournal::class)->files(), dryRun: false,
        );

        if (! is_dir($directory)) {
            return;
        }

        $migrator = $this->application()->make(Migrator::class);
        $migrator->path($directory);

        if ($this->application()->make('db')->connection()->getSchemaBuilder()->hasTable((new ForumTopic)->getTable())) {
            return;
        }

        TestDatabaseGuard::assertSafeForDestructiveWork($this->databaseConnection());
        $this->artisan('db:wipe', ['--force' => true]);
        (new MigrateProcessor($this, $this->resolvePackageMigrationsOptions(['--path' => $migrator->paths(), '--realpath' => true])))->up();
    }
}
