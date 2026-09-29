<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Attributes\Spi;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\ChatManager;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Search\Internal\Drivers\DatabaseSearchDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class SearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->resolving(ChatManager::class, static function (ChatManager $manager, Container $container): void {
            $manager->extend(
                type: 'search',
                name: 'database',
                factory: static fn (): SearchDriver => new DatabaseSearchDriver(
                    spaces: $container->make(SpaceDefinitions::class),
                    capabilities: $container->make(Capabilities::class),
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
