<?php

declare(strict_types=1);

use Acme\A\Actions as AActions;
use Acme\A\APlugin;
use Acme\A\CoreClash;
use Acme\A\ValidateStage as AValidateStage;
use Acme\B\Actions as BActions;
use Acme\B\BPlugin;
use Acme\B\ValidateStage as BValidateStage;
use Acme\C\CPlugin;
use Acme\Native\BaseNativePlugin;
use Acme\Native\DependentNativePlugin;
use Acme\Native\NativeFixturePlugin;
use Acme\Native\NativeHealthCheck;
use Acme\X\XPlugin;
use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Configuration\Internal\Services\DefinitionsCache;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventFamily;
use Chatom\Http\Internal\Contract\EventContractFiles;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Testkit\ContractSchema;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
use Chatom\Tests\Unit\Plugins\Support\NeedsArguments;
use Composer\InstalledVersions;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

require_once __DIR__.'/Support/plugins.php';

beforeEach(function (): void {
    FixturePlugin::reset();
    NativeFixturePlugin::reset();
});

/**
 * @param  list<class-string>  $plugins
 * @param  list<string>  $disabled
 * @param  array<string, array<string, list<mixed>>>  $legacy
 */
function graphOf(array $plugins, array $disabled = []): CompiledPluginGraph
{
    return (new PluginGraphCompiler)->compile($plugins, $disabled, 'fixture');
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

it('registers native plugins in the supplied application and preserves its frozen catalogue', function (): void {
    $current = Container::getInstance();
    try {
        $other = new Application;
        $target = new Application;
        $other->instance('config', new Repository);
        $target->instance('config', new Repository);
        Container::setInstance($other);
        $registrar = new ExtensionRegistrar;
        $registrar->register($other);
        $registrar->register($target);

        BaseNativePlugin::define(new PackmanPluginManifest(id: 'acme.first'));
        Plugins::add($target, BaseNativePlugin::class);
        $inspector = $target->make(PluginInspector::class);

        expect(array_column($inspector->describe(), 'id'))->toBe(['acme.first'])
            ->and($other->make(PluginInspector::class)->describe())->toBe([]);

        DependentNativePlugin::define(new PackmanPluginManifest(id: 'acme.late'));
        Plugins::add($target, DependentNativePlugin::class);

        expect(Plugins::registered($target))->toBe([BaseNativePlugin::class, DependentNativePlugin::class])
            ->and(array_column($inspector->describe(), 'id'))->toBe(['acme.first']);
    } finally {
        Container::setInstance($current);
    }
});

it('orders plugins by id regardless of registration order', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'));
    $b = BPlugin::define(new PluginManifest('acme.b'));

    expect(graphOf([$b, $a])->order)->toBe(['acme.a', 'acme.b']);
});

it('breaks ties between unrelated plugins by id', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'));
    $b = BPlugin::define(new PluginManifest('acme.b'));

    expect(graphOf([$b, $a])->order)->toBe(['acme.a', 'acme.b']);
});

it('compiles without a disabled plugin and drops its contributions', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), validateStage(AValidateStage::class));
    $b = BPlugin::define(new PluginManifest('acme.b'));

    $graph = graphOf([$a, $b], ['acme.a']);

    expect($graph->order)->toBe(['acme.b'])
        ->and($graph->stages)->toBe([])
        ->and($graph->disabled)->toBe(['acme.a']);
});

it('reserves chatom ids for classes in the Chatom namespace', function (): void {
    $x = XPlugin::define(new PluginManifest('chatom.x'));

    expect(graphProblems([$x]))->toBe(['PLUGIN_RESERVED_ID chatom.x (Acme\\X\\XPlugin)']);
});

it('reports the same stage contributed by two plugins', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), validateStage(AValidateStage::class));
    $b = BPlugin::define(new PluginManifest('acme.b'), validateStage(BValidateStage::class));

    expect(graphProblems([$a, $b]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION stage acme.validate (acme.a, acme.b) declarations [Acme\\A\\APlugin::stage[acme.validate]#1, Acme\\B\\BPlugin::stage[acme.validate]#1]']);
});

it('reports a disabled id that no plugin registers', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'));

    expect(graphProblems([$a], ['acme.nope']))->toBe(['PLUGIN_UNKNOWN_DISABLED acme.nope']);
});

// Determinism, collection and the remaining codes.

it('compiles an identical graph for every registration order', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), validateStage(AValidateStage::class));
    $b = BPlugin::define(new PluginManifest('acme.b'), static function (PluginRegistrar $registrar): void {
        $registrar->capability(new CapabilityDefinition('badges'))->telemetryLabels('badge_kind', 'gold', 'silver');
    });
    $c = CPlugin::define(new PluginManifest('acme.c'));
    $expected = serialize(graphOf([$a, $b, $c]));

    foreach ([[$c, $b, $a], [$b, $a, $c], [$b, $c, $a]] as $permutation) {
        expect(serialize(graphOf($permutation)))->toBe($expected);
    }
    expect(graphOf([$a, $b, $c])->order)->toBe(['acme.a', 'acme.b', 'acme.c']);
});

it('collects every problem into one sorted exception', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'));
    $x = XPlugin::define(new PluginManifest('chatom.x'));

    expect(fn () => graphOf([$x, $a], ['acme.nope']))->toThrow(function (InvalidPluginGraphException $exception): void {
        expect($exception->problems())->toBe([
            'PLUGIN_RESERVED_ID chatom.x (Acme\\X\\XPlugin)',
            'PLUGIN_UNKNOWN_DISABLED acme.nope',
        ])->and($exception->codes())->toBe(['PLUGIN_RESERVED_ID', 'PLUGIN_UNKNOWN_DISABLED'])
            ->and($exception->errorCode())->toBe('invalid_plugin_graph')
            ->and($exception->getMessage())->toContain('acme.nope');
    });
});

it('reports two classes with one id', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'));
    $b = BPlugin::define(new PluginManifest('acme.a'));

    expect(graphProblems([$a, $b]))->toBe(['PLUGIN_DUPLICATE_ID acme.a (Acme\\A\\APlugin, Acme\\B\\BPlugin)']);
});

it('keeps contributed classes inside the plugin namespace root or core SPI', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), validateStage(BValidateStage::class));

    expect(graphProblems([$a]))->toBe(['PLUGIN_FOREIGN_NAMESPACE acme.a stage Acme\\B\\ValidateStage is outside Acme\\A\\']);
});

it('prefixes plugin operation ids with the last plugin id segment', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), static function (PluginRegistrar $registrar): void {
        $registrar->operation(OperationDefinition::make('other.touch')->command(AValidateStage::class));
    });

    expect(graphProblems([$a]))->toBe(['PLUGIN_FOREIGN_OPERATION acme.a operation other.touch must start with "a." or "acme.a."']);
});

it('accepts a complete owner prefix and rejects a sibling masquerading as that owner', function (): void {
    foreach (['a.touch', 'acme.a.touch'] as $operation) {
        $a = APlugin::define(new PluginManifest('acme.a'), static function (PluginRegistrar $r) use ($operation): void {
            $r->operation(OperationDefinition::make($operation)->command(AValidateStage::class));
            foreach ([Phase::Authorize, Phase::Reauthorize, Phase::Persist] as $phase) {
                $r->stage(StageDefinition::make('a.'.$phase->value)->for($operation)->in($phase)->handledBy(AValidateStage::class));
            }
        });
        expect(graphProblems([$a]))->toBe([]);
    }
    $a = APlugin::define(new PluginManifest('acme.a'), static function (PluginRegistrar $r): void {
        $r->operation(OperationDefinition::make('acme.ab.touch')->command(AValidateStage::class));
    });
    expect(implode("\n", graphProblems([$a])))->toContain('PLUGIN_FOREIGN_OPERATION');
});

it('limits short operation prefixes to segment verb while retaining complete owner prefixes', function (string $owner, string $operation, bool $foreign): void {
    $plugin = APlugin::define(new PluginManifest($owner), static function (PluginRegistrar $registrar) use ($operation): void {
        $registrar->operation(OperationDefinition::make($operation)->command(AValidateStage::class));
        foreach ([Phase::Authorize, Phase::Reauthorize, Phase::Persist] as $phase) {
            $registrar->stage(StageDefinition::make('acme.'.$phase->value)->for($operation)->in($phase)->handledBy(AValidateStage::class));
        }
    });

    expect(graphProblems([$plugin]))->toBe($foreign
        ? ['PLUGIN_FOREIGN_OPERATION vendor.acme operation acme.badge.award must start with "acme." or "vendor.acme."']
        : []);
})->with([
    'legacy short ID' => ['vendor.acme', 'acme.award', false],
    'complete owner ID' => ['vendor.acme', 'vendor.acme.award', false],
    'actual badge owner' => ['acme.badge', 'acme.badge.award', false],
    'foreign complete ID through short prefix' => ['vendor.acme', 'acme.badge.award', true],
]);

it('rejects a plugin capability that redefines a core capability', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $r) => $r->capability(new CapabilityDefinition('reactions')));

    expect(graphProblems([$a]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION capability reactions (core, acme.a) declarations [core reserved capability reactions, Acme\\A\\APlugin::capability[reactions]#1]']);
});

it('compiles the channel actions a plugin registers as grant keys it owns', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $r) => $r->channelActions(AActions::class));

    expect(graphOf([$a])->channelActions)->toBe(['approve' => 'acme.a']);
});

it('rejects a channel action that repeats a core action or another plugin action', function (): void {
    $clash = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $r) => $r->channelActions(CoreClash::class));

    expect(graphProblems([$clash]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION channel action send_message (core, acme.a) declarations [core reserved channel action send_message, Acme\\A\\APlugin::channel action[send_message]#1]']);

    $a = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $r) => $r->channelActions(AActions::class));
    $b = BPlugin::define(new PluginManifest('acme.b'), static fn (PluginRegistrar $r) => $r->channelActions(BActions::class));

    expect(graphProblems([$a, $b]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION channel action approve (acme.a, acme.b) declarations [Acme\\A\\APlugin::channel action[approve]#1, Acme\\B\\BPlugin::channel action[approve]#1]']);
});

it('rejects channel actions that are not a GrantableAction enum', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $r) => $r->channelActions(AValidateStage::class));

    expect(graphProblems([$a]))->toBe(['PLUGIN_INVALID_CONTRIBUTION acme.a channelActions Acme\\A\\ValidateStage is not a Chatom\\Channels\\Contracts\\GrantableAction']);
});

it('checks the space connection drivers against the plugin databases', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', databases: ['pgsql']));
    $graph = graphOf([$a]);

    PluginGraphCompiler::assertDatabases($graph, ['default' => 'pgsql']);
    expect(fn () => PluginGraphCompiler::assertDatabases($graph, ['default' => 'pgsql', 'site' => 'sqlite']))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DATABASE acme.a does not support [sqlite] of space [site]');
});

it('refuses malformed plugins and manifests before compiling', function (): void {
    expect(fn () => graphOf([NeedsArguments::class]))->toThrow(InvalidPluginException::class, 'PLUGIN_CONSTRUCTOR')
        ->and(fn () => graphOf([stdClass::class]))->toThrow(InvalidPluginException::class, 'PLUGIN_NOT_A_PLUGIN')
        ->and(fn () => new PluginManifest('Acme'))->toThrow(InvalidPluginException::class, 'PLUGIN_INVALID_ID')
        ->and(fn () => new PluginManifest('acme.a', resourceRoot: 'relative/resources'))->toThrow(InvalidPluginException::class, 'PLUGIN_INVALID_RESOURCE_ROOT')
        ->and(fn () => new PluginManifest('acme.a', databases: ['mariadb']))->toThrow(InvalidPluginException::class, 'PLUGIN_INVALID_DATABASE')
        ->and(fn () => new PluginManifest('acme.a', databases: ['oracle']))->toThrow(InvalidPluginException::class, 'PLUGIN_INVALID_DATABASE');
});

it('builds the core schema components into every graph and merges contributions in order', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $r) => $r->telemetryLabels('kind', 'x')->capability(new CapabilityDefinition('a_cap', defaultEnabled: true)));
    $b = BPlugin::define(new PluginManifest('acme.b'), static fn (PluginRegistrar $r) => $r->telemetryLabels('kind', 'y'));
    $graph = graphOf([$b, $a]);

    expect($graph->schemaComponents)->toBe([CoreSchemaComponent::class, AuditSchemaComponent::class, RegistrySchemaComponent::class])
        ->and($graph->telemetryLabels)->toBe(['kind' => ['x', 'y']])
        ->and($graph->capabilityIds())->toBe(['a_cap'])
        ->and($graph->resourceRoots)->toBe(['acme.a' => null, 'acme.b' => null])
        ->and($graph->key)->toBe('fixture')
        ->and(FixturePlugin::$instances)->toBe([APlugin::class => 1, BPlugin::class => 1]);
});

it('accepts core SPI classes but not the SPI of another first-party package', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $r) => $r->spaceEntity('acme_thing', 'Thing', Attachment::class));

    expect(graphProblems([$a]))->toBe(['PLUGIN_FOREIGN_NAMESPACE acme.a spaceEntity Chatom\\Attachments\\Models\\Attachment is outside Acme\\A\\']);
})->skip(! class_exists(Attachment::class), 'attachments companion not installed');

it('changes the graph cache key when a plugin class file changes', function (): void {
    $file = sys_get_temp_dir().'/chatom-graph-key-'.bin2hex(random_bytes(4)).'.php';
    $class = 'Acme\\Key\\K'.bin2hex(random_bytes(4));
    file_put_contents($file, '<?php namespace Acme\\Key; final class '.substr($class, 9).' {}');
    require $file;

    try {
        $before = DefinitionsCache::graphKey([$class], []);
        $raw = InstalledVersions::getAllRawData();
        $reloaded = $raw;
        $reloaded[0]['root']['reference'] = 'deadbeef'.bin2hex(random_bytes(8));
        $reloaded[0]['versions'][$reloaded[0]['root']['name']]['reference'] = $reloaded[0]['root']['reference'];

        try {
            InstalledVersions::reload($reloaded[0]);
            expect(DefinitionsCache::graphKey([$class], []))->toBe($before);
        } finally {
            InstalledVersions::reload($raw[0]);
        }

        file_put_contents($file, '<?php namespace Acme\\Key; final class '.substr($class, 9).' { /* edited */ }');

        expect(DefinitionsCache::graphKey([$class], []))->not->toBe($before)
            ->and(DefinitionsCache::graphKey([$class], ['acme.x']))->not->toBe(DefinitionsCache::graphKey([$class], []));
    } finally {
        unlink($file);
    }
});

it('rejects foreign event prefixes missing package schemas and schema path escapes', function (): void {
    foreach ([['message.created', 'acme.a', 'message.created'], ['acme.a.created', 'core', 'acme.a.created'], ['acme.a.created', 'acme.a', '../events/acme.a.created'], ['acme.a.created', 'acme.a', 'acme.a.created']] as [$wire, $owner, $schema]) {
        $plugin = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $registrar) => $registrar->eventFamily(new EventFamily(
            'acme.a.created', $wire, EventKind::DomainFact, EventAudience::Shared,
            $schema, 'message', 'snapshot', owner: $owner,
        )));
        expect(fn () => graphOf([$plugin]))->toThrow(InvalidPluginGraphException::class, 'eventFamily');
    }
});

it('resolves a plugin schema through the resource root of its compiled owner', function (): void {
    $directory = sys_get_temp_dir().'/chatom-event-owner-'.bin2hex(random_bytes(8));
    mkdir($directory.'/resources/contracts/events', 0777, true);
    $file = $directory.'/resources/contracts/events/acme.a.created.json';
    file_put_contents($file, json_encode(['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$id' => 'urn:chatom:schema:acme.a:events/acme.a.created', 'type' => 'object', 'properties' => ['id' => ['type' => 'string']]], JSON_THROW_ON_ERROR));

    try {
        $family = new EventFamily('acme.a.created', 'acme.a.created', EventKind::DomainFact, EventAudience::Shared, 'acme.a.created', 'message', 'snapshot', owner: 'acme.a');
        $plugin = APlugin::define(new PluginManifest('acme.a', resourceRoot: $directory.'/resources'), static fn (PluginRegistrar $registrar) => $registrar->eventFamily($family));
        $graph = graphOf([$plugin]);
        expect($graph->eventFamilies)->toBe([$family]);
        $container = new Container;
        $container->instance(PluginContributions::class, new class($graph)
        {
            public function __construct(private readonly CompiledPluginGraph $compiled) {}

            public function graph(): CompiledPluginGraph
            {
                return $this->compiled;
            }
        });
        $previous = Container::getInstance();
        Container::setInstance($container);

        try {
            expect(EventContractFiles::schema($family))->toBe($file);
            ContractSchema::assertFile($file, ['id' => '1']);
        } finally {
            Container::setInstance($previous);
        }
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('enforces PluginManifest requires dependencies for missing, disabled, cyclic, and topological ordering', function (): void {
    $missingDep = DependentNativePlugin::define(new PackmanPluginManifest(
        id: 'acme.dependent',
        requires: ['acme.missing'],
    ));
    expect(graphProblems([$missingDep]))->toBe(['PLUGIN_MISSING_DEPENDENCY acme.dependent requires acme.missing']);

    $base = BaseNativePlugin::define(new PackmanPluginManifest(id: 'acme.zbase'));
    $dependent = DependentNativePlugin::define(new PackmanPluginManifest(
        id: 'acme.adependent',
        requires: ['acme.zbase'],
    ));

    expect(graphProblems([$base, $dependent], ['acme.zbase']))
        ->toBe(['PLUGIN_DISABLED_DEPENDENCY acme.adependent requires disabled acme.zbase']);

    $ordered = graphOf([$dependent, $base]);
    expect($ordered->order)->toBe(['acme.zbase', 'acme.adependent']);

    $cycleA = BaseNativePlugin::define(new PackmanPluginManifest(id: 'acme.cycle-a', requires: ['acme.cycle-b']));
    $cycleB = DependentNativePlugin::define(new PackmanPluginManifest(id: 'acme.cycle-b', requires: ['acme.cycle-a']));
    expect(graphProblems([$cycleA, $cycleB]))->toBe(['PLUGIN_DEPENDENCY_CYCLE acme.cycle-a, acme.cycle-b']);
});

it('honors native ExtensionPlugin::register() slot contributions and Packman HealthCheck contracts', function (): void {
    $native = DependentNativePlugin::define(
        new PackmanPluginManifest(id: 'acme.native', requires: ['chatom.core']),
        static function (PackmanPluginRegistrar $registrar): void {
            $registrar->contributeSlot(
                PackmanHealthCheck::class,
                'acme.native.health',
                NativeHealthCheck::class,
                key: 'acme.native.health',
            );
        },
    );

    $graph = graphOf([$native]);

    expect($graph->order)->toBe(['acme.native'])
        ->and($graph->healthChecks)->toContain(NativeHealthCheck::class)
        ->and($graph->identities['healthChecks']['acme.native.health'])->toBe([
            'owner' => 'acme.native',
            'handler' => NativeHealthCheck::class,
            'fields' => [],
        ]);
});
