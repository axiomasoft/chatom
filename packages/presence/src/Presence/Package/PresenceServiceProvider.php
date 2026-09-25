<?php

declare(strict_types=1);

namespace Chatom\Presence\Package;

use Chatom\ChatManager;
use Chatom\Contracts\Presence\PresenceStore;
use Chatom\Presence\CachePresenceStore;
use Chatom\Presence\RedisPresenceStore;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\ServiceProvider;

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

        if (config('chatom.drivers.presence') === 'array') {
            config(['chatom.drivers.presence' => 'cache']);
        }
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../../routes/api.php');
    }
}
