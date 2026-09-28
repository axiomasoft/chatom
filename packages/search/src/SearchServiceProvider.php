<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Capabilities\CapabilityRegistry;
use Chatom\ChatManager;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Search\Internal\Drivers\DatabaseSearchDriver;
use Chatom\Spaces\SpaceRegistry;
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
                    spaces: $container->make(SpaceRegistry::class),
                    capabilities: $container->make(CapabilityRegistry::class),
                ),
            );
        });

        LegacyRegistration::defaultDriver($this->app, 'search', 'database', coreFallback: 'null');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
    }
}
