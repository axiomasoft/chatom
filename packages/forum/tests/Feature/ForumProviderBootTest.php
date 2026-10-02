<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Members\Enums\MemberRole;

/**
 * Pins the forum scaffold (Slice forum-0-scaffold, criterion 1): ForumServiceProvider
 * is auto-discovered and boots in the Testbench test app, and registers the
 * `forum_topic` channel type on the SAME config-cache-safe path PollServiceProvider
 * uses on the extension axis — it PUSHES a scalar/array definition block onto
 * chatom.channel_types in register(), BEFORE the ChannelTypeRegistry singleton is
 * lazily hydrated from config, so the type resolves from the registry EXACTLY like a
 * consumer-declared type WITHOUT clobbering the in-core presets.
 *
 * No DB needed: container/config-layering assertions only.
 */
it('boots the ForumServiceProvider in the test app', function (): void {
    expect(app()->getProvider(ForumServiceProvider::class))->not->toBeNull();
});

it('resolves the forum_topic channel type from the registry via the config path', function (): void {
    $registry = app(ChannelTypeRegistry::class);

    expect($registry->has(ForumServiceProvider::TYPE))->toBeTrue();

    $definition = $registry->get(ForumServiceProvider::TYPE);

    // The hydrated definition is the threaded, moderated topic the package declared.
    expect($definition)->toBeInstanceOf(ChannelTypeDefinition::class)
        ->and($definition->threads)->toBeTrue()
        ->and($definition->reactions)->toBeTrue()
        ->and($definition->slowModeSeconds)->toBe(5);
});

it('encodes a moderation-leaning grant matrix on forum_topic', function (): void {
    $definition = app(ChannelTypeRegistry::class)->get(ForumServiceProvider::TYPE);

    // Owners and moderators may delete any message and lock the channel; members and
    // guests may not — the moderation gate the channel-type axis enforces.
    expect($definition->allows(MemberRole::Owner, ChannelAction::DeleteAnyMessage))->toBeTrue()
        ->and($definition->allows(MemberRole::Owner, ChannelAction::UpdateChannel))->toBeTrue()
        ->and($definition->allows(MemberRole::Moderator, ChannelAction::DeleteAnyMessage))->toBeTrue()
        ->and($definition->allows(MemberRole::Moderator, ChannelAction::UpdateChannel))->toBeTrue()
        ->and($definition->allows(MemberRole::Member, ChannelAction::DeleteAnyMessage))->toBeFalse()
        ->and($definition->allows(MemberRole::Member, ChannelAction::UpdateChannel))->toBeFalse()
        ->and($definition->allows(MemberRole::Member, ChannelAction::SendMessage))->toBeTrue()
        ->and($definition->allows(MemberRole::Guest, ChannelAction::SendMessage))->toBeFalse()
        ->and($definition->allows(MemberRole::Guest, ChannelAction::AddReaction))->toBeTrue();
});

it('pushes forum_topic onto chatom.channel_types without clobbering core presets', function (): void {
    $types = config('chatom.channel_types');

    expect($types)->toHaveKey(ForumServiceProvider::TYPE)
        ->and($types[ForumServiceProvider::TYPE])->toBe(ForumServiceProvider::definition());

    // Config layering is preserved: the three in-core typed presets still resolve.
    $registry = app(ChannelTypeRegistry::class);

    expect($registry->has('messaging'))->toBeTrue()
        ->and($registry->has('team'))->toBeTrue()
        ->and($registry->has('support'))->toBeTrue();
});

it('lets a host app pre-declaring forum_topic win over the package default', function (): void {
    $override = [
        'typing_events' => false,
        'threads' => false,
        'slow_mode_seconds' => 99,
        'grants' => [],
    ];

    ChatomConfig::set('chatom.channel_types', [ForumServiceProvider::TYPE => $override]);

    // Re-run the provider's registration against the now-populated config map: the
    // provider skips its push when the type is already present (explicit override wins).
    $declarations = app('chatom.legacy.bridge');

    try {
        (new ForumServiceProvider(app()))->register();

        $types = config('chatom.channel_types');

        expect($types[ForumServiceProvider::TYPE])->toBe($override)
            ->and($types[ForumServiceProvider::TYPE]['slow_mode_seconds'])->toBe(99);
    } finally {
        // Registering again declared the forum stages twice in the legacy bridge; the Testbench teardown compiles the pipelines.
        app()->instance('chatom.legacy.bridge', $declarations);
    }
});
