<?php

declare(strict_types=1);

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Internal\Services\ConfigurationDiagnostics;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Spaces\Space;
use Chatom\Spaces\SpaceRegistry;

function capabilityMatrixConfig(array $overlay = []): array
{
    return [...config('chatom'), ...$overlay];
}

it('maps attachments to disabled, enabled, or misconfigured from compiled inputs only', function (): void {
    $extensions = ExtensionRegistry::fromConfig(config('chatom.extensions', []));

    $disabled = CapabilityCompiler::forSpace(
        spaceId: 'd',
        space: (new Space)->id('d')->feature('attachments', false),
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    expect($disabled->state(Capability::Attachments))->toBe(CapabilityState::Disabled);

    $enabled = CapabilityCompiler::forSpace(
        spaceId: 'e',
        space: (new Space)->id('e')->feature('attachments', true),
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    expect($enabled->state(Capability::Attachments))->toBe(CapabilityState::Enabled);

    $defaultOff = CapabilityCompiler::forSpace(
        spaceId: 'core',
        space: (new Space)->id('core')->feature('attachments', false),
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    expect($defaultOff->state(Capability::Attachments))->toBe(CapabilityState::Disabled);

    $registry = new SpaceRegistry;
    $registry->register((new Space)->id('bad')->feature('attachments', true));

    expect(fn () => CapabilityCompiler::compile(
        spaces: $registry,
        extensions: $extensions,
        config: capabilityMatrixConfig(['models' => ['attachment' => '']]),
    ))->toThrow(InvalidConfigurationException::class);
});

it('includes capability posture in the compiled digest generation', function (): void {
    $first = ConfigurationCompiler::compile(capabilityMatrixConfig(), providedFeatures: LegacyRegistration::providedFeatures(app()));

    expect($first->capabilities->forSpace('default')->state(Capability::Attachments))
        ->toBe(CapabilityState::Enabled)
        ->and($first->digest)->toMatch('/^[a-f0-9]{64}$/');
});

it('emits stable CAP-* diagnostics for disabled capabilities without I/O', function (): void {
    $extensions = ExtensionRegistry::fromConfig(config('chatom.extensions', []));
    $registry = new SpaceRegistry;
    $registry->register((new Space)->id('bare')->feature('attachments', false));

    $capabilities = CapabilityCompiler::compile(
        spaces: $registry,
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    $definitions = new RuntimeDefinitions(
        spaces: $registry,
        channelTypes: ChannelTypeRegistry::fromConfig(config('chatom.channel_types', [])),
        extensions: $extensions,
        capabilities: $capabilities,
        drivers: [],
        digest: 'diagnostics-fixture',
    );

    $codes = array_column(ConfigurationDiagnostics::collectArrays($definitions), 'code');

    expect($codes)->toContain('CAP-ATT-010');
});
