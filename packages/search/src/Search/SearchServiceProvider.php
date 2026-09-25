<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Capabilities\CapabilityRegistry;
use Chatom\ChatManager;
use Chatom\Contracts\Drivers\SearchDriver;
use Chatom\Drivers\Search\DatabaseSearchDriver;
use Chatom\Panels\PanelRegistry;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;

final class SearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->resolving(ChatManager::class, static function (ChatManager $manager, Container $container): void {
            $manager->extend(
                type: 'search',
                name: 'database',
                factory: static fn (): SearchDriver => new DatabaseSearchDriver(
                    panels: $container->make(PanelRegistry::class),
                    capabilities: $container->make(CapabilityRegistry::class),
                ),
            );
        });

        if (config('chatom.drivers.search') === 'null') {
            config(['chatom.drivers.search' => 'database']);
        }
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../routes/api.php');
    }
}
