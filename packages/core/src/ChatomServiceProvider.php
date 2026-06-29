<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Console\Commands\InstallCommand;
use Chatom\Console\Commands\MakePanelCommand;
use Chatom\Console\Commands\PanelMigrationsCommand;
use Chatom\Contracts\ChannelRepository;
use Chatom\Contracts\MessageRepository;
use Chatom\Contracts\PresenceStore;
use Chatom\Contracts\PushDriver;
use Chatom\Contracts\ReactionRepository;
use Chatom\Panels\PanelRegistry;
use Chatom\Repositories\Eloquent\EloquentChannelRepository;
use Chatom\Repositories\Eloquent\EloquentMessageRepository;
use Chatom\Repositories\Eloquent\EloquentReactionRepository;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Support\ChannelTypeRegistry;
use Illuminate\Contracts\Foundation\Application;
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

        // The driver registry (ADR-004) is shared per app: it caches resolved
        // driver instances, so a single instance must own that cache.
        $this->app->singleton(
            ChatManager::class,
            static fn (Application $app): ChatManager => new ChatManager(container: $app),
        );

        // Channel-type definitions (ADR-005) are hydrated once from config
        // presets; the resolved registry is read-only and shared per app.
        $this->app->singleton(
            ChannelTypeRegistry::class,
            static fn (): ChannelTypeRegistry => ChannelTypeRegistry::fromConfig(
                config('chatom.channel_types', []),
            ),
        );

        // Zero-config resolver (no own state), bound explicitly for consistency
        // with the other registry singletons and to keep one instance per app.
        $this->app->singleton(IdStrategyResolver::class);

        // Read/store repositories (the swap seam for a non-Eloquent store at
        // extreme scale): the default panel-aware Eloquent implementations.
        $this->app->bind(MessageRepository::class, EloquentMessageRepository::class);
        $this->app->bind(ChannelRepository::class, EloquentChannelRepository::class);
        $this->app->bind(ReactionRepository::class, EloquentReactionRepository::class);

        // PresenceStore / PushDriver are resolved through the ChatManager driver
        // registry; bind the contracts to the configured driver so pipes and
        // services can depend on the contract directly.
        $this->app->bind(
            PresenceStore::class,
            static fn (Application $app): PresenceStore => $app->make(ChatManager::class)->presenceStore(),
        );

        $this->app->bind(
            PushDriver::class,
            static fn (Application $app): PushDriver => $app->make(ChatManager::class)->pushDriver(),
        );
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
