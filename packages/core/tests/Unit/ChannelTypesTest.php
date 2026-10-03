<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Members\Enums\MemberRole;

/*
|--------------------------------------------------------------------------
| ChannelAction enum
|--------------------------------------------------------------------------
*/

it('backs every ChannelAction case with its wire value', function (): void {
    expect(ChannelAction::SendMessage->value)->toBe('send_message')
        ->and(ChannelAction::EditOwnMessage->value)->toBe('edit_own_message')
        ->and(ChannelAction::DeleteOwnMessage->value)->toBe('delete_own_message')
        ->and(ChannelAction::DeleteAnyMessage->value)->toBe('delete_any_message')
        ->and(ChannelAction::AddMembers->value)->toBe('add_members')
        ->and(ChannelAction::RemoveMembers->value)->toBe('remove_members')
        ->and(ChannelAction::UpdateChannel->value)->toBe('update_channel')
        ->and(ChannelAction::PinMessage->value)->toBe('pin_message')
        ->and(ChannelAction::MuteMembers->value)->toBe('mute_members')
        ->and(ChannelAction::AddReaction->value)->toBe('add_reaction')
        ->and(ChannelAction::InteractWithExtension->value)->toBe('interact_with_extension')
        ->and(ChannelAction::CreateTopic->value)->toBe('create_topic')
        ->and(ChannelAction::AcceptAnswer->value)->toBe('accept_answer')
        ->and(ChannelAction::ManageTags->value)->toBe('manage_tags');
});

it('names exactly fourteen channel actions', function (): void {
    expect(ChannelAction::cases())->toHaveCount(14);
});

/*
|--------------------------------------------------------------------------
| ChannelTypeDefinition — constructor defaults
|--------------------------------------------------------------------------
*/

it('applies the documented constructor defaults', function (): void {
    $definition = new ChannelTypeDefinition;

    expect($definition->typingEvents)->toBeTrue()
        ->and($definition->readEvents)->toBeTrue()
        ->and($definition->reactions)->toBeTrue()
        ->and($definition->features)->toBe([])
        ->and($definition->threads)->toBeFalse()
        ->and($definition->slowModeSeconds)->toBe(0)
        ->and($definition->grants)->toBe([]);
});

/*
|--------------------------------------------------------------------------
| ChannelTypeDefinition::allows()
|--------------------------------------------------------------------------
*/

it('grants an action listed for the role', function (MemberRole $role, ChannelAction $action): void {
    $definition = new ChannelTypeDefinition(grants: [
        'owner' => ['send_message', 'delete_any_message'],
        'member' => ['send_message'],
    ]);

    expect($definition->allows($role, $action))->toBeTrue();
})->with([
    'owner -> send_message' => [MemberRole::Owner, ChannelAction::SendMessage],
    'owner -> delete_any_message' => [MemberRole::Owner, ChannelAction::DeleteAnyMessage],
    'member -> send_message' => [MemberRole::Member, ChannelAction::SendMessage],
]);

it('denies an action not listed for the role', function (MemberRole $role, ChannelAction $action): void {
    $definition = new ChannelTypeDefinition(grants: [
        'owner' => ['send_message', 'delete_any_message'],
        'member' => ['send_message'],
    ]);

    expect($definition->allows($role, $action))->toBeFalse();
})->with([
    'member -> delete_any_message' => [MemberRole::Member, ChannelAction::DeleteAnyMessage],
    'member -> add_members' => [MemberRole::Member, ChannelAction::AddMembers],
    'owner -> add_reaction' => [MemberRole::Owner, ChannelAction::AddReaction],
]);

it('treats an enum action and its string value identically', function (): void {
    $definition = new ChannelTypeDefinition(grants: [
        'owner' => ['send_message'],
    ]);

    expect($definition->allows(MemberRole::Owner, ChannelAction::SendMessage))
        ->toBe($definition->allows(MemberRole::Owner, 'send_message'))
        ->and($definition->allows(MemberRole::Owner, 'send_message'))->toBeTrue()
        ->and($definition->allows(MemberRole::Owner, ChannelAction::PinMessage))
        ->toBe($definition->allows(MemberRole::Owner, 'pin_message'))
        ->and($definition->allows(MemberRole::Owner, 'pin_message'))->toBeFalse();
});

it('denies every action for a role with no grant entry', function (): void {
    $definition = new ChannelTypeDefinition(grants: [
        'owner' => ['send_message'],
    ]);

    expect($definition->allows(MemberRole::Guest, ChannelAction::SendMessage))->toBeFalse()
        ->and($definition->allows(MemberRole::Guest, 'send_message'))->toBeFalse();
});

it('denies every action when the grant matrix is empty', function (MemberRole $role): void {
    $definition = new ChannelTypeDefinition;

    expect($definition->allows($role, ChannelAction::SendMessage))->toBeFalse();
})->with([
    'owner' => MemberRole::Owner,
    'moderator' => MemberRole::Moderator,
    'member' => MemberRole::Member,
    'guest' => MemberRole::Guest,
]);

/*
|--------------------------------------------------------------------------
| channelTypeFixture()
|--------------------------------------------------------------------------
*/

it('hydrates every field from a snake_case config array', function (): void {
    $definition = channelTypeFixture([
        'typing_events' => false,
        'read_events' => false,
        'reactions' => false,
        'threads' => true,
        'features' => ['badges' => false, 'stickers' => true],
        'slow_mode_seconds' => 7,
        'grants' => ['owner' => ['send_message']],
    ]);

    expect($definition->typingEvents)->toBeFalse()
        ->and($definition->readEvents)->toBeFalse()
        ->and($definition->reactions)->toBeFalse()
        ->and($definition->threads)->toBeTrue()
        ->and($definition->features)->toBe(['badges' => false, 'stickers' => true])
        ->and($definition->slowModeSeconds)->toBe(7)
        ->and($definition->grants)->toBe(['owner' => ['send_message']]);
});

it('rejects a features map whose values are not booleans', function (): void {
    expect(fn () => channelTypeFixture(['features' => ['badges' => 'yes']]))->toThrow(InvalidConfigurationException::class, 'features');
});

it('falls back to constructor defaults for omitted config keys', function (): void {
    $definition = channelTypeFixture([]);

    expect($definition->typingEvents)->toBeTrue()
        ->and($definition->readEvents)->toBeTrue()
        ->and($definition->reactions)->toBeTrue()
        ->and($definition->threads)->toBeFalse()
        ->and($definition->features)->toBe([])
        ->and($definition->slowModeSeconds)->toBe(0)
        ->and($definition->grants)->toBe([]);
});

it('honours the hydrated grant matrix through allows()', function (): void {
    $definition = channelTypeFixture([
        'grants' => ['moderator' => ['delete_any_message']],
    ]);

    expect($definition->allows(MemberRole::Moderator, ChannelAction::DeleteAnyMessage))->toBeTrue()
        ->and($definition->allows(MemberRole::Moderator, ChannelAction::SendMessage))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| ChannelTypeDefinition::with()
|--------------------------------------------------------------------------
*/

it('returns an immutable copy with overridden fields', function (): void {
    $original = new ChannelTypeDefinition;

    $copy = $original->with(
        reactions: false,
        threads: true,
        features: ['badges' => true],
        slowModeSeconds: 10,
        grants: ['owner' => ['pin_message']],
    );

    expect($copy->reactions)->toBeFalse()
        ->and($copy->threads)->toBeTrue()
        ->and($copy->slowModeSeconds)->toBe(10)
        ->and($copy->grants)->toBe(['owner' => ['pin_message']])
        // untouched fields carry over from the original
        ->and($copy->typingEvents)->toBeTrue()
        ->and($copy->readEvents)->toBeTrue()
        ->and($copy->features)->toBe(['badges' => true]);
});

it('does not mutate the source definition on with()', function (): void {
    $original = new ChannelTypeDefinition(reactions: true, slowModeSeconds: 0, grants: []);

    $original->with(reactions: false, slowModeSeconds: 99, grants: ['owner' => ['send_message']]);

    expect($original->reactions)->toBeTrue()
        ->and($original->slowModeSeconds)->toBe(0)
        ->and($original->grants)->toBe([]);
});

/*
|--------------------------------------------------------------------------
| ChannelTypeRegistry
|--------------------------------------------------------------------------
*/

it('round-trips a registered definition through get()', function (): void {
    $registry = new ChannelTypeRegistry;
    $definition = new ChannelTypeDefinition(slowModeSeconds: 3);

    $registry = channelTypeRegistryFixture($registry, 'custom', $definition);

    expect($registry->get('custom'))->toBe($definition);
});

it('reports membership via has()', function (): void {
    $registry = new ChannelTypeRegistry;
    $registry = channelTypeRegistryFixture($registry, 'custom', new ChannelTypeDefinition);

    expect($registry->has('custom'))->toBeTrue()
        ->and($registry->has('absent'))->toBeFalse();
});

it('lists every registered type via all()', function (): void {
    $registry = new ChannelTypeRegistry;
    $first = new ChannelTypeDefinition;
    $second = new ChannelTypeDefinition(threads: true);

    $registry = channelTypeRegistryFixture($registry, 'first', $first);
    $registry = channelTypeRegistryFixture($registry, 'second', $second);

    expect($registry->all())->toBe(['first' => $first, 'second' => $second]);
});

it('throws InvalidChannelTypeException for an unknown type', function (): void {
    (new ChannelTypeRegistry)->get('unknown');
})->throws(InvalidChannelTypeException::class, 'Unknown channel type [unknown].');

it('builds a registry from the config presets map', function (): void {
    $registry = channelTypesFixture(config('chatom.channel_types'));

    expect($registry->has('messaging'))->toBeTrue()
        ->and($registry->has('team'))->toBeTrue()
        ->and($registry->has('support'))->toBeTrue()
        ->and($registry->get('messaging'))->toBeInstanceOf(ChannelTypeDefinition::class)
        ->and($registry->get('team'))->toBeInstanceOf(ChannelTypeDefinition::class)
        ->and($registry->get('support'))->toBeInstanceOf(ChannelTypeDefinition::class);
});

/*
|--------------------------------------------------------------------------
| Config presets — concrete policy
|--------------------------------------------------------------------------
*/

it('grants moderators moderation powers in the messaging preset', function (): void {
    $messaging = channelTypesFixture(config('chatom.channel_types'))->get('messaging');

    expect($messaging->allows(MemberRole::Moderator, ChannelAction::DeleteAnyMessage))->toBeTrue()
        ->and($messaging->allows(MemberRole::Moderator, ChannelAction::MuteMembers))->toBeTrue();
});

it('withholds delete_any_message from messaging members', function (): void {
    $messaging = channelTypesFixture(config('chatom.channel_types'))->get('messaging');

    expect($messaging->allows(MemberRole::Member, ChannelAction::DeleteAnyMessage))->toBeFalse();
});

it('lets messaging guests talk and react but not pin', function (): void {
    $messaging = channelTypesFixture(config('chatom.channel_types'))->get('messaging');

    expect($messaging->allows(MemberRole::Guest, ChannelAction::SendMessage))->toBeTrue()
        ->and($messaging->allows(MemberRole::Guest, ChannelAction::AddReaction))->toBeTrue()
        ->and($messaging->allows(MemberRole::Guest, ChannelAction::PinMessage))->toBeFalse();
});

it('lets team members invite teammates while messaging members cannot', function (): void {
    $registry = channelTypesFixture(config('chatom.channel_types'));

    expect($registry->get('team')->allows(MemberRole::Member, ChannelAction::AddMembers))->toBeTrue()
        ->and($registry->get('messaging')->allows(MemberRole::Member, ChannelAction::AddMembers))->toBeFalse();
});

it('shapes the support preset as a throttled, reaction-free channel', function (): void {
    $support = channelTypesFixture(config('chatom.channel_types'))->get('support');

    expect($support->reactions)->toBeFalse()
        ->and($support->slowModeSeconds)->toBe(5)
        ->and($support->allows(MemberRole::Moderator, ChannelAction::DeleteAnyMessage))->toBeTrue()
        ->and($support->allows(MemberRole::Member, ChannelAction::AddReaction))->toBeFalse();
});
