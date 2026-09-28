<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Forum\Exceptions\ForumPanelMisconfiguredException;
use Chatom\Forum\Internal\Models\ForumAttachment;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMention;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Models\ForumReaction;
use Chatom\Spaces\ChatPanelProvider;
use Chatom\Spaces\Panel;

/**
 * The forum's OWN chatom panel (D12 per-panel opt-in). The forum is a distinct,
 * long-lived domain, so its conversational state lives in isolated forum_* tables
 * rather than the shared default-panel chatom_* schema — keeping forum channels,
 * posts, members and the per-message reactions/mentions/attachments fully
 * separate from the default chat messenger.
 *
 * The panel declares EXPLICIT maps rather than a bare prefix:
 *  - an explicit table map (forum_channels/members/messages + the per-panel core
 *    reactions/mentions/attachments tables, all forum_*), so the physical names
 *    are git-visible and the side-table migrations can target them in P2;
 *  - a CONCRETE model map (D13) of thin per-panel models under Models/Panel/ —
 *    NOT runtime-$table — so the core repositories rehydrate forum rows to the
 *    right table across jobs, broadcasts and Scout.
 *
 * The id strategy is uuid7 (the global default, matching the channels key type the
 * forum side-tables share). The channel type stays the forum's `forum_topic`.
 *
 * The panel name is read from config('chatom-forum.panel') — the SINGLE source the provider,
 * the per-panel models and the side-table migrations all share — so a host app may
 * rename it to any DEDICATED name before the PanelRegistry is built. It must NOT be
 * 'default': the forum requires its own panel, and sharing the default messenger panel
 * is unsupported in v1 (rejected fail-fast below), not a silent UnknownPanelException.
 */
final class ForumPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $name = (string) config('chatom-forum.panel', 'forum');

        if ($name === 'default') {
            throw ForumPanelMisconfiguredException::sharesDefaultPanel();
        }

        $forum = $panel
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
