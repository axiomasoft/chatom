<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Attributes\Spi;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\Internal\Models\ForumAttachment;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMention;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Models\ForumReaction;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/**
 * The forum's OWN chatom space (D12 per-space opt-in). The forum is a distinct,
 * long-lived domain, so its conversational state lives in isolated forum_* tables
 * rather than the shared default-space chatom_* schema — keeping forum channels,
 * posts, members and the per-message reactions/mentions/attachments fully
 * separate from the default chat messenger.
 *
 * The space declares EXPLICIT maps rather than a bare prefix:
 *  - an explicit table map (forum_channels/members/messages + the per-space core
 *    reactions/mentions/attachments tables, all forum_*), so the physical names
 *    are git-visible and the side-table migrations can target them in P2;
 *  - a CONCRETE model map (D13) of thin per-space models under Models/Space/ —
 *    NOT runtime-$table — so the core repositories rehydrate forum rows to the
 *    right table across jobs, broadcasts and Scout.
 *
 * The id strategy is uuid7 (the global default, matching the channels key type the
 * forum side-tables share). The channel type stays the forum's `forum_topic`.
 *
 * The space name is read from config('chatom-forum.space') — the SINGLE source the provider,
 * the per-space models and the side-table migrations all share — so a host app may
 * rename it to any DEDICATED name before the SpaceDefinitions is built. It must NOT be
 * 'default': the forum requires its own space, and sharing the default messenger space
 * is unsupported in v1 (rejected fail-fast below), not a silent UnknownSpaceException.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
class ForumSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        $name = (string) config('chatom-forum.space', 'forum');

        if ($name === 'default') {
            throw ForumSpaceMisconfiguredException::sharesDefaultSpace();
        }

        $forum = $space
            ->id($name)
            ->channelType((string) config('chatom-forum.channel_type', 'forum_topic'))
            ->idStrategy((string) config('chatom.ids.default', 'uuid7'))
            ->tables([
                'channels' => "{$name}_channels",
                'members' => "{$name}_members",
                'messages' => "{$name}_messages",
                'reactions' => "{$name}_reactions",
                'attachments' => "{$name}_attachments",
                'mentions' => "{$name}_mentions",
            ])
            ->models([
                'channel' => ForumChannel::class,
                'member' => ForumMember::class,
                'message' => ForumMessage::class,
                'reaction' => ForumReaction::class,
                'attachment' => ForumAttachment::class,
                'mention' => ForumMention::class,
            ])
            ->features([
                'reactions' => true,
                'attachments' => true,
                'threads' => true,
                // Pins are NOT a forum facet — drop the table so the builder does
                // not fall back to the shared default chatom_pins (no map entry).
                'pins' => false,
            ]);

        $connection = config('chatom-forum.connection');

        if (is_string($connection) && $connection !== '') {
            $forum->connection($connection);
        }

        return $forum;
    }
}
