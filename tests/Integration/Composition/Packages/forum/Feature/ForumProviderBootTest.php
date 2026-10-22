<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Members\Enums\MemberRole;

/**
 * Pins the forum scaffold: ForumServiceProvider
 * is auto-discovered and boots in the Testbench test app, and registers the ForumPlugin
 * whose `forum_topic` channel type is a readonly value object in the compiled plugin
 * graph (config-cache safe), so the type resolves from the registry EXACTLY like a
 * consumer-declared type WITHOUT clobbering the in-core presets; a host's
 * chatom.channel_types.forum_topic still wins.
 *
 * No DB needed: container/config-layering assertions only.
 */
it('boots the ForumServiceProvider in the test app', function (): void {
    expect(app()->getProvider(ForumServiceProvider::class))->not->toBeNull();
});

it('resolves the forum_topic channel type from the registry', function (): void {
    $registry = app(ChannelTypeRegistry::class);

    expect($registry->has(ForumServiceProvider::TYPE))->toBeTrue();

    $definition = $registry->get(ForumServiceProvider::TYPE);

    // The hydrated definition is the threaded, moderated topic the package declared.
    expect($definition)->toBeInstanceOf(ChannelTypeDefinition::class)
        ->and($definition->typingEvents)->toBeTrue()
        ->and($definition->readEvents)->toBeTrue()
        ->and($definition->threads)->toBeTrue()
        ->and($definition->reactions)->toBeTrue()
        ->and($definition->slowModeSeconds)->toBe(5);
});

it('grants the forum owner every core and forum action through the resolved channel type', function (): void {
    $definition = app(ChannelTypeRegistry::class)->get(ForumServiceProvider::TYPE);

    foreach ([...ChannelAction::cases(), ...ForumAction::cases()] as $action) {
        expect($definition->allows(MemberRole::Owner, $action))->toBeTrue($action->value);
    }
});

it('grants the forum moderator exactly the documented moderation actions', function (): void {
    $definition = app(ChannelTypeRegistry::class)->get(ForumServiceProvider::TYPE);
    $allowed = [
        ChannelAction::SendMessage, ChannelAction::EditOwnMessage, ChannelAction::DeleteOwnMessage,
        ChannelAction::DeleteAnyMessage, ChannelAction::UpdateChannel, ChannelAction::RemoveMembers,
        ChannelAction::PinMessage, ChannelAction::MuteMembers, ChannelAction::AddReaction,
        ChannelAction::InteractWithExtension, ForumAction::CreateTopic, ForumAction::AcceptAnswer,
        ForumAction::ManageTags,
    ];

    foreach ([...ChannelAction::cases(), ...ForumAction::cases()] as $action) {
        expect($definition->allows(MemberRole::Moderator, $action))->toBe(in_array($action, $allowed, true), $action->value);
    }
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

it('contributes forum_topic through the plugin graph without clobbering core presets', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;

    // The chatom.forum plugin declares the type; nothing is written into the host's chatom.channel_types map.
    expect($graph->channelTypes)->toHaveKey(ForumServiceProvider::TYPE)
        ->and($graph->channelTypes[ForumServiceProvider::TYPE])->toEqual(ForumPlugin::channelType())
        ->and(config('chatom.channel_types'))->not->toHaveKey(ForumServiceProvider::TYPE);

    // Config layering is preserved: the three in-core typed presets still resolve.
    $registry = app(ChannelTypeRegistry::class);

    expect($registry->has('messaging'))->toBeTrue()
        ->and($registry->has('team'))->toBeTrue()
        ->and($registry->has('support'))->toBeTrue();
});

it('lets a host app pre-declaring forum_topic win over the plugin default', function (): void {
    $override = [
        'typing_events' => false,
        'threads' => false,
        'slow_mode_seconds' => 99,
        'grants' => [],
    ];

    ChatomConfig::set('chatom.channel_types', [ForumServiceProvider::TYPE => $override]);

    $definition = app(ChannelTypeRegistry::class)->get(ForumServiceProvider::TYPE);

    expect($definition->slowModeSeconds)->toBe(99)
        ->and($definition->threads)->toBeFalse()
        ->and($definition->typingEvents)->toBeFalse();
});

it('refuses schema construction without compiled settings', function (array $parameters): void {
    expect(fn () => app()->makeWith(
        ForumSchemaComponent::class,
        $parameters,
    ))->toThrow(UnexpectedValueException::class, 'Forum schema requires compiled settings.');
})->with([
    'missing lookup' => [[]],
    'untyped lookup' => [['sections' => new stdClass]],
]);
