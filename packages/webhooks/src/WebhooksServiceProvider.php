<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Plugins;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Internal\Services\EncryptedColumnSecretStore;
use Chatom\Webhooks\Internal\Services\SystemDnsResolver;
use Chatom\Webhooks\Internal\Services\WebhookEndpointsApi;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class WebhooksServiceProvider extends ServiceProvider
{
    public const array CONFIG_SECTIONS = WebhooksPlugin::CONFIG_SECTIONS;

    /** Whether `chatom.modules` lists this module; an inactive module registers and boots nothing. */
    private bool $active = false;

    public function register(): void
    {
        $this->active = Plugins::module($this->app, WebhooksPlugin::class);

        if (! $this->active) {
            return;
        }

        $this->mergeConfigFrom(__DIR__.'/../config/chatom-webhooks.php', 'chatom-webhooks');
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
        $this->app->bindIf(WebhookSecretStore::class, EncryptedColumnSecretStore::class);
        $this->app->bind(WebhookEndpoints::class, WebhookEndpointsApi::class);
    }

    public function boot(): void
    {
        if (! $this->active) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-webhooks.php' => config_path('chatom-webhooks.php')], 'chatom-webhooks-config');
        }
    }
}
