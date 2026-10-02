<?php

declare(strict_types=1);

use Acme\A\APlugin;
use Acme\A\BadgeSchema;
use Acme\A\CodecNeedsArguments;
use Acme\A\NodeHandler;
use Acme\A\NodePayload;
use Acme\A\NotACodec;
use Acme\A\NotAHandler;
use Acme\A\NotAnUpgrader;
use Acme\A\OkCodec;
use Acme\A\StateModel;
use Acme\A\Up1;
use Acme\A\Up2;
use Acme\A\Up3;
use Acme\A\UpgraderNeedsArguments;
use Acme\B\BPlugin;
use Acme\B\ForeignCodec;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Internal\LinkCardCodec;
use Chatom\Documents\NodeDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;

require_once __DIR__.'/../Plugins/Support/plugins.php';
require_once __DIR__.'/Support/nodes.php';

beforeEach(fn () => FixturePlugin::reset());

/** @param  list<NodeDefinition>  $nodes */
function nodePlugin(array $nodes, string $schema = ''): string
{
    return APlugin::define(new PluginManifest('acme.a', 'acme/a'), static function (PluginRegistrar $registrar) use ($nodes, $schema): void {
        foreach ($nodes as $node) {
            $registrar->node($node);
        }

        if ($schema !== '') {
            $registrar->schema($schema);
        }
    });
}

/** @param  list<class-string>  $plugins */
function nodeGraphOf(array $plugins, array $disabled = [], array $legacy = []): CompiledPluginGraph
{
    return (new PluginGraphCompiler)->compile($plugins, $legacy, $disabled, 'fixture');
}

/**
 * @param  list<class-string>  $plugins
 * @return list<string>
 */
function nodeProblems(array $plugins): array
{
    try {
        nodeGraphOf($plugins);
    } catch (InvalidPluginGraphException $exception) {
        return $exception->problems();
    }

    return [];
}

it('puts the built-in link card first and then the nodes of every enabled plugin', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->codec(OkCodec::class)]);
    $graph = nodeGraphOf([$a]);

    expect(array_keys($graph->nodes))->toBe(['chatom.link-card', 'acme.badge'])
        ->and($graph->nodes['chatom.link-card']->codec)->toBe(LinkCardCodec::class)
        ->and($graph->nodeOwners)->toBe(['chatom.link-card' => 'core', 'acme.badge' => 'acme.a']);
});

it('reports NODE_UPGRADE_CHAIN for a version without one upgrader per past version', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->version(3)->upgraders(Up1::class)]);

    expect(nodeProblems([$a]))->toBe(['NODE_UPGRADE_CHAIN acme.a node acme.badge version 3 needs 2 upgraders (one per past version), got 1']);
});

it('reports NODE_UPGRADE_CHAIN for a skipped step', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->version(3)->upgraders(Up1::class, Up3::class)]);

    expect(nodeProblems([$a]))->toBe(['NODE_UPGRADE_CHAIN acme.a node acme.badge upgrader Acme\\A\\Up3 at position 2 upgrades from version 3, expected 2']);
});

it('reports NODE_UPGRADE_CHAIN for a duplicated step', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->version(3)->upgraders(Up1::class, Up1::class)]);

    expect(nodeProblems([$a]))->toBe(['NODE_UPGRADE_CHAIN acme.a node acme.badge upgrader Acme\\A\\Up1 at position 2 upgrades from version 1, expected 2']);
});

it('reports NODE_UPGRADE_CHAIN for an upgrader that is not a NodeUpgrader or needs constructor arguments', function (): void {
    $a = nodePlugin([
        NodeDefinition::make('acme.x')->version(2)->upgraders(NotAnUpgrader::class),
        NodeDefinition::make('acme.y')->version(2)->upgraders(UpgraderNeedsArguments::class),
    ]);

    expect(nodeProblems([$a]))->toBe([
        'NODE_UPGRADE_CHAIN acme.a node acme.x upgrader Acme\\A\\NotAnUpgrader is not a Chatom\\Documents\\Contracts\\NodeUpgrader',
        'NODE_UPGRADE_CHAIN acme.a node acme.y upgrader Acme\\A\\UpgraderNeedsArguments must be instantiable without arguments',
    ]);
});

it('accepts a complete chain of one upgrader per past version', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->version(3)->codec(OkCodec::class)->upgraders(Up1::class, Up2::class)]);

    expect(nodeProblems([$a]))->toBe([])
        ->and(nodeGraphOf([$a])->nodes['acme.badge']->upgraders)->toBe([Up1::class, Up2::class]);
});

it('reports NODE_CHILD_STATE for child state without a state model and a schema component id', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->storage(NodeStorage::ChildState)]);

    expect(nodeProblems([$a]))->toBe([
        'NODE_CHILD_STATE acme.a node acme.badge child_state storage requires a stateModel that is an Eloquent model',
        'NODE_CHILD_STATE acme.a node acme.badge child_state storage requires the schemaComponent id of a schema component of the same plugin',
    ]);
});

it('reports NODE_CHILD_STATE for a state model that is not an Eloquent model', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->storage(NodeStorage::ChildState, NotACodec::class, 'badge')], BadgeSchema::class);

    expect(nodeProblems([$a]))->toBe(['NODE_CHILD_STATE acme.a node acme.badge child_state storage requires a stateModel that is an Eloquent model']);
});

it('reports NODE_CHILD_STATE for a state model on a storage that has no child table', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->storage(NodeStorage::Inline, StateModel::class, 'badge')]);

    expect(nodeProblems([$a]))->toBe(['NODE_CHILD_STATE acme.a node acme.badge storage inline must not declare a stateModel or schemaComponent']);
});

it('reports NODE_CHILD_STATE for a schema component id the plugin does not register', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->storage(NodeStorage::ChildState, StateModel::class, 'ghost')], BadgeSchema::class);
    $graph = nodeGraphOf([$a]);
    $components = [new CoreSchemaComponent, new AuditSchemaComponent, new BadgeSchema];

    expect(fn () => PluginGraphCompiler::assertNodeSchemas($graph, $components))->toThrow(
        InvalidPluginGraphException::class,
        'NODE_CHILD_STATE acme.a node acme.badge schemaComponent [ghost] is not a schema component of the plugin (it has: badge)',
    );
});

it('accepts a child state node whose schema component id belongs to its plugin', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->storage(NodeStorage::ChildState, StateModel::class, 'badge')], BadgeSchema::class);
    $graph = nodeGraphOf([$a]);

    PluginGraphCompiler::assertNodeSchemas($graph, [new CoreSchemaComponent, new AuditSchemaComponent, new BadgeSchema]);

    expect($graph->nodes['acme.badge']->usesChildState())->toBeTrue()
        ->and($graph->schemaOwners)->toBe([BadgeSchema::class => 'acme.a']);
});

it('reports NODE_CHILD_STATE for child state above version 1 or with upgraders, because child rows are not upgraded', function (): void {
    $a = nodePlugin([
        NodeDefinition::make('acme.badge')->version(2)->upgraders(Up1::class)->storage(NodeStorage::ChildState, StateModel::class, 'badge'),
    ], BadgeSchema::class);

    expect(nodeProblems([$a]))->toBe(['NODE_CHILD_STATE acme.a node acme.badge child_state storage must stay at version 1 without upgraders: stored child rows are not upgraded']);
});

it('reports a slug declared twice by one plugin instead of keeping the first silently', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge'), NodeDefinition::make('acme.badge')->version(2)->upgraders(Up1::class)]);

    expect(nodeProblems([$a]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION node acme.badge (acme.a, acme.a)']);
});

it('reports NODE_HANDLER for a handler that is not an ExtensionHandler', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->interactive(NotAHandler::class)]);

    expect(nodeProblems([$a]))->toBe(['NODE_HANDLER acme.a node acme.badge handler Acme\\A\\NotAHandler is not a Chatom\\Documents\\Contracts\\ExtensionHandler']);
});

it('accepts an interactive node with an ExtensionHandler', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->interactive(NodeHandler::class)->storage(NodeStorage::ChildState, StateModel::class, 'badge')], BadgeSchema::class);

    expect(nodeProblems([$a]))->toBe([])
        ->and(nodeGraphOf([$a])->nodes['acme.badge']->isInteractive())->toBeTrue();
});

it('reports a slug contributed by two plugins', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')]);
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b'), static function (PluginRegistrar $registrar): void {
        $registrar->node(NodeDefinition::make('acme.badge'));
    });

    expect(nodeProblems([$a, $b]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION node acme.badge (acme.a, acme.b)']);
});

it('reports a slug that collides with a built-in node', function (): void {
    $a = nodePlugin([NodeDefinition::make('chatom.link-card')]);

    expect(nodeProblems([$a]))->toBe(['PLUGIN_DUPLICATE_CONTRIBUTION node chatom.link-card (core, acme.a)']);
});

it('reports a malformed slug, a version below one and a codec that is not usable', function (): void {
    $a = nodePlugin([
        NodeDefinition::make('Bad Slug'),
        NodeDefinition::make('acme.zero')->version(0),
        NodeDefinition::make('acme.codec')->codec(NotACodec::class),
        NodeDefinition::make('acme.args')->codec(CodecNeedsArguments::class),
        NodeDefinition::make('acme.foreign')->codec(ForeignCodec::class),
    ]);

    expect(nodeProblems([$a]))->toBe([
        'PLUGIN_FOREIGN_NAMESPACE acme.a node codec Acme\\B\\ForeignCodec is outside Acme\\A\\',
        'PLUGIN_INVALID_CONTRIBUTION acme.a node Bad Slug slug must be a lowercase vendor.kind',
        'PLUGIN_INVALID_CONTRIBUTION acme.a node acme.args codec Acme\\A\\CodecNeedsArguments must be instantiable without arguments',
        'PLUGIN_INVALID_CONTRIBUTION acme.a node acme.codec codec Acme\\A\\NotACodec is not a Chatom\\Documents\\Contracts\\NodeCodec',
        'PLUGIN_INVALID_CONTRIBUTION acme.a node acme.zero version must be at least 1',
    ]);
});

it('drops the nodes of a disabled plugin from the graph', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')]);

    expect(array_keys(nodeGraphOf([$a], ['acme.a'])->nodes))->toBe(['chatom.link-card']);
});

it('compiles the same node graph for every registration order', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->codec(OkCodec::class)]);
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b'), static function (PluginRegistrar $registrar): void {
        $registrar->node(NodeDefinition::make('acme.other'));
    });

    expect(serialize(nodeGraphOf([$a, $b])))->toBe(serialize(nodeGraphOf([$b, $a])));
});

it('survives the definitions cache round trip with enums and class names intact', function (): void {
    $a = nodePlugin([NodeDefinition::make('acme.badge')->version(2)->codec(OkCodec::class)->upgraders(Up1::class)->storage(NodeStorage::External)]);
    $graph = nodeGraphOf([$a]);
    $codec = new DefinitionsCodec;

    expect($codec->decode($codec->encode($graph)))->toEqual($graph);
});

it('takes the nodes of a legacy bridge provider, with its payload class and without the schema component rule', function (): void {
    $legacy = ['App\\LegacyProvider' => [
        'nodes' => [NodeDefinition::make('acme.legacy')->storage(NodeStorage::ChildState, StateModel::class)],
        'nodePayloads' => [['acme.legacy', NodePayload::class]],
    ]];

    $graph = nodeGraphOf([], legacy: $legacy);

    expect($graph->nodes)->toHaveKey('acme.legacy')
        ->and($graph->nodePayloads)->toBe(['acme.legacy' => NodePayload::class]);
});
