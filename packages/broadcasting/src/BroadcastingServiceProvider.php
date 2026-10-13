<?php

declare(strict_types=1);

namespace Chatom\Broadcasting;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class BroadcastingServiceProvider extends ServiceProvider
{
    public const array CONFIG_SECTIONS = BroadcastingPlugin::CONFIG_SECTIONS;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-broadcasting.php', 'chatom-broadcasting');
        Plugins::add($this->app, BroadcastingPlugin::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-broadcasting.php' => config_path('chatom-broadcasting.php')], 'chatom-broadcasting-config');
        }
    }
}
