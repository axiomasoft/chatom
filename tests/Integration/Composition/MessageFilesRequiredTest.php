<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Internal\Plugin\AttachmentFileSource;
use Chatom\Audit\Internal\AuditSettings;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\CompiledSections;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Settings\SpaceProviders;
use Chatom\Diagnostics\Internal\Services\ConfigurationDiagnostics;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Files\AcmeFileSource;
use Chatom\Tests\Fixtures\Files\AcmeFilesPlugin;
use Chatom\Tests\Fixtures\Files\WithoutAttachmentsPlugin;

pest()->group('database-free');
uses(WithoutAttachmentsPlugin::class);

final class MessageFilesRequiredDefaultSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('default')->feature('attachments', false);
    }
}

final class MessageFilesRequiredEnabledSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('files')->aliasOf('default')->feature('attachments', true);
    }
}

final class MessageFilesRequiredDisabledSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('files')->aliasOf('default')->feature('attachments', false);
    }
}

/** @param list<class-string<ChatSpaceProvider>> $providers */
function compileMessageFilesRequired(CompiledPluginGraph $plugins, array $providers, string $default = MessageFilesRequiredDefaultSpace::class): RuntimeDefinitions
{
    $current = app(RuntimeDefinitions::class);
    $settings = $current->settings;
    $settings[SpaceProviders::class] = new SpaceProviders($default, $providers);
    // This minimal graph exercises file capabilities and declares no audit destination.
    $settings[AuditSettings::class] = new AuditSettings(enabled: false);

    return ConfigurationCompiler::build(
        sections: new CompiledSections($settings, $current->schema, []),
        context: new CompileContext('testing', 'testing', ['testing'], null, false),
        plugins: $plugins,
    );
}

function messageFilesRequiredProblem(string $space): string
{
    return "CAP-FILES-002 [{$space}] attachments are enabled but no message file provider is registered. Register a MessageFileSource via PluginRegistrar::messageFiles() (a plugin that provides message files) and bind the file model of the space, or disable the attachments feature for this space.";
}

it('compiles enabled attachments with the attachments module provider', function (): void {
    $plugins = (new PluginGraphCompiler)->compile([AttachmentsPlugin::class], [], 'message-files-required');
    $compiled = compileMessageFilesRequired($plugins, [MessageFilesRequiredEnabledSpace::class]);

    expect($compiled->plugins->messageFiles)->toBe(AttachmentFileSource::class)
        ->and($compiled->spaces->get('files')->featureEnabled('attachments'))->toBeTrue()
        ->and($compiled->capabilities->forSpace('files')->state('attachments'))->toBe(CapabilityState::Enabled);
});

it('compiles enabled attachments with the independent acme provider instead of the attachments module', function (): void {
    $plugins = (new PluginGraphCompiler)->compile([AcmeFilesPlugin::class], [], 'message-files-required');
    $compiled = compileMessageFilesRequired($plugins, [MessageFilesRequiredEnabledSpace::class]);

    expect($compiled->plugins->order)->toBe(['acme.files'])
        ->and($compiled->plugins->messageFiles)->toBe(AcmeFileSource::class)
        ->and($compiled->capabilities->forSpace('files')->state('attachments'))->toBe(CapabilityState::Enabled);
    ConformanceProofControl::verify('tests/Integration/Composition/MessageFilesRequiredTest.php::compiles enabled attachments with the independent acme provider instead of the attachments module', 'message-files-provider/v1', [
        'order' => $compiled->plugins->order, 'message_files' => $compiled->plugins->messageFiles,
        'attachments_state' => $compiled->capabilities->forSpace('files')->state('attachments')->value,
        'outcome' => $compiled->plugins->messageFiles === AcmeFileSource::class ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('rejects an enabled non-default space without a provider or a capability declaration', function (): void {
    try {
        compileMessageFilesRequired(new CompiledPluginGraph, [MessageFilesRequiredEnabledSpace::class]);
        $this->fail('Expected enabled attachments without a provider to fail compilation.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->problems())->toBe([messageFilesRequiredProblem('files')])
            ->and($exception->errorCode())->toBe('invalid_configuration');
    }
});

it('reports every enabled space when a capability declaration has no message file provider', function (): void {
    $plugins = new CompiledPluginGraph(capabilities: [new CapabilityDefinition('attachments', defaultEnabled: true)]);

    try {
        compileMessageFilesRequired($plugins, [MessageFilesRequiredEnabledSpace::class], DefaultSpaceProvider::class);
        $this->fail('Expected a capability declaration without a provider to fail compilation.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->problems())->toBe([
            messageFilesRequiredProblem('default'),
            messageFilesRequiredProblem('files'),
        ]);
    }
});

it('compiles without a provider when attachments are disabled in every space', function (): void {
    $compiled = compileMessageFilesRequired(new CompiledPluginGraph, [MessageFilesRequiredDisabledSpace::class]);

    expect($compiled->plugins->messageFiles)->toBeNull();

    foreach ($compiled->spaces->all() as $space) {
        expect($space->featureEnabled('attachments'))->toBeFalse();
    }

    expect(array_column(ConfigurationDiagnostics::collectArrays($compiled), 'code'))->not->toContain('CAP-FILES-002');
});

it('registers the missing provider diagnostic with its space and remediation', function (): void {
    $current = app(RuntimeDefinitions::class);
    $space = (new Space)->id('files')->feature('attachments', true);
    $spaces = new SpaceRegistry(['files' => $space]);
    $capabilities = CapabilityCompiler::compile(
        spaces: $spaces,
        nodes: NodeRegistry::fromGraph($current->plugins),
        config: ['models' => app(StorageSettings::class)->models],
    );
    $snapshot = new RuntimeDefinitions([], $spaces, $capabilities, 'diagnostics-fixture', [], []);
    $diagnostics = ConfigurationDiagnostics::collectArrays($snapshot);
    $missingFiles = array_values(array_filter($diagnostics, static fn (array $row): bool => $row['code'] === 'CAP-FILES-002'));

    expect($missingFiles)->toBe([[
        'code' => 'CAP-FILES-002',
        'severity' => 'error',
        'scope' => 'space:files',
        'message' => 'attachments are enabled but no message file provider is registered.',
        'remediation' => 'Register a MessageFileSource via PluginRegistrar::messageFiles() (a plugin that provides message files) and bind the file model of the space, or disable the attachments feature for this space.',
    ]]);
});
