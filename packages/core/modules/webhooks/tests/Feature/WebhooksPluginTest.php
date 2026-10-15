<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Plugins;
use Chatom\Webhooks\Internal\Console\RedriveCommand;
use Chatom\Webhooks\Internal\Console\RetryDeliveriesCommand;
use Chatom\Webhooks\Internal\Plugin\WebhookBacklogDoctorSlice;
use Chatom\Webhooks\Internal\Plugin\WebhookDeliveryPruner;
use Chatom\Webhooks\Internal\Plugin\WebhookPurgeGuard;
use Chatom\Webhooks\Internal\Plugin\WebhookWorkerDoctorSlice;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Chatom\Webhooks\Internal\Sections\WebhookStorageSection;
use Chatom\Webhooks\Internal\Services\WebhookFanout;
use Chatom\Webhooks\WebhooksPlugin;

it('compiles webhook storage and lifecycle contributions into a cacheable plugin graph', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;
    $codec = new DefinitionsCodec;

    expect(Plugins::registered(app()))->toContain(WebhooksPlugin::class)
        ->and($graph->schemaOwners[WebhooksSchemaComponent::class])->toBe(WebhooksPlugin::ID)
        ->and($graph->models)->toMatchArray(WebhookStorageSection::MODEL_DEFAULTS)
        ->and($graph->spaceEntities['webhook_endpoint'])->toBe(['WebhookEndpoint', WebhookStorageSection::MODEL_DEFAULTS['webhook_endpoint']])
        ->and($graph->spaceEntities['webhook_delivery'])->toBe(['WebhookDelivery', WebhookStorageSection::MODEL_DEFAULTS['webhook_delivery']])
        ->and($graph->outboxConsumers)->toContain(WebhookFanout::class)
        ->and($graph->purgeMembers)->toContain(WebhookPurgeGuard::class)
        ->and($graph->pruners)->toContain(WebhookDeliveryPruner::class)
        ->and($graph->healthChecks)->toContain(WebhookBacklogDoctorSlice::class, WebhookWorkerDoctorSlice::class)
        ->and($graph->telemetryLabels['failure_class'])->not->toBeEmpty()
        ->and($graph->commands)->toContain(RetryDeliveriesCommand::class, RedriveCommand::class)
        ->and($codec->decode($codec->encode($graph)))->toEqual($graph);
});

it('removes webhook schema and lifecycle contributions when the plugin is disabled', function (): void {
    $definitions = app(DefinitionsLoader::class)->compileWith(['chatom.modules' => [], 'chatom.plugins.disabled' => [WebhooksPlugin::ID]]);

    expect($definitions->plugins->order)->not->toContain(WebhooksPlugin::ID)
        ->and($definitions->plugins->schemaComponents)->not->toContain(WebhooksSchemaComponent::class)
        ->and($definitions->plugins->outboxConsumers)->not->toContain(WebhookFanout::class)
        ->and($definitions->plugins->spaceEntities)->not->toHaveKeys(['webhook_endpoint', 'webhook_delivery'])
        ->and(array_keys($definitions->compiledSchema->components))->not->toContain('webhooks');
});
