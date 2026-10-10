<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;

/** Grant keys are core ChannelAction values plus the actions enabled plugins register; core alone knows no forum action. */
afterEach(fn () => ChatomConfig::set('chatom.channel_types', []));

it('accepts a core action granted in config', function (): void {
    ChatomConfig::set('chatom.channel_types', ['support' => ['grants' => ['guest' => [ChannelAction::SendMessage->value]]]]);

    expect(app(ChannelTypeRegistry::class)->get('support')->allows(MemberRole::Guest, ChannelAction::SendMessage))->toBeTrue();
});

it('rejects a module action when no plugin registers it', function (): void {
    ChatomConfig::set('chatom.channel_types', ['support' => ['grants' => ['member' => ['create_topic']]]]);

    expect(fn () => app(RuntimeDefinitions::class))
        ->toThrow(InvalidConfigurationException::class, 'Channel type [support] grants unknown action [create_topic] to role [member].');
});
