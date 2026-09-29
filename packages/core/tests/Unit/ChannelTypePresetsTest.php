<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\ChannelTypePresets;
use Chatom\Members\Enums\MemberRole;

/*
|--------------------------------------------------------------------------
| ChannelTypePresets::definitions() — typed source of truth (Unit R2)
|--------------------------------------------------------------------------
|
| The end-to-end grant matrices of the three defaults are already pinned by
| ChannelTypesTest through ChannelTypeRegistry::fromConfig. Here we pin the NEW
| seams: the typed presets map itself and the registry merge semantics over it.
*/

it('exposes exactly the three built-in types as ChannelTypeDefinition instances', function (): void {
    $definitions = ChannelTypePresets::definitions();

    expect(array_keys($definitions))->toBe(['messaging', 'team', 'support'])
        ->and($definitions['messaging'])->toBeInstanceOf(ChannelTypeDefinition::class)
        ->and($definitions['team'])->toBeInstanceOf(ChannelTypeDefinition::class)
        ->and($definitions['support'])->toBeInstanceOf(ChannelTypeDefinition::class);
});

it('marks the messaging preset as a flat, reaction-friendly channel', function (): void {
    $messaging = ChannelTypePresets::definitions()['messaging'];

    expect($messaging->reactions)->toBeTrue()
        ->and($messaging->threads)->toBeFalse()
        ->and($messaging->slowModeSeconds)->toBe(0);
});

it('marks the team preset as threaded with members able to add members', function (): void {
    $team = ChannelTypePresets::definitions()['team'];

    expect($team->threads)->toBeTrue()
        ->and($team->allows(MemberRole::Member, ChannelAction::AddMembers))->toBeTrue();
});

it('marks the support preset as throttled, reaction-free, guests send-only', function (): void {
    $support = ChannelTypePresets::definitions()['support'];

    expect($support->reactions)->toBeFalse()
        ->and($support->slowModeSeconds)->toBe(5)
        ->and($support->grants['guest'])->toBe([ChannelAction::SendMessage->value]);
});

it('grants the owner every ChannelAction case in each preset', function (string $type): void {
    $definition = ChannelTypePresets::definitions()[$type];

    foreach (ChannelAction::cases() as $action) {
        expect($definition->allows(MemberRole::Owner, $action))
            ->toBeTrue("owner should be allowed {$action->value} in [{$type}]");
    }
})->with([
    'messaging' => 'messaging',
    'team' => 'team',
    'support' => 'support',
]);

it('resolves allows() through the enum on a typed support preset', function (): void {
    $support = ChannelTypePresets::definitions()['support'];

    expect($support->allows(MemberRole::Moderator, ChannelAction::DeleteAnyMessage))->toBeTrue()
        ->and($support->allows(MemberRole::Guest, ChannelAction::AddReaction))->toBeFalse()
        ->and($support->allows(MemberRole::Guest, ChannelAction::SendMessage))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| ChannelTypeRegistry::fromConfig() — merge over the typed presets (Unit R2)
|--------------------------------------------------------------------------
*/

it('yields exactly the three typed defaults for an empty config', function (): void {
    $registry = ChannelTypeRegistry::fromConfig([]);
    $presets = ChannelTypePresets::definitions();

    expect(array_keys($registry->all()))->toBe(['messaging', 'team', 'support']);

    foreach ($presets as $type => $definition) {
        expect($registry->get($type)->grants)->toBe($definition->grants)
            ->and($registry->get($type)->reactions)->toBe($definition->reactions)
            ->and($registry->get($type)->threads)->toBe($definition->threads)
            ->and($registry->get($type)->slowModeSeconds)->toBe($definition->slowModeSeconds);
    }
});

it('replaces a per-type preset wholesale rather than merging it', function (): void {
    $registry = ChannelTypeRegistry::fromConfig([
        'messaging' => [
            'slow_mode_seconds' => 9,
            'grants' => [
                'owner' => ['send_message'],
            ],
        ],
    ]);

    $messaging = $registry->get('messaging');

    // config version is reflected verbatim
    expect($messaging->slowModeSeconds)->toBe(9)
        ->and($messaging->allows(MemberRole::Owner, ChannelAction::SendMessage))->toBeTrue()
        // owner is now ONLY send_message — the typed default's wider set is gone
        ->and($messaging->allows(MemberRole::Owner, ChannelAction::DeleteAnyMessage))->toBeFalse()
        ->and($messaging->grants)->toBe(['owner' => ['send_message']])
        // member key from the typed default did not survive the wholesale replace
        ->and($messaging->grants)->not->toHaveKey('member')
        ->and($messaging->allows(MemberRole::Member, ChannelAction::SendMessage))->toBeFalse();
});

it('leaves untouched types as their typed defaults during a per-type override', function (): void {
    $registry = ChannelTypeRegistry::fromConfig([
        'messaging' => [
            'slow_mode_seconds' => 9,
            'grants' => [
                'owner' => ['send_message'],
            ],
        ],
    ]);

    $presets = ChannelTypePresets::definitions();

    expect($registry->get('team')->grants)->toBe($presets['team']->grants)
        ->and($registry->get('team')->threads)->toBe($presets['team']->threads)
        ->and($registry->get('support')->grants)->toBe($presets['support']->grants)
        ->and($registry->get('support')->slowModeSeconds)->toBe($presets['support']->slowModeSeconds);
});

it('adds a custom config-only type alongside the three typed defaults', function (): void {
    $registry = ChannelTypeRegistry::fromConfig([
        'vip' => [
            'slow_mode_seconds' => 3,
            'grants' => [
                'owner' => ['send_message'],
            ],
        ],
    ]);

    expect($registry->has('vip'))->toBeTrue()
        ->and($registry->get('vip')->slowModeSeconds)->toBe(3)
        ->and($registry->get('vip')->allows(MemberRole::Owner, ChannelAction::SendMessage))->toBeTrue()
        ->and($registry->get('vip')->allows(MemberRole::Owner, ChannelAction::PinMessage))->toBeFalse()
        // the three typed defaults remain present and untouched
        ->and($registry->has('messaging'))->toBeTrue()
        ->and($registry->has('team'))->toBeTrue()
        ->and($registry->has('support'))->toBeTrue()
        ->and(array_keys($registry->all()))->toBe(['messaging', 'team', 'support', 'vip']);
});
