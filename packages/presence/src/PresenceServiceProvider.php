<?php

declare(strict_types=1);

namespace Chatom\Presence;

use Chatom\Attributes\Spi;
use Chatom\ChatManager;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Presence\Internal\Drivers\RedisPresenceStore;
use Chatom\Realtime\Contracts\PresenceStore;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class PresenceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->resolving(ChatManager::class, static function (ChatManager $manager, Container $container): void {
            $manager->extend(
                type: 'presence',
                name: 'cache',
                factory: static fn (): PresenceStore => new CachePresenceStore(
                    cache: $container->make(CacheRepository::class),
                ),
            );
            $manager->extend(
                type: 'presence',
                name: 'redis',
                factory: static fn (): PresenceStore => new RedisPresenceStore(
                    redis: $container->make(RedisFactory::class),
                ),
            );
        });

        LegacyRegistration::defaultDriver($this->app, 'presence', 'cache', coreFallback: 'array');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
    }
}
