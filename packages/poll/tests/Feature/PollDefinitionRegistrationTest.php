<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Poll\PollServiceProvider;

/**
 * Pins the config-path registration of the chatom.poll definition (Slice 7c-php,
 * criterion 8): PollServiceProvider PUSHES its scalar/FQCN config block into
 * chatom.nodes in register(), and the lazily-built ExtensionRegistry hydrates
 * it via ExtensionTypeDefinition::fromArray — so the slug resolves from the registry
 * EXACTLY like a consumer-declared extension, WITHOUT clobbering the in-core presets.
 *
 * No DB needed: this is a container/config-layering assertion only — the shared
 * Chatom\Tests\TestCase (bound to Feature in tests/Pest.php) already registers
 * PollServiceProvider for the whole run.
 */
it('resolves the chatom.poll definition from the registry via the config path', function (): void {
    $registry = app(ExtensionRegistry::class);

    expect($registry->has('chatom.poll'))->toBeTrue();

    $definition = $registry->get('chatom.poll');

    // The hydrated definition is the interactive, child-table, snapshot-policy block
    // the package declared — payload, handler and child model wired through FQCNs.
    expect($definition)->toBeInstanceOf(ExtensionTypeDefinition::class)
        ->and($definition->slug)->toBe('chatom.poll')
        ->and($definition->interactive)->toBeTrue()
        ->and($definition->payload)->toBe(PollData::class)
        ->and($definition->handler)->toBe(PollHandler::class)
        ->and($definition->model)->toBe(PollExtension::class)
        ->and($definition->storage)->toBe(ExtensionTypeDefinition::STORAGE_CHILD_TABLE)
        ->and($definition->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_SNAPSHOT);
});

it('lets a host app pre-declaring chatom.poll win over the package default', function (): void {
    // An app that declares chatom.poll in its OWN config keeps its block — the
    // provider skips the push when the slug is already present (explicit override wins).
    $override = [
        'version' => 7,
        'payload' => PollData::class,
        'interactive' => true,
        'storage' => ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        'handler' => PollHandler::class,
        'model' => PollExtension::class,
        'node_kind' => ExtensionTypeDefinition::NODE_BLOCK,
    ];

    ChatomConfig::set('chatom.nodes', ['chatom.poll' => $override]);

    // Re-run the provider's registration against the now-populated config map.
    (new PollServiceProvider(app()))->register();

    // The host block survives untouched — the provider skipped its push (the dotted
    // slug is a literal key, read directly).
    $nodes = config('chatom.nodes');

    expect($nodes['chatom.poll'])->toBe($override)
        ->and($nodes['chatom.poll']['version'])->toBe(7);
});
