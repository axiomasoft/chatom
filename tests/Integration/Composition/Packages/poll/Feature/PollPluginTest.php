<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Plugins\Plugins;
use Chatom\Poll\Internal\PollCodec;
use Chatom\Poll\Internal\Repair\PollTallyRebuilder;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Poll\PollPlugin;
use Chatom\Poll\PollServiceProvider;

it('registers the poll plugin and compiles its contributions into the graph', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;

    expect(Plugins::registered(app()))->toContain(PollPlugin::class)
        ->and($graph->order)->toContain(PollPlugin::ID)
        ->and($graph->resourceRoot(PollPlugin::ID))->toBe(dirname(__DIR__, 6).'/packages/poll/resources')
        ->and($graph->schemaComponents)->toContain(PollSchemaComponent::class)
        ->and($graph->schemaOwners[PollSchemaComponent::class])->toBe(PollPlugin::ID)
        ->and($graph->rebuilders)->toContain(PollTallyRebuilder::class)
        ->and($graph->nodes['chatom.poll']->codec)->toBe(PollCodec::class)
        ->and($graph->nodes['chatom.poll']->storage)->toBe(NodeStorage::ChildState)
        ->and($graph->nodes['chatom.poll']->schemaComponent)->toBe('poll')
        ->and($graph->nodeOwners['chatom.poll'])->toBe(PollPlugin::ID);
});

it('keeps the provider slug equal to the node slug', function (): void {
    expect(PollServiceProvider::SLUG)->toBe('chatom.poll')
        ->and(app(NodeRegistry::class)->has(PollServiceProvider::SLUG))->toBeTrue();
});

it('declares nothing through the legacy seams', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 6).'/packages/poll/src/PollServiceProvider.php');

    expect($source)->not->toContain('Legacy'.'Registration')
        ->and($source)->not->toContain('->tag(');
});

it('round-trips a poll payload through the codec', function (): void {
    $registry = app(NodeRegistry::class);
    $definition = $registry->get('chatom.poll');
    $payload = $registry->decode($definition, ['question' => 'Q?', 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']], 'allowMultiselect' => true]);

    expect($payload->toArray())->toBe(['question' => 'Q?', 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']], 'allowMultiselect' => true]);
});
