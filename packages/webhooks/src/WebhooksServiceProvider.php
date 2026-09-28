<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Plugins\LegacyRegistration;
use Chatom\Webhooks\Contracts\DnsResolver;
use Chatom\Webhooks\Enums\SuppressionReason;
use Chatom\Webhooks\Internal\Console\RedriveCommand;
use Chatom\Webhooks\Internal\Console\RelayCommand;
use Chatom\Webhooks\Internal\Services\SystemDnsResolver;
use Chatom\Webhooks\Internal\Services\WebhookFanout;
use Chatom\Webhooks\Legacy\WebhookBacklogDoctorSlice;
use Chatom\Webhooks\Legacy\WebhookDeliveryPruner;
use Chatom\Webhooks\Legacy\WebhookPurgeGuard;
use Chatom\Webhooks\Legacy\WebhookSpaceSchema;
use Chatom\Webhooks\Legacy\WebhookWorkerDoctorSlice;
use Illuminate\Support\ServiceProvider;

final class WebhooksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-webhooks.php', 'chatom-webhooks');
        LegacyRegistration::spaceTables($this->app, (array) config('chatom-webhooks.table_names'));
        LegacyRegistration::spaceModels($this->app, (array) config('chatom-webhooks.models'));
        LegacyRegistration::outboxConsumer($this->app, WebhookFanout::class);
        LegacyRegistration::purgeParticipant($this->app, WebhookPurgeGuard::class);
        LegacyRegistration::pruner($this->app, WebhookDeliveryPruner::class);
        LegacyRegistration::doctorSlice($this->app, WebhookBacklogDoctorSlice::class);
        LegacyRegistration::doctorSlice($this->app, WebhookWorkerDoctorSlice::class);
        LegacyRegistration::spaceSchema($this->app, WebhookSpaceSchema::class);
        LegacyRegistration::telemetryLabelValues($this->app, 'failure_class', array_column(SuppressionReason::cases(), 'value'));
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([RelayCommand::class, RedriveCommand::class]);
            $this->publishes([__DIR__.'/../database/migrations' => $this->app->databasePath('migrations')], 'chatom-webhooks-migrations');
        }
    }
}
