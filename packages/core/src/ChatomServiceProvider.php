<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Console\Commands\InstallCommand;
use Chatom\Console\Commands\MakePanelCommand;
use Chatom\Console\Commands\PanelMigrationsCommand;
use Chatom\Panels\PanelRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Minimal bootstrap provider (scaffold baseline).
 *
 * NOTE: this is the thin substrate. The full provider (model/driver/registry
 * bindings, ChatManager singleton, panel + channel-type registries, routes,
 * commands, gate/policies) is implemented in the dedicated provider phase.
 */
final class ChatomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom.php', 'chatom');

        $this->app->singleton(PanelRegistry::class, static fn (): PanelRegistry => PanelRegistry::fromConfig(
            config('chatom.panels', []),
            config('chatom.default_panel'),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/chatom.php' => $this->app->configPath('chatom.php'),
            ], 'chatom-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'chatom-migrations');

            $this->commands([
                InstallCommand::class,
                MakePanelCommand::class,
                PanelMigrationsCommand::class,
            ]);
        }
    }
}
