<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Extraction;

use Illuminate\Foundation\Application;

/**
 * Lets a test boot the application again with service providers left out. A package that is installed but not
 * registered (its provider is not among the application's providers, and package discovery is off) is a new
 * application on the same database, as a host gets after `dont-discover` and a restart; the same list with the
 * provider back is the package registered again.
 */
trait WithRelocationRuntime
{
    /** @var list<class-string>|null providers the next boot leaves out; null boots the test application unchanged */
    protected static ?array $unregisteredProviders = null;

    /** Providers are registered only when the case lists them: nothing comes back through discovery. */
    public function ignorePackageDiscoveriesFrom()
    {
        return ['*'];
    }

    /** @return array<int, class-string> */
    protected function chatomProviders(): array
    {
        return array_values(array_diff(parent::chatomProviders(), static::$unregisteredProviders ?? []));
    }

    /** @param  Application  $app */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        if (static::$unregisteredProviders === null) {
            return;
        }

        $app['config']->set(RelocationInstallation::RUNTIME);
    }

    /**
     * Boots a new application without the given providers, on the connection and data of the current one.
     *
     * @param  list<class-string>|null  $without  null registers every provider of the case
     */
    protected function rebootRelocation(RelocationInstallation $installation, ?array $without): void
    {
        $pdo = $this->app['db']->connection(RelocationInstallation::CONNECTION)->getPdo();
        static::$unregisteredProviders = $without ?? [];

        try {
            $this->refreshApplication();
        } finally {
            static::$unregisteredProviders = null;
        }

        // SQLite in memory lives in its PDO: the new application keeps using the same one.
        if ($this->app['db']->connection(RelocationInstallation::CONNECTION)->getDriverName() === 'sqlite') {
            $this->app['db']->connection(RelocationInstallation::CONNECTION)->setPdo($pdo)->setReadPdo($pdo);
        }

        $installation->rebind($this->app);
    }
}
