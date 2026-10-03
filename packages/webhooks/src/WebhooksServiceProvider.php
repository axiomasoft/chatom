<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Attributes\Spi;
use Chatom\Plugins\Plugins;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Services\SystemDnsResolver;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class WebhooksServiceProvider extends ServiceProvider
{
    public const CONFIG_SECTIONS = WebhooksPlugin::CONFIG_SECTIONS;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-webhooks.php', 'chatom-webhooks');
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
        Plugins::add($this->app, WebhooksPlugin::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-webhooks.php' => config_path('chatom-webhooks.php')], 'chatom-webhooks-config');
        }
    }
}
