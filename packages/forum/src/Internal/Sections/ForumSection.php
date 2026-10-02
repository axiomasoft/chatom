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
        $space = $config->string('space', 'forum', pattern: '/^[a-z][a-z0-9_]*$/', doc: 'Dedicated space the forum owns; must not be default.');

        if ($space === 'default') {
            $config->fail('space', 'must name a dedicated space, not "default"');
        }
        $connection = $config->nullableString('connection', doc: 'Database connection for forum tables; null follows database.default.');

        if ($connection !== null && ! in_array($connection, $config->context()->connections, true)) {
            $config->fail('connection', 'must name a configured connection');
        }
        $modes = $config->stringList('forum_modes', ['flat', 'flat_with_reply_refs'], ['flat', 'flat_with_reply_refs'], doc: 'Topic modes a client may choose.');

        if ($modes === []) {
            $config->fail('forum_modes', 'must not be empty');
        }

        return new ForumSettings(
            space: $space,
            connection: $connection,
            channelType: $config->string('channel_type', 'forum_topic', doc: 'Channel type the forum registers for topics.'),
            creatorRole: $config->oneOf('creator_role', 'member', array_column(MemberRole::cases(), 'value'), doc: 'Member role a topic author is seated with; the CreateTopic grant is checked against it.'),
            forumModes: $modes,
            forumMode: $config->oneOf('forum_mode', 'flat', $modes === [] ? ['flat'] : $modes, doc: 'Default mode of new topics.'),
        );
    }
}
