<?php

declare(strict_types=1);

namespace Chatom\Delivery;

use Chatom\Broadcasting\BroadcastDomainEvents;
use Chatom\ChatManager;
use Chatom\Console\Commands\RedriveCommand;
use Chatom\Console\Commands\RelayCommand;
use Chatom\Contracts\Drivers\BroadcastDriver;
use Chatom\Contracts\Webhooks\DnsResolver;
use Chatom\Contracts\Webhooks\OutboundEventSink;
use Chatom\Drivers\Broadcast\LaravelEchoBroadcastDriver;
use Chatom\Drivers\Broadcast\RedisBroadcastDriver;
use Chatom\Services\Webhooks\SystemDnsResolver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class DeliveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OutboundEventSink::class, DispatchingOutboundSink::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);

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
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        Event::subscribe(BroadcastDomainEvents::class);

        if ($this->app->runningInConsole()) {
            $this->commands([RelayCommand::class, RedriveCommand::class]);
            $this->publishes([
                __DIR__.'/../../database/migrations' => $this->app->databasePath('migrations'),
            ], 'chatom-delivery-migrations');
        }
    }
}
