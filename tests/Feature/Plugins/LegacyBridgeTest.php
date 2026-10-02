<?php

declare(strict_types=1);

use Chatom\Attachments\Legacy\Internal\AttachmentMessageContribution;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\DefinitionsReset;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\LegacyBridge;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Tests\Fixtures\Plugins\Bridge\FirstLegacyProvider;
use Chatom\Tests\Fixtures\Plugins\Bridge\SecondLegacyProvider;
use Chatom\Tests\Fixtures\Plugins\Ops\AuthorizeTouch;

function legacyStage(): StageDefinition
{
    return StageDefinition::make('legacy-fixture.validate')->for('message.send')->in(Phase::Validate)->handledBy(AuthorizeTouch::class);
}

it('rejects two legacy providers that register the same stage as a plugin graph error', function (): void {
    FirstLegacyProvider::register(app(), legacyStage());
    SecondLegacyProvider::register(app(), legacyStage());
    $ids = [LegacyBridge::pluginId(FirstLegacyProvider::class), LegacyBridge::pluginId(SecondLegacyProvider::class)];
    sort($ids);

    expect(fn () => app(DefinitionsLoader::class)->load())
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION stage legacy-fixture.validate ('.implode(', ', $ids).')');
});

it('compiles one legacy provider as a pseudo-plugin of the graph', function (): void {
    FirstLegacyProvider::register(app(), legacyStage());
    app(DefinitionsReset::class)->reset();
    $graph = app(RuntimeDefinitions::class)->plugins;

    expect($graph->order)->toContain(LegacyBridge::pluginId(FirstLegacyProvider::class))
        ->and($graph->stageOwners['legacy-fixture.validate'])->toBe(LegacyBridge::pluginId(FirstLegacyProvider::class))
        ->and(app(RuntimeDefinitions::class)->pipelines->get('message.send')->describe())->toContain(
            'message.send  validate  legacy-fixture.validate  '.AuthorizeTouch::class,
        );
});

it('serves the companion contributions to core consumers from the graph', function (): void {
    $contributions = app(PluginContributions::class);

    expect(array_map(static fn (object $contributor): string => $contributor::class, $contributions->messageContributors()))
        ->toBe([AttachmentMessageContribution::class])
        ->and($contributions->telemetryLabels('failure_class'))->not->toBeEmpty()
        ->and($contributions->healthChecks())->toHaveCount(2)
        ->and(app(RuntimeDefinitions::class)->plugins->capabilityIds())->toContain('attachments');
});

it('reads no LegacyRegistration seam from core code outside the plugin bridge', function (): void {
    $root = dirname(__DIR__, 3).'/packages/core/src';
    $hits = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);

        if ($file->getExtension() === 'php' && ! str_starts_with($path, 'Plugins/') && str_contains((string) file_get_contents($file->getPathname()), 'LegacyRegistration::')) {
            $hits[] = $path;
        }
    }

    expect($hits)->toBe([]);
});
