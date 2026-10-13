<?php

declare(strict_types=1);

use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Tests\Fixtures\Files\AcmeFileSource;
use Chatom\Tests\Fixtures\Files\MessageRows;
use Chatom\Tests\Fixtures\Files\WithAcmeFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * An independent file provider replaces the attachments module (and the modules that require it): core hydrates
 * MessageView::$attachments from it and knows nothing of the attachments or voice-message packages.
 */
uses(RefreshDatabase::class, WithAcmeFiles::class);

beforeEach(function (): void {
    AcmeFileSource::$calls = [];
});

it('registers the acme provider and turns the attachments capability on without the attachments module', function (): void {
    expect(app(PluginContributions::class)->messageFileSource())->toBeInstanceOf(AcmeFileSource::class)
        ->and(app(Capabilities::class)->enabled(SpaceId::from('default'), 'attachments'))->toBeTrue();
});

it('hydrates a page of messages from the acme provider with one call per space', function (): void {
    $first = MessageRows::message();
    $second = MessageRows::message('dddddddd-dddd-7ddd-dddd-dddddddddddd');

    $views = app(MessageViewMapper::class)->mapMany([$first, $second], app(SpaceDefinitions::class)->default());

    expect(AcmeFileSource::$calls)->toHaveCount(1)
        ->and(AcmeFileSource::$calls[0][0])->toBe('default')
        ->and($views[$first->getKey()]->attachments)->toHaveCount(2)
        ->and($views[$first->getKey()]->attachments[0]->kind)->toBe(MediaKind::Image)
        ->and($views[$first->getKey()]->attachments[1]->kind)->toBe(MediaKind::Voice)
        ->and($views[$first->getKey()]->attachments[1]->meta)->toBe(['duration_ms' => 1500])
        ->and($views[$second->getKey()]->attachments[0]->url)->toContain($second->getKey());
});
