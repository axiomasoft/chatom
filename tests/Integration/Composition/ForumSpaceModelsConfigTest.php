<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Models\DefaultAttachment;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Tests\Support\DefaultSpaceAttachment;
use Chatom\Forum\Tests\Support\HostForumAttachment;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Arch\Support\ConformanceProofControl;

/**
 * chatom-forum.models and chatom-forum.features are laid over the forum space defaults: the forum itself declares
 * no file model and keeps files off until the host binds a model and switches them on.
 */
afterEach(function (): void {
    ChatomConfig::set('chatom-forum.models', []);
    ChatomConfig::set('chatom-forum.features', []);
});

it('keeps files off in the forum space by default', function (): void {
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));

    expect($space->featureEnabled('attachments'))->toBeFalse()
        ->and($space->featureEnabled('reactions'))->toBeTrue()
        ->and($space->featureEnabled('threads'))->toBeTrue()
        ->and($space->featureEnabled('pins'))->toBeFalse();
});

it('lays the host models and features over the forum space', function (): void {
    ChatomConfig::set('chatom-forum.models', ['attachment' => HostForumAttachment::class]);
    ChatomConfig::set('chatom-forum.features', ['attachments' => true, 'reactions' => false]);

    $space = app(RuntimeDefinitions::class)->spaces->get('forum');

    expect($space->model('attachment'))->toBe(HostForumAttachment::class)
        ->and($space->featureEnabled('attachments'))->toBeTrue()
        ->and($space->featureEnabled('reactions'))->toBeFalse()
        ->and($space->featureEnabled('threads'))->toBeTrue();
    ConformanceProofControl::verify('tests/Integration/Composition/ForumSpaceModelsConfigTest.php::lays the host models and features over the forum space', 'forum-space-models-config/v1', [
        'attachment_model' => $space->model('attachment'),
        'features' => ['attachments' => $space->featureEnabled('attachments'), 'reactions' => $space->featureEnabled('reactions'), 'threads' => $space->featureEnabled('threads')],
        'outcome' => $space->model('attachment') === HostForumAttachment::class ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('rejects a model that is not an Eloquent model class and a non-boolean feature', function (): void {
    ChatomConfig::set('chatom-forum.models', ['attachment' => 'App\\Chatom\\Models\\Missing']);

    expect(fn () => app(RuntimeDefinitions::class)->settings)->toThrow(InvalidConfigurationException::class, 'chatom-forum.models.attachment');

    ChatomConfig::set('chatom-forum.models', []);
    ChatomConfig::set('chatom-forum.features', ['attachments' => 'yes']);

    expect(fn () => app(RuntimeDefinitions::class)->settings)->toThrow(InvalidConfigurationException::class, 'chatom-forum.features');
});

it('rejects a global model: only a per-space model of the forum writes to the forum tables', function (): void {
    ChatomConfig::set('chatom-forum.models', ['attachment' => DefaultAttachment::class]);

    expect(fn () => app(RuntimeDefinitions::class)->settings)->toThrow(InvalidConfigurationException::class, 'must be a per-space model');
});

it('rejects a per-space model that declares another space or none', function (): void {
    ChatomConfig::set('chatom-forum.models', ['attachment' => DefaultSpaceAttachment::class]);

    expect(fn () => app(RuntimeDefinitions::class)->settings)->toThrow(InvalidConfigurationException::class, "declares \$chatomSpace = 'forum'");
});

it('refuses pins without a pin model of the forum', function (): void {
    ChatomConfig::set('chatom-forum.features', ['pins' => true]);

    expect(fn () => app(RuntimeDefinitions::class)->spaces)->toThrow(InvalidConfigurationException::class, 'enables pins but chatom-forum.models has no [pin] model');
});

it('reports CAP-ATT-001 when files are switched on without a forum model', function (): void {
    ChatomConfig::set('chatom-forum.features', ['attachments' => true]);

    expect(fn () => app(RuntimeDefinitions::class)->spaces)->toThrow(InvalidConfigurationException::class, 'CAP-ATT-001');
});
