<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Packages;

use Chatom\Schema\Internal\Data\SchemaPaths;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;

/**
 * Starts the application with every first-party package listed in `chatom.plugins.disabled` and can boot it again with
 * another list on the same database, as a host does after editing the config and restarting.
 */
trait WithDisabledPackages
{
    /** @var list<string> plugin ids the next boot disables */
    protected static array $disabledPackages = [
        'chatom.attachments',
        'chatom.voice-message',
        'chatom.poll',
        'chatom.webhooks',
        'chatom.forum',
    ];

    /** @param  Application  $app */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $app['config']->set('chatom.plugins.disabled', static::$disabledPackages);
    }

    /** @param  list<string>  $ids */
    protected function rebootWithDisabled(array $ids): void
    {
        $connection = $this->app['db']->connection();
        $pdo = $connection->getPdo();
        $before = static::$disabledPackages;
        static::$disabledPackages = $ids;

        try {
            $this->refreshApplication();
        } finally {
            static::$disabledPackages = $before;
        }

        // SQLite in memory lives in its PDO: the new application keeps using the same one.
        if ($connection->getDriverName() === 'sqlite') {
            $this->app['db']->connection()->setPdo($pdo)->setReadPdo($pdo);
        }

        // The files of non-default spaces go to the directory of this process, as in every other test, not to the host.
        $directory = sys_get_temp_dir().'/chatom-schema-'.getmypid();
        (new Filesystem)->deleteDirectory($directory);
        $this->app->instance(SchemaPaths::class, new SchemaPaths($directory));
        $this->app['migrator']->path($directory);
    }
}
