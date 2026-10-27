<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Console\DisableEndpointCommand;
use Chatom\Webhooks\Internal\Console\EgressProfileCommand;
use Chatom\Webhooks\Internal\Console\ListEndpointsCommand;
use Chatom\Webhooks\Internal\Console\RedriveCommand;
use Chatom\Webhooks\Internal\Console\RegisterEndpointCommand;
use Chatom\Webhooks\Internal\Console\RetryDeliveriesCommand;
use Chatom\Webhooks\Internal\Console\RotateEndpointCommand;
use Chatom\Webhooks\Internal\Console\ShowEndpointCommand;
use Chatom\Webhooks\Internal\Plugin\WebhookBacklogDoctorSlice;
use Chatom\Webhooks\Internal\Plugin\WebhookDeliveryPruner;
use Chatom\Webhooks\Internal\Plugin\WebhookPurgeGuard;
use Chatom\Webhooks\Internal\Plugin\WebhookWorkerDoctorSlice;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Chatom\Webhooks\Internal\Sections\EgressProfilesSection;
use Chatom\Webhooks\Internal\Sections\WebhooksSection;
use Chatom\Webhooks\Internal\Sections\WebhookStorageSection;
use Chatom\Webhooks\Internal\Services\EgressProfileDoctorSlice;
use Chatom\Webhooks\Internal\Services\WebhookFanout;

/** Webhook schema, durable fanout, retention, diagnostics and bounded telemetry labels. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class WebhooksPlugin implements Plugin
{
    public const string ID = 'chatom.webhooks';

    public const array CONFIG_SECTIONS = [WebhooksSection::class, WebhookStorageSection::class, EgressProfilesSection::class];

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(...self::CONFIG_SECTIONS)
            ->schema(WebhooksSchemaComponent::class)
            ->capability(new CapabilityDefinition('webhooks', defaultEnabled: true))
            ->spaceEntity('webhook_endpoint', 'WebhookEndpoint', WebhookStorageSection::MODEL_DEFAULTS['webhook_endpoint'])
            ->spaceEntity('webhook_delivery', 'WebhookDelivery', WebhookStorageSection::MODEL_DEFAULTS['webhook_delivery'])
            ->outboxConsumer(WebhookFanout::class)
            ->purgeParticipant(WebhookPurgeGuard::class)
            ->pruner(WebhookDeliveryPruner::class)
            ->healthCheck(WebhookBacklogDoctorSlice::class)
            ->healthCheck(WebhookWorkerDoctorSlice::class)
            ->healthCheck(EgressProfileDoctorSlice::class)
            ->telemetryLabels('failure_class', ...array_column(SuppressionReason::cases(), 'value'))
            ->commands(
                RetryDeliveriesCommand::class,
                RedriveCommand::class,
                EgressProfileCommand::class,
                RegisterEndpointCommand::class,
                ListEndpointsCommand::class,
                ShowEndpointCommand::class,
                RotateEndpointCommand::class,
                DisableEndpointCommand::class,
            );
    }
}
