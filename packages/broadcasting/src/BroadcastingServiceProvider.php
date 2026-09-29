<?php

declare(strict_types=1);

namespace Chatom\Broadcasting;

use Chatom\Attributes\Spi;
use Chatom\Broadcasting\Internal\Drivers\LaravelEchoBroadcastDriver;
use Chatom\Broadcasting\Internal\Drivers\RedisBroadcastDriver;
use Chatom\Broadcasting\Internal\Services\BroadcastDomainEvents;
use Chatom\ChatManager;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class BroadcastingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->resolving(ChatManager::class, static function (ChatManager $manager): void {
            $manager->extend(
                type: 'broadcast',
                name: 'echo',
                factory: static fn (): BroadcastDriver => new LaravelEchoBroadcastDriver,
            );
            $manager->extend(
                type: 'broadcast',
                name: 'redis',
                factory: static fn (): BroadcastDriver => new RedisBroadcastDriver,
            );
        });
    }

    public function boot(): void
    {
        Event::subscribe(BroadcastDomainEvents::class);
    }
}
