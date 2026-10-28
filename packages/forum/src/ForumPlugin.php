<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Forum\Internal\Contributions\ForumContributions;
use Chatom\Forum\Internal\Contributions\ForumFoundationContribution;
use Chatom\Forum\Internal\Sections\ForumContentLimitsSection;
use Chatom\Forum\Internal\Sections\ForumHttpSection;
use Chatom\Forum\Internal\Sections\ForumModerationSection;
use Chatom\Forum\Internal\Sections\ForumSection;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/**
 * Forum topics over the chat core: the `forum_topic` channel type and its space, the forum tables, ranking, search and
 * moderation, and the ten forum operations (every write the HTTP API makes). Files use core's MessageFileSource slot
 * when the host enables attachments and binds a file model (`chatom-forum.models`); forum has no attachments dependency.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ForumPlugin implements Plugin
{
    public const string ID = 'chatom.forum';

    /** The channel-type name this package owns. */
    public const string TYPE = 'forum_topic';

    public const array CONFIG_SECTIONS = [ForumSection::class, ForumModerationSection::class, ForumContentLimitsSection::class, ForumHttpSection::class];

    public const string CREATE_TOPIC = 'forum.create-topic';

    public const string ACCEPT_ANSWER = 'forum.accept-answer';

    public const string CAST_VOTE = 'forum.cast-vote';

    public const string FLAG_POST = 'forum.flag-post';

    public const string HIDE_POST = 'forum.hide-post';

    public const string RESTORE_POST = 'forum.restore-post';

    public const string RESOLVE_FLAG = 'forum.resolve-flag';

    public const string SET_SUBSCRIPTION = 'forum.set-subscription';

    public const string DELETE_SUBSCRIPTION = 'forum.delete-subscription';

    public const string MARK_READ = 'forum.mark-read';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        ForumContributions::register($registrar, dirname(__DIR__));
    }

    /**
     * The `message.send` / `message.edit` / `message.delete` stages of forum topics.
     *
     * @return list<StageDefinition>
     */
    public static function stages(): array
    {
        return ForumContributions::messageStages();
    }

    /**
     * The threaded, moderated topic: threads on, reactions on, a slow-mode floor to curb floods, and
     * a moderation-leaning grant matrix where only owners and moderators delete any message or lock the channel
     * (UpdateChannel). The host may still override it under `chatom.channel_types.forum_topic`.
     */
    public static function channelType(): ChannelTypeDefinition
    {
        return ForumFoundationContribution::channelType();
    }
}
