<?php

declare(strict_types=1);

use Chatom\Poll\Data\PollData;
use Chatom\Poll\Handlers\PollHandler;
use Chatom\Poll\Models\PollExtension;
use Chatom\Poll\PollServiceProvider;
use Chatom\Support\ExtensionRegistry;
use Chatom\Support\ExtensionTypeDefinition;

/**
 * Pins the config-path registration of the chatom.poll definition (Slice 7c-php,
 * criterion 8): PollServiceProvider PUSHES its scalar/FQCN config block into
 * chatom.extensions in register(), and the lazily-built ExtensionRegistry hydrates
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

it('pushes the poll definition into chatom.extensions config without clobbering presets', function (): void {
    // The provider PUSHED chatom.poll into the config map (the cache-safe path). The
    // slug itself contains a dot, so it is a LITERAL array key — read it directly, not
    // through config() dot-notation traversal (which would descend into chatom->poll).
    $extensions = config('chatom.extensions');

    expect($extensions)->toHaveKey('chatom.poll')
        ->and($extensions['chatom.poll'])->toBe(PollServiceProvider::definition());

    // Config layering is preserved: the two in-core render-only presets still resolve.
    $registry = app(ExtensionRegistry::class);

    expect($registry->has('chatom.image'))->toBeTrue()
        ->and($registry->has('chatom.link-card'))->toBeTrue()
        ->and($registry->get('chatom.image')->interactive)->toBeFalse()
        ->and($registry->get('chatom.link-card')->interactive)->toBeFalse();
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

    config()->set('chatom.extensions', ['chatom.poll' => $override]);

    // Re-run the provider's registration against the now-populated config map.
    (new PollServiceProvider(app()))->register();

    // The host block survives untouched — the provider skipped its push (the dotted
    // slug is a literal key, read directly).
    $extensions = config('chatom.extensions');

    expect($extensions['chatom.poll'])->toBe($override)
        ->and($extensions['chatom.poll']['version'])->toBe(7);
});
