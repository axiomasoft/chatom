<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\PrunerDefinition;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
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
            ->configDefinitions(new ConfigSectionDefinition('chatom-webhooks', WebhooksSection::class), new ConfigSectionDefinition('chatom-webhooks.storage', WebhookStorageSection::class, readKey: 'chatom-webhooks'), new ConfigSectionDefinition('chatom-webhooks.egress', EgressProfilesSection::class))
            ->schemaDefinition(new SchemaDefinition('webhooks', WebhooksSchemaComponent::class))
            ->capability(new CapabilityDefinition('webhooks', defaultEnabled: true))
            ->spaceEntity('webhook_endpoint', 'WebhookEndpoint', WebhookStorageSection::MODEL_DEFAULTS['webhook_endpoint'])
            ->spaceEntity('webhook_delivery', 'WebhookDelivery', WebhookStorageSection::MODEL_DEFAULTS['webhook_delivery'])
            ->outboxConsumerDefinition(new OutboxConsumerDefinition('webhooks', WebhookFanout::class))
            ->purgeMemberDefinition(new PurgeMemberDefinition('chatom.webhooks.purge', WebhookPurgeGuard::class))
            ->prunerDefinition(new PrunerDefinition('chatom.webhooks.deliveries', WebhookDeliveryPruner::class))
            ->healthCheckDefinition(new HealthCheckDefinition('DOC-BACKLOG', WebhookBacklogDoctorSlice::class))
            ->healthCheckDefinition(new HealthCheckDefinition('chatom.webhooks.worker', WebhookWorkerDoctorSlice::class))
            ->healthCheckDefinition(new HealthCheckDefinition('DOC-EGRESS', EgressProfileDoctorSlice::class))
            ->telemetryLabels('failure_class', ...array_column(SuppressionReason::cases(), 'value'))
            ->commandDefinitions(new CommandDefinition('chatom:webhooks:retry', RetryDeliveriesCommand::class), new CommandDefinition('chatom:webhooks:redrive', RedriveCommand::class), new CommandDefinition('chatom:webhooks:egress-profile', EgressProfileCommand::class), new CommandDefinition('chatom:webhooks:register', RegisterEndpointCommand::class), new CommandDefinition('chatom:webhooks:list', ListEndpointsCommand::class), new CommandDefinition('chatom:webhooks:show', ShowEndpointCommand::class), new CommandDefinition('chatom:webhooks:rotate', RotateEndpointCommand::class), new CommandDefinition('chatom:webhooks:disable', DisableEndpointCommand::class));
    }
}
