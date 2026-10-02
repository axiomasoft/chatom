<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Attributes\Spi;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Console\RedriveCommand;
use Chatom\Webhooks\Internal\Console\RelayCommand;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Chatom\Webhooks\Internal\Sections\WebhooksSection;
use Chatom\Webhooks\Internal\Sections\WebhookStorageSection;
use Chatom\Webhooks\Internal\Services\SystemDnsResolver;
use Chatom\Webhooks\Internal\Services\WebhookFanout;
use Chatom\Webhooks\Legacy\Internal\WebhookBacklogDoctorSlice;
use Chatom\Webhooks\Legacy\Internal\WebhookDeliveryPruner;
use Chatom\Webhooks\Legacy\Internal\WebhookPurgeGuard;
use Chatom\Webhooks\Legacy\Internal\WebhookWorkerDoctorSlice;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class WebhooksServiceProvider extends ServiceProvider
{
    public const CONFIG_SECTIONS = [WebhooksSection::class, WebhookStorageSection::class];

    public function register(): void
    {
        LegacyRegistration::schemaComponent($this->app, WebhooksSchemaComponent::class);
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-webhooks.php', 'chatom-webhooks');
        LegacyRegistration::configSections($this->app, ...self::CONFIG_SECTIONS);
        LegacyRegistration::spaceModels($this->app, [...WebhookStorageSection::MODEL_DEFAULTS, ...(array) config('chatom-webhooks.models', [])]);
        LegacyRegistration::outboxConsumer($this->app, WebhookFanout::class);
        LegacyRegistration::purgeMember($this->app, WebhookPurgeGuard::class);
        LegacyRegistration::pruner($this->app, WebhookDeliveryPruner::class);
        LegacyRegistration::doctorSlice($this->app, WebhookBacklogDoctorSlice::class);
        LegacyRegistration::doctorSlice($this->app, WebhookWorkerDoctorSlice::class);
        LegacyRegistration::telemetryLabelValues($this->app, 'failure_class', array_column(SuppressionReason::cases(), 'value'));
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-webhooks.php' => config_path('chatom-webhooks.php')], 'chatom-webhooks-config');
            $this->commands([RelayCommand::class, RedriveCommand::class]);
        }
    }
}
