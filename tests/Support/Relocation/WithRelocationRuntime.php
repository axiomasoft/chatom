<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Relocation;

use Illuminate\Foundation\Application;

/**
 * Lets a test boot the application again with modules left out of `chatom.modules`. A module provider reads the list
 * while it registers, so turning a module off or on again is a new application on the same database, as a host gets
 * after a config change and a restart.
 */
trait WithRelocationRuntime
{
    /** @var list<string>|null module ids the next boot leaves out; null boots the test application unchanged */
    protected static ?array $relocationWithout = null;

    /** @param  Application  $app */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        if (static::$relocationWithout === null) {
            return;
        }

        $modules = $app['config']->get('chatom.modules', []);
        $app['config']->set('chatom.modules', array_values(array_diff(is_array($modules) ? $modules : [], static::$relocationWithout)));
        $app['config']->set(RelocationInstallation::RUNTIME);
    }

    /**
     * Boots a new application with the given modules left out, on the connection and data of the current one.
     *
     * @param  list<string>|null  $without
     */
    protected function rebootRelocation(RelocationInstallation $installation, ?array $without): void
    {
        $pdo = $this->app['db']->connection(RelocationInstallation::CONNECTION)->getPdo();
        static::$relocationWithout = $without ?? [];

        try {
            $this->refreshApplication();
        } finally {
            static::$relocationWithout = null;
        }

        // SQLite in memory lives in its PDO: the new application keeps using the same one.
        if ($this->app['db']->connection(RelocationInstallation::CONNECTION)->getDriverName() === 'sqlite') {
            $this->app['db']->connection(RelocationInstallation::CONNECTION)->setPdo($pdo)->setReadPdo($pdo);
        }

        $installation->rebind($this->app);
    }
}
