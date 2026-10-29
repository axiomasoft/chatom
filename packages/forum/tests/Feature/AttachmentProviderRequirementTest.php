<?php

declare(strict_types=1);

use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Tests\Support\AcmeFilesPlugin;
use Chatom\Forum\Tests\Support\HostForumAttachment;
use Chatom\Forum\Tests\Support\WithAcmeFiles;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;

/**
 * Files in the forum space need a provider of message files: the core rule CAP-FILES-002 asks for one, the forum adds
 * nothing of its own. The application has no attachments package here, only the acme provider.
 */
uses(WithAcmeFiles::class);

afterEach(function (): void {
    // The Testbench teardown rolls the schema back from the live definitions, so the configuration must be valid again.
    ChatomConfig::override([
        'chatom-forum.models' => [],
        'chatom-forum.features' => [],
        'chatom.plugins.disabled' => [],
    ]);
});

function enableForumFiles(): void
{
    ChatomConfig::override([
        'chatom-forum.models' => ['attachment' => HostForumAttachment::class],
        'chatom-forum.features' => ['attachments' => true],
    ]);
}

it('keeps files off in the forum space and compiles when no provider of files is registered', function (): void {
    ChatomConfig::set('chatom.plugins.disabled', [AcmeFilesPlugin::ID]);

    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));

    expect($space->featureEnabled('attachments'))->toBeFalse()
        ->and(app(Capabilities::class)->enabled(SpaceId::from('forum'), Capability::Attachments))->toBeFalse();
});

it('reports CAP-FILES-002 when the forum space enables files and no provider of files is registered', function (): void {
    enableForumFiles();
    ChatomConfig::set('chatom.plugins.disabled', [AcmeFilesPlugin::ID]);

    try {
        app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
        $this->fail('Expected enabled files without a provider to fail compilation.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->problems())->toContain(
            'CAP-FILES-002 [forum] attachments are enabled but no message file provider is registered. Register a MessageFileSource via PluginRegistrar::messageFiles() (a plugin that provides message files) and bind the file model of the space, or disable the attachments feature for this space.',
        )->and($exception->errorCode())->toBe('invalid_configuration');

        if (function_exists('chatomConformanceProof')) {
            \chatomConformanceProof('packages/forum/tests/Feature/AttachmentProviderRequirementTest.php::reports CAP-FILES-002 when the forum space enables files and no provider of files is registered', 'forum-attachment-provider/v1', [
                'exception_class' => $exception::class, 'error_code' => $exception->errorCode(), 'problems' => $exception->problems(),
                'outcome' => 'rejected', 'diagnostic' => implode("\n", $exception->problems()),
            ]);
        }
    }
});

it('enables files in the forum space with an independent provider of files', function (): void {
    enableForumFiles();

    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));

    expect($space->featureEnabled('attachments'))->toBeTrue()
        ->and($space->model('attachment'))->toBe(HostForumAttachment::class)
        ->and(app(Capabilities::class)->enabled(SpaceId::from('forum'), Capability::Attachments))->toBeTrue();
});
