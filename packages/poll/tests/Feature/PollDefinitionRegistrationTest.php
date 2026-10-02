<?php

declare(strict_types=1);

use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Models\Internal\PollExtension;

/**
 * Pins the registration of the chatom.poll node (Slice 7c-php, criterion 8): PollServiceProvider declares its
 * scalar/FQCN definition through the legacy bridge, the plugin graph turns it into a NodeDefinition, and the
 * NodeRegistry resolves the slug EXACTLY like a plugin-declared node, next to the in-core built-ins.
 *
 * No DB needed: this is a container assertion only — the shared Chatom\Tests\TestCase (bound to Feature in
 * tests/Pest.php) already registers PollServiceProvider for the whole run.
 */
it('resolves the chatom.poll definition from the node registry', function (): void {
    $registry = app(NodeRegistry::class);

    expect($registry->has('chatom.poll'))->toBeTrue();

    $definition = $registry->get('chatom.poll');

    // The interactive, child-state, snapshot-policy node the package declared — handler and state model wired
    // through FQCNs, the payload through the bridge.
    expect($definition->slug)->toBe('chatom.poll')
        ->and($definition->isInteractive())->toBeTrue()
        ->and($registry->decode($definition, ['question' => 'Q', 'options' => []]))->toBeInstanceOf(PollData::class)
        ->and($definition->handler)->toBe(PollHandler::class)
        ->and($definition->stateModel)->toBe(PollExtension::class)
        ->and($definition->storage)->toBe(NodeStorage::ChildState)
        ->and($definition->reference)->toBe(ReferencePolicy::Snapshot)
        ->and($definition->kind)->toBe(NodeKind::Block);
});

it('keeps the in-core built-ins next to the poll node', function (): void {
    $registry = app(NodeRegistry::class);

    expect($registry->has('chatom.link-card'))->toBeTrue()
        ->and($registry->has('chatom.poll'))->toBeTrue();
});
