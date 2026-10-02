<?php

declare(strict_types=1);

use Acme\A\APlugin;
use Acme\A\ValidateStage as AValidateStage;
use Acme\B\BPlugin;
use Acme\B\ValidateStage as BValidateStage;
use Acme\C\CPlugin;
use Acme\X\XPlugin;
use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Configuration\Internal\Services\DefinitionsCache;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\LegacyBridge;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Tests\Unit\Plugins\Support\ChatomNamedPlugin;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
use Chatom\Tests\Unit\Plugins\Support\NeedsArguments;

require_once __DIR__.'/Support/plugins.php';

beforeEach(fn () => FixturePlugin::reset());

/**
 * @param  list<class-string>  $plugins
 * @param  list<string>  $disabled
 * @param  array<string, array<string, list<mixed>>>  $legacy
 */
function graphOf(array $plugins, array $disabled = [], array $legacy = []): CompiledPluginGraph
{
    return (new PluginGraphCompiler)->compile($plugins, $legacy, $disabled, 'fixture');
}

/**
 * @param  list<class-string>  $plugins
 * @param  list<string>  $disabled
 * @return list<string>
 */
function graphProblems(array $plugins, array $disabled = []): array
{
    try {
        graphOf($plugins, $disabled);
    } catch (InvalidPluginGraphException $exception) {
        return $exception->problems();
    }

    return [];
}

function validateStage(string $handler): Closure
{
    return static function (PluginRegistrar $registrar) use ($handler): void {
        $registrar->stage(StageDefinition::make('acme.validate')->for('message.send')->in(Phase::Validate)->handledBy($handler));
    };
}

// §Ex-2 worked examples: one it() per table row.

it('orders a dependency before its dependent regardless of registration order', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b', requires: ['acme.a']));

    expect(graphOf([$b, $a])->order)->toBe(['acme.a', 'acme.b']);
});

it('breaks ties between unrelated plugins by id', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b'));

    expect(graphOf([$b, $a])->order)->toBe(['acme.a', 'acme.b']);
});

it('reports a required plugin that is not registered', function (): void {
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b', requires: ['acme.a']));

    expect(graphProblems([$b]))->toBe(['PLUGIN_REQUIRES_MISSING acme.b → acme.a']);
});

it('reports a required plugin that is disabled', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b', requires: ['acme.a']));

    expect(graphProblems([$a, $b], ['acme.a']))->toBe(['PLUGIN_REQUIRES_DISABLED acme.b → acme.a']);
});

it('compiles without a disabled optional plugin and drops its contributions', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), validateStage(AValidateStage::class));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b', optional: ['acme.a']));

    $graph = graphOf([$a, $b], ['acme.a']);

    expect($graph->order)->toBe(['acme.b'])
        ->and($graph->stages)->toBe([])
        ->and($graph->disabled)->toBe(['acme.a']);
});

it('reports a cycle through requires and present optional edges', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a', optional: ['acme.b']));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b', requires: ['acme.a']));

    expect(graphProblems([$a, $b]))->toBe(['PLUGIN_CYCLE acme.a → acme.b → acme.a']);
});

it('reserves chatom ids for classes in the Chatom namespace', function (): void {
    $x = XPlugin::define(new PluginManifest('chatom.x', 'acme/x'));

    expect(graphProblems([$x]))->toBe(['PLUGIN_RESERVED_ID chatom.x (Acme\\X\\XPlugin)']);
});

it('reports the same stage contributed by two plugins', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), validateStage(AValidateStage::class));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b'), validateStage(BValidateStage::class));

    expect(graphProblems([$a, $b]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION stage acme.validate (acme.a, acme.b)']);
});

it('reports a disabled id that no plugin registers', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'));

    expect(graphProblems([$a], ['acme.nope']))->toBe(['PLUGIN_UNKNOWN_DISABLED acme.nope']);
});

// Determinism, collection and the remaining codes.

it('compiles an identical graph for every registration order', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), validateStage(AValidateStage::class));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b', optional: ['acme.c']), static function (PluginRegistrar $registrar): void {
        $registrar->capability(new CapabilityDefinition('badges'))->telemetryLabels('badge_kind', 'gold', 'silver');
    });
    $c = CPlugin::define(new PluginManifest('acme.c', 'acme/c', requires: ['acme.a']));
    $expected = serialize(graphOf([$a, $b, $c]));

    foreach ([[$c, $b, $a], [$b, $a, $c], [$b, $c, $a]] as $permutation) {
        expect(serialize(graphOf($permutation)))->toBe($expected);
    }
    expect(graphOf([$a, $b, $c])->order)->toBe(['acme.a', 'acme.c', 'acme.b']);
});

it('collects every problem into one sorted exception', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a', requires: ['acme.zz']));
    $x = XPlugin::define(new PluginManifest('chatom.x', 'acme/x'));

    expect(fn () => graphOf([$x, $a], ['acme.nope']))->toThrow(function (InvalidPluginGraphException $exception): void {
        expect($exception->problems())->toBe([
            'PLUGIN_REQUIRES_MISSING acme.a → acme.zz',
            'PLUGIN_RESERVED_ID chatom.x (Acme\\X\\XPlugin)',
            'PLUGIN_UNKNOWN_DISABLED acme.nope',
        ])->and($exception->codes())->toBe(['PLUGIN_REQUIRES_MISSING', 'PLUGIN_RESERVED_ID', 'PLUGIN_UNKNOWN_DISABLED'])
            ->and($exception->errorCode())->toBe('invalid_plugin_graph')
            ->and($exception->getMessage())->toContain('acme.zz');
    });
});

it('reports two classes with one id', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'));
    $b = BPlugin::define(new PluginManifest('acme.a', 'acme/b'));

    expect(graphProblems([$a, $b]))->toBe(['PLUGIN_DUPLICATE_ID acme.a (Acme\\A\\APlugin, Acme\\B\\BPlugin)']);
});

it('keeps contributed classes inside the plugin namespace root or core SPI', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), validateStage(BValidateStage::class));

    expect(graphProblems([$a]))->toBe(['PLUGIN_FOREIGN_NAMESPACE acme.a stage Acme\\B\\ValidateStage is outside Acme\\A\\']);
});

it('prefixes plugin operation ids with the last plugin id segment', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static function (PluginRegistrar $registrar): void {
        $registrar->operation(OperationDefinition::make('other.touch')->command(AValidateStage::class));
    });

    expect(graphProblems([$a]))->toBe(['PLUGIN_FOREIGN_OPERATION acme.a operation other.touch must start with "a."']);
});

it('rejects a plugin capability that redefines a core capability', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $r) => $r->capability(new CapabilityDefinition('reactions')));

    expect(graphProblems([$a]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION capability reactions (core, acme.a)']);
});

it('checks the space connection drivers against the plugin databases', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a', databases: ['pgsql']));
    $graph = graphOf([$a]);

    PluginGraphCompiler::assertDatabases($graph, ['default' => 'pgsql']);
    expect(fn () => PluginGraphCompiler::assertDatabases($graph, ['default' => 'pgsql', 'site' => 'sqlite']))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DATABASE acme.a does not support [sqlite] of space [site]');
});

it('refuses malformed plugins and manifests before compiling', function (): void {
    expect(fn () => graphOf([NeedsArguments::class]))->toThrow(InvalidPluginException::class, 'PLUGIN_CONSTRUCTOR')
        ->and(fn () => graphOf([stdClass::class]))->toThrow(InvalidPluginException::class, 'PLUGIN_NOT_A_PLUGIN')
        ->and(fn () => new PluginManifest('Acme', 'acme'))->toThrow(InvalidPluginException::class, 'PLUGIN_INVALID_ID')
        ->and(fn () => new PluginManifest('acme.a', 'acme/a', requires: ['acme.a']))->toThrow(InvalidPluginException::class, 'PLUGIN_SELF_REFERENCE')
        ->and(fn () => new PluginManifest('acme.a', 'acme/a', requires: ['acme.b'], optional: ['acme.b']))->toThrow(InvalidPluginException::class, 'PLUGIN_REQUIRES_OPTIONAL')
        ->and(fn () => new PluginManifest('acme.a', 'acme/a', databases: ['oracle']))->toThrow(InvalidPluginException::class, 'PLUGIN_INVALID_DATABASE');
});

it('builds the core schema components into every graph and merges contributions in order', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $r) => $r->telemetryLabels('kind', 'x')->capability(new CapabilityDefinition('a_cap', defaultEnabled: true)));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b', requires: ['acme.a']), static fn (PluginRegistrar $r) => $r->telemetryLabels('kind', 'y', 'x'));
    $graph = graphOf([$b, $a]);

    expect($graph->schemaComponents)->toBe([CoreSchemaComponent::class, AuditSchemaComponent::class])
        ->and($graph->telemetryLabels)->toBe(['kind' => ['x', 'y']])
        ->and($graph->capabilityIds())->toBe(['a_cap'])
        ->and($graph->packages)->toBe(['acme.a' => 'acme/a', 'acme.b' => 'acme/b'])
        ->and($graph->key)->toBe('fixture')
        ->and(FixturePlugin::$instances)->toBe([APlugin::class => 1, BPlugin::class => 1]);
});

it('compiles LegacyBridge owners as pseudo-plugins with the same duplicate checks', function (): void {
    $stage = StageDefinition::make('legacy.validate')->for('message.send')->in(Phase::Validate)->handledBy(AValidateStage::class);
    $legacy = [
        'Vendor\\One\\Provider' => ['stages' => [$stage], 'features' => ['legacy_cap'], 'capabilityEvaluators' => []],
        'Vendor\\Two\\Provider' => ['stages' => [$stage]],
    ];

    expect(fn () => graphOf([], legacy: $legacy))->toThrow(function (InvalidPluginGraphException $exception): void {
        $ids = [LegacyBridge::pluginId('Vendor\\One\\Provider'), LegacyBridge::pluginId('Vendor\\Two\\Provider')];
        sort($ids);
        expect($exception->problems())->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION stage legacy.validate ('.implode(', ', $ids).')']);
    });

    $graph = graphOf([], legacy: ['Vendor\\One\\Provider' => $legacy['Vendor\\One\\Provider']]);
    expect($graph->order)->toBe([LegacyBridge::pluginId('Vendor\\One\\Provider')])
        ->and($graph->capabilities)->toEqual([new CapabilityDefinition('legacy_cap', defaultEnabled: true)])
        ->and($graph->packages)->toBe([]);
});

it('reports a plugin whose id collides with a legacy pseudo-plugin id', function (): void {
    $id = LegacyBridge::pluginId('Vendor\\One\\Provider');
    $plugin = ChatomNamedPlugin::define(new PluginManifest($id, 'axiomasoft/chatom'));

    expect(fn () => graphOf([$plugin], legacy: ['Vendor\\One\\Provider' => ['features' => ['x']]]))
        ->toThrow(InvalidPluginGraphException::class, "PLUGIN_DUPLICATE_ID {$id} (".ChatomNamedPlugin::class.', Vendor\\One\\Provider)');
});

it('accepts core SPI classes but not the SPI of another first-party package', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $r) => $r->spaceEntity('acme_thing', 'Thing', Attachment::class));

    expect(graphProblems([$a]))->toBe(['PLUGIN_FOREIGN_NAMESPACE acme.a spaceEntity Chatom\\Attachments\\Models\\Attachment is outside Acme\\A\\']);
})->skip(! class_exists(Attachment::class), 'attachments companion not installed');

it('changes the graph cache key when a plugin class file changes', function (): void {
    $file = sys_get_temp_dir().'/chatom-graph-key-'.bin2hex(random_bytes(4)).'.php';
    $class = 'Acme\\Key\\K'.bin2hex(random_bytes(4));
    file_put_contents($file, '<?php namespace Acme\\Key; final class '.substr($class, 9).' {}');
    require $file;

    try {
        $before = DefinitionsCache::graphKey([$class], [], []);
        file_put_contents($file, '<?php namespace Acme\\Key; final class '.substr($class, 9).' { /* edited */ }');

        expect(DefinitionsCache::graphKey([$class], [], []))->not->toBe($before)
            ->and(DefinitionsCache::graphKey([$class], [], ['acme.x']))->not->toBe(DefinitionsCache::graphKey([$class], [], []));
    } finally {
        unlink($file);
    }
});
