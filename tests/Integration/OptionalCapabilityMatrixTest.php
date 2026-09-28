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
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;

function capabilityMatrixConfig(array $overlay = []): array
{
    return [...config('chatom'), ...$overlay];
}

it('maps attachments to disabled, enabled, or misconfigured from compiled inputs only', function (): void {
    $extensions = ExtensionRegistry::fromConfig(config('chatom.extensions', []));

    $disabled = CapabilityCompiler::forPanel(
        panelId: 'd',
        panel: (new Panel)->id('d')->feature('attachments', false),
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    expect($disabled->state(Capability::Attachments))->toBe(CapabilityState::Disabled);

    $enabled = CapabilityCompiler::forPanel(
        panelId: 'e',
        panel: (new Panel)->id('e')->feature('attachments', true),
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    expect($enabled->state(Capability::Attachments))->toBe(CapabilityState::Enabled);

    $defaultOff = CapabilityCompiler::forPanel(
        panelId: 'core',
        panel: (new Panel)->id('core')->feature('attachments', false),
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    expect($defaultOff->state(Capability::Attachments))->toBe(CapabilityState::Disabled);

    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('bad')->feature('attachments', true));

    expect(fn () => CapabilityCompiler::compile(
        panels: $registry,
        extensions: $extensions,
        config: capabilityMatrixConfig(['models' => ['attachment' => '']]),
    ))->toThrow(InvalidConfigurationException::class);
});

it('includes capability posture in the compiled digest generation', function (): void {
    $first = ConfigurationCompiler::compile(capabilityMatrixConfig(), providedFeatures: LegacyRegistration::providedFeatures(app()));

    expect($first->capabilities->forPanel('default')->state(Capability::Attachments))
        ->toBe(CapabilityState::Enabled)
        ->and($first->digest)->toMatch('/^[a-f0-9]{64}$/');
});

it('emits stable CAP-* diagnostics for disabled capabilities without I/O', function (): void {
    $extensions = ExtensionRegistry::fromConfig(config('chatom.extensions', []));
    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('bare')->feature('attachments', false));

    $capabilities = CapabilityCompiler::compile(
        panels: $registry,
        extensions: $extensions,
        config: capabilityMatrixConfig(),
    );

    $definitions = new RuntimeDefinitions(
        panels: $registry,
        channelTypes: ChannelTypeRegistry::fromConfig(config('chatom.channel_types', [])),
        extensions: $extensions,
        capabilities: $capabilities,
        drivers: [],
        digest: 'diagnostics-fixture',
    );

    $codes = array_column(ConfigurationDiagnostics::collectArrays($definitions), 'code');

    expect($codes)->toContain('CAP-ATT-010');
});
