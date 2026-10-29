<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Exceptions\UnknownExtensionException;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Documents\Testing\NodeRegistryView;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Testing\PluginTesting;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Spaces\Testing\SpaceRegistryView;
use Chatom\Testkit\Contracts\PluginContractTestCase;

it('retains the complete graph object and concrete override covariance', function (): void {
    $graph = app(GraphView::class);
    expect($graph)->toBe(app(RuntimeDefinitions::class)->plugins)->toBeInstanceOf(CompiledPluginGraph::class);

    $contract = new class('test_plugin_graph_compiles') extends PluginContractTestCase
    {
        public CompiledPluginGraph $retained;

        protected function chatomProviders(): array
        {
            return [ChatomServiceProvider::class];
        }

        protected function plugin(): string
        {
            return AttachmentsPlugin::class;
        }

        protected function graph(): CompiledPluginGraph
        {
            return $this->retained;
        }

        public function observedGraph(): GraphView
        {
            return $this->graph();
        }
    };
    $contract->retained = $graph;
    expect($contract->observedGraph())->toBe($graph);
    $this->artisan('chatom:optimize')->assertSuccessful();
    expect(PluginTesting::cached())->toBeInstanceOf(CompiledPluginGraph::class)->toEqual($graph);

    $copy = get_object_vars($graph);
    $copy['routes'] = [...$copy['routes'], '/changed-outside-the-view'];
    expect(fn () => new CompiledPluginGraph(...$copy))->toThrow(LogicException::class, 'PLUGIN_CACHE_GRAPH_INVALID: routes');
});

it('keeps shipped node helpers on the retained registry and preserves errors and rebinding', function (): void {
    $definition = NodeDefinition::make('test.boundary');
    $nodes = extensionsFixture([$definition]);
    expect($nodes)->toBeInstanceOf(NodeRegistryView::class)->toBeInstanceOf(NodeRegistry::class)
        ->and($nodes->isEmpty())->toBeFalse()
        ->and($nodes->get($definition->slug))->toBe($definition)
        ->and(fn () => $nodes->get('missing'))->toThrow(UnknownExtensionException::class);

    bindExtensionFixture($definition);
    expect(app(NodeRegistry::class)->get($definition->slug))->toBe($definition)
        ->and(app(NodeRegistryView::class))->toBe(app(NodeRegistry::class));
});

it('keeps the shipped space helper registry keys defaults and concrete binding', function (): void {
    $before = app(SpaceRegistry::class);
    $space = (new Space)->id('testing_boundary');
    $next = spaceRegistryFixture($before, $space);
    expect($next)->toBeInstanceOf(SpaceRegistryView::class)->toBeInstanceOf(SpaceRegistry::class)
        ->and(app(SpaceRegistry::class))->toBe($next)
        ->and(app(SpaceRegistryView::class))->toBe($next)
        ->and($next->default())->toBe($before->default())
        ->and($next->has('testing_boundary'))->toBeTrue()
        ->and(array_keys($next->all()))->toBe([...array_keys($before->all()), 'testing_boundary'])
        ->and($next->get('testing_boundary'))->toEqual(materializeSpaceFixture($space));
});

it('retains the fixture codec round trip and its closure and derived-state rejection', function (): void {
    $calls = [['node', [NodeDefinition::make('test.codec')->storage(NodeStorage::Inline)]]];
    expect(ChatomConfig::decodeFixture(ChatomConfig::encodeFixture($calls)))->toEqual($calls)
        ->and(fn () => ChatomConfig::encodeFixture([static fn () => true]))->toThrow(LogicException::class, 'cannot cache a value of type Closure')
        ->and(fn () => ChatomConfig::encodeFixture([new class
        {
            public string $derived = 'value';
        }]))->toThrow(LogicException::class, 'the object cannot be cached')
        ->and(fn () => ChatomConfig::decodeFixture(['@c' => 'MissingFixtureType', 'a' => []]))->toThrow(LogicException::class, 'Invalid cached object envelope');
});
