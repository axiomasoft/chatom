<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Internal\Drivers\FlysystemDriverFactory;
use Chatom\Attachments\Internal\Models\DefaultAttachment;
use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Plugins;
use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Support\Facades\Artisan;

final class HostProofAttachment extends Attachment {}

it('keeps the host attachment model ahead of the plugin default in the resolved default space', function (): void {
    ChatomConfig::set('chatom.models.attachment', HostProofAttachment::class);

    expect(app(StorageSettings::class)->model('attachment'))->toBe(HostProofAttachment::class)
        ->and(app(RuntimeDefinitions::class)->spaces->default()->model('attachment'))->toBe(HostProofAttachment::class)
        ->and(app(RuntimeDefinitions::class)->plugins->models['attachment'])->toBe(DefaultAttachment::class);
});

it('registers the attachments plugin and compiles every contribution into the graph', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;

    expect(Plugins::registered(app()))->toContain(AttachmentsPlugin::class)
        ->and($graph->order)->toContain(AttachmentsPlugin::ID)
        ->and($graph->resourceRoot(AttachmentsPlugin::ID))->toBe(dirname(__DIR__, 6).'/packages/attachments/resources')
        ->and($graph->capability('attachments')?->defaultEnabled)->toBeTrue()
        ->and($graph->capability('attachments')?->diagnosticCode)->toBe('CAP-ATT-001')
        ->and($graph->driver('storage', 'flysystem'))->toBe(FlysystemDriverFactory::class)
        ->and($graph->driverDefaults['storage'])->toBe('flysystem')
        ->and($graph->models['attachment'])->toBe(DefaultAttachment::class)
        ->and($graph->nodes['chatom.image']->storage)->toBe(NodeStorage::External)
        ->and($graph->nodeOwners['chatom.image'])->toBe(AttachmentsPlugin::ID)
        ->and($graph->stageOwners['attachments.validate'])->toBe(AttachmentsPlugin::ID)
        ->and($graph->stageOwners['attachments.persist'])->toBe(AttachmentsPlugin::ID)
        ->and(array_values(array_filter($graph->routeGroups, static fn ($group): bool => $group->owner === AttachmentsPlugin::ID)))->toHaveCount(1)
        ->and($graph->commands)->toHaveCount(1);
});

it('resolves the flysystem storage driver from the graph factory', function (): void {
    expect(app(ChatManager::class)->storageDriver('flysystem'))->toBeInstanceOf(StorageDriver::class);
});

it('serves the upload route and the sweep command from the plugin graph', function (): void {
    expect(route('chatom.channels.attachments', ['channel' => 'x']))->toContain('/channels/x/attachments')
        ->and(array_keys(Artisan::all()))->toContain('chatom:attachments:sweep');
});

it('places attachment stages around their mandatory core anchors', function (): void {
    $graph = app(RuntimeDefinitions::class)->pipelines->get('message.send')->describe();
    $ids = array_map(static fn (string $line): string => preg_split('/\s+/', trim($line))[2], $graph);
    expect(array_search('core.parse-mentions', $ids, true))->toBeLessThan(array_search('attachments.validate', $ids, true))
        ->and(array_search('attachments.validate', $ids, true))->toBeLessThan(array_search('core.content-filters', $ids, true))
        ->and(array_search('core.persist-mentions', $ids, true))->toBeLessThan(array_search('attachments.persist', $ids, true))
        ->and(array_search('attachments.persist', $ids, true))->toBeLessThan(array_search('core.attach-nodes', $ids, true));
});

it('rejects a missing core anchor when compiling a contribution', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.invalid')->for('message.send')->in(Phase::Validate)
        ->after('core.missing')->handledBy(ValidateAttachments::class));
    ChatomConfig::override([]);
    expect(fn () => app(RuntimeDefinitions::class))->toThrow(InvalidPluginGraphException::class);
});
