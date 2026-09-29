<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Members\Enums\MemberRole;

final class ForumSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum';
    }

    public function settingsClass(): string
    {
        return ForumSettings::class;
    }

    public function compile(ConfigReader $config): ForumSettings
    {
        $space = $config->string('space', 'forum', pattern: '/^[a-z][a-z0-9_]*$/');

        if ($space === 'default') {
            $config->fail('space', 'must name a dedicated space, not "default"');
        }
        $connection = $config->nullableString('connection');

        if ($connection !== null && ! in_array($connection, $config->context()->connections, true)) {
            $config->fail('connection', 'must name a configured connection');
        }
        $modes = $config->stringList('forum_modes', ['flat', 'flat_with_reply_refs'], ['flat', 'flat_with_reply_refs']);

        if ($modes === []) {
            $config->fail('forum_modes', 'must not be empty');
        }

        return new ForumSettings(
            space: $space,
            connection: $connection,
            channelType: $config->string('channel_type', 'forum_topic'),
            creatorRole: $config->oneOf('creator_role', 'member', array_column(MemberRole::cases(), 'value')),
            forumModes: $modes,
            forumMode: $config->oneOf('forum_mode', 'flat', $modes === [] ? ['flat'] : $modes),
        );
    }
}
