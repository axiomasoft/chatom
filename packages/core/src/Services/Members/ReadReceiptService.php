<?php

declare(strict_types=1);

namespace Chatom\Services\Members;

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Events\Members\MessagesRead;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;

/**
 * Read-state as a cursor, NOT a row per message (F7). A member carries one
 * last_read_message_id / last_read_at pointer plus a denormalised unread_count;
 * marking read advances the pointer and resets the counter — there is no per-
 * recipient fan-out and no detailed-reads table. Unread is computed on demand
 * from the cursor, excluding the reader's own messages, silent messages and
 * soft-deleted rows.
 */
final readonly class ReadReceiptService
{
    public function __construct(
        private ChannelRepository $channels,
        private MessageRepository $messages,
        private Dispatcher $events,
    ) {}

    /**
     * Advance a reader's cursor to a message (default: the channel's latest) and
     * reset their unread counter, then fire MessagesRead. A no-op when the reader
     * is not an active member or the channel has no messages.
     *
     * MessagesRead is a state-transition fact, not a request: it fires ONLY when
     * the cursor actually moves forward (parity with PresenceService). Re-marking
     * the position the member already holds advances nothing and stays silent, so
     * realtime listeners and read-receipt fan-out never see a spurious read.
     */
    public function markRead(Channel $channel, Chatable $reader, ?Message $upTo = null): void
    {
        $panel = $this->panelOf($channel);
        $channelId = (string) $channel->getKey();

        $member = $this->channels->memberOf(
            channelId: $channelId,
            userId: $reader->getChatomId(),
            panel: $panel,
        );

        if ($member === null) {
            return;
        }

        $target = $upTo ?? $this->messages->latestInChannel(channelId: $channelId, panel: $panel);

        if ($target === null) {
            return;
        }

        $lastReadMessageId = (string) $target->getKey();
        $advanced = $this->cursorMessageId($member) !== $lastReadMessageId;

        $this->channels->markMemberRead(
            member: $member,
            lastReadMessageId: $lastReadMessageId,
            readAt: now(),
        );

        if ($advanced) {
            $this->events->dispatch(new MessagesRead(
                channel: $channel,
                reader: $reader,
                lastReadMessageId: $lastReadMessageId,
            ));
        }
    }

    /**
     * Unread message count for an actor in a channel, computed from their cursor
     * (F7): messages after last_read_message_id, excluding their own, silent and
     * deleted messages. Zero when the actor is not an active member.
     */
    public function unreadCount(Channel $channel, Chatable $actor): int
    {
        $panel = $this->panelOf($channel);
        $channelId = (string) $channel->getKey();

        $member = $this->channels->memberOf(
            channelId: $channelId,
            userId: $actor->getChatomId(),
            panel: $panel,
        );

        if ($member === null) {
            return 0;
        }

        return $this->messages->countUnread(
            channelId: $channelId,
            readerId: $actor->getChatomId(),
            afterMessageId: $this->cursorMessageId($member),
            panel: $panel,
        );
    }

    /**
     * Total unread across every channel the actor is an active member of, summed
     * from each channel's cursor.
     */
    public function totalUnread(Chatable $actor, ?string $panel = null): int
    {
        return $this->channels->membershipsOf(userId: $actor->getChatomId(), panel: $panel)
            ->sum(fn (ChannelMember $member): int => $this->messages->countUnread(
                channelId: (string) $member->getAttribute('channel_id'),
                readerId: $actor->getChatomId(),
                afterMessageId: $this->cursorMessageId($member),
                panel: $panel,
            ));
    }

    /**
     * The active members who have read a message — those whose cursor reached at
     * or past it (last_read_at >= the message's created_at). Derived from member
     * cursors, never a detailed-reads table (F7).
     *
     * For very large channels this is an aggregate over active members; callers
     * that need a bounded list should page the active-member set themselves. The
     * sender is excluded.
     *
     * @return Collection<int, ChannelMember>
     */
    public function readBy(Message $message): Collection
    {
        $channelId = (string) $message->getAttribute('channel_id');
        $panel = $message->getAttribute('panel');
        $panel = is_string($panel) ? $panel : null;

        $createdAt = $message->getAttribute('created_at');
        $senderId = (string) $message->getAttribute('sender_id');

        return $this->channels->activeMembers(channelId: $channelId, panel: $panel)
            ->reject(fn (ChannelMember $member): bool => (string) $member->getAttribute('user_id') === $senderId)
            ->filter(function (ChannelMember $member) use ($createdAt): bool {
                $lastReadAt = $member->last_read_at;

                return $lastReadAt !== null && $lastReadAt->greaterThanOrEqualTo($createdAt);
            })
            ->values();
    }

    /**
     * The reader's cursor message id, or null when they have not read anything.
     */
    private function cursorMessageId(ChannelMember $member): ?string
    {
        $cursor = $member->getAttribute('last_read_message_id');

        return $cursor !== null ? (string) $cursor : null;
    }

    /**
     * The panel a channel lives on, read from its discriminator column (null for
     * the default panel).
     */
    private function panelOf(Channel $channel): ?string
    {
        $panel = $channel->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
