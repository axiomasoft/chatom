<?php

declare(strict_types=1);

use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Internal\Services\ConfigurationDiagnostics;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;

function capabilityMatrixConfig(array $overlay = []): array
{
    return [...config('chatom'), 'models' => app(StorageSettings::class)->models, ...$overlay];
}

it('maps attachments to disabled, enabled, or misconfigured from compiled inputs only', function (): void {
    $nodes = NodeRegistry::fromGraph(app(RuntimeDefinitions::class)->plugins);

    $disabled = CapabilityCompiler::forSpace(
        spaceId: 'd',
        space: (new Space)->id('d')->feature('attachments', false),
        nodes: $nodes,
        config: capabilityMatrixConfig(),
        definitions: app(RuntimeDefinitions::class)->plugins->capabilities,
    );

    expect($disabled->state('attachments'))->toBe(CapabilityState::Disabled);

    $enabled = CapabilityCompiler::forSpace(
        spaceId: 'e',
        space: (new Space)->id('e')->aliasOf('default')->feature('attachments', true),
        nodes: $nodes,
        config: capabilityMatrixConfig(),
        definitions: app(RuntimeDefinitions::class)->plugins->capabilities,
    );

    expect($enabled->state('attachments'))->toBe(CapabilityState::Enabled);

    $defaultOff = CapabilityCompiler::forSpace(
        spaceId: 'core',
        space: (new Space)->id('core')->feature('attachments', false),
        nodes: $nodes,
        config: capabilityMatrixConfig(),
        definitions: app(RuntimeDefinitions::class)->plugins->capabilities,
    );

    expect($defaultOff->state('attachments'))->toBe(CapabilityState::Disabled);

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('bad')->feature('attachments', true));

    expect(fn () => CapabilityCompiler::compile(
        spaces: $registry,
        nodes: $nodes,
        config: capabilityMatrixConfig(['models' => ['attachment' => '']]),
        definitions: app(RuntimeDefinitions::class)->plugins->capabilities,
    ))->toThrow(InvalidConfigurationException::class);
});

it('includes capability posture in the compiled digest generation', function (): void {
    $first = app(RuntimeDefinitions::class);

    expect($first->capabilities->forSpace('default')->state('attachments'))
        ->toBe(CapabilityState::Enabled)
        ->and($first->digest)->toMatch('/^[a-f0-9]{64}$/');
});

it('emits stable CAP-* diagnostics for disabled capabilities without I/O', function (): void {
    $nodes = NodeRegistry::fromGraph(app(RuntimeDefinitions::class)->plugins);
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('bare')->feature('attachments', false));

    $capabilities = CapabilityCompiler::compile(
        spaces: $registry,
        nodes: $nodes,
        config: capabilityMatrixConfig(),
        definitions: app(RuntimeDefinitions::class)->plugins->capabilities,
    );

    $definitions = new RuntimeDefinitions(
        settings: [],
        schema: [],
        unsafePaths: [],
        spaces: $registry,
        capabilities: $capabilities,
        digest: 'diagnostics-fixture',
        plugins: app(RuntimeDefinitions::class)->plugins,
    );

    $codes = array_column(ConfigurationDiagnostics::collectArrays($definitions), 'code');

    expect($codes)->toContain('CAP-ATT-010');
});
