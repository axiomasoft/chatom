<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\ReadState\Events\MessagesRead;
use Chatom\ReadState\Internal\Data\ReadWatermarkAdvanceResult;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;

/**
 * Read-state as a cursor, NOT a row per message (F7). A member carries one
 * last_read_position / last_read_message_id / last_read_at pointer plus a
 * denormalised unread_count; marking read advances the watermark atomically and
 * resets the counter. Unread and readBy compare commit positions (D20), never
 * wall-clock timestamps.
 */
final readonly class ReadReceiptService
{
    public function __construct(
        private SpaceTransactions $transactions,
        private ChannelRepository $channels,
        private MessageRepository $messages,
        private Dispatcher $events,
        private SpaceRegistry $spaces,
        private ActorDirectory $actors,
        private ScopeResolver $scopes,
    ) {}

    /**
     * Advance a reader's watermark to a message (default: the channel's latest) and
     * reset their unread counter, then fire MessagesRead only on a real advance.
     *
     * When {@see $requestedMessageId} is set but {@see $upTo} is null, the target is
     * treated as unknown and the mark is rejected without substituting the latest.
     */
    public function markRead(
        Channel $channel,
        Actor $reader,
        ?Message $upTo = null,
        ?string $requestedMessageId = null,
    ): void {
        $space = $this->spaceOf($channel);
        $channelId = (string) $channel->getKey();

        if ($requestedMessageId !== null && ! $upTo instanceof Message) {
            return;
        }

        $result = $this->transactions->run($this->spaces->get($space ?? 'default')->spaceId(),
            function () use ($reader, $upTo, $space, $channelId): ReadWatermarkAdvanceResult {
                $member = $this->channels->lockMemberForReadMark(
                    channelId: $channelId,
                    userId: $reader->getChatomId(),
                    space: $space,
                );

                if (! $member instanceof ChannelMember) {
                    return ReadWatermarkAdvanceResult::rejected();
                }

                // A caller may hold a model loaded before a concurrent delete or
                // moderation transition. Resolve its current state on this space.
                $target = $upTo instanceof Message
                    ? $this->messages->find(id: (string) $upTo->getKey(), space: $space)
                    : $this->messages->latestInChannel(channelId: $channelId, space: $space);

                if (! $target instanceof Message) {
                    return ReadWatermarkAdvanceResult::rejected();
                }

                if (! $this->isReadableTarget($target, $channelId)) {
                    return ReadWatermarkAdvanceResult::rejected();
                }

                $advanced = $this->channels->advanceReadWatermark(
                    member: $member,
                    targetPosition: (int) $target->getAttribute('position'),
                    lastReadMessageId: (string) $target->getKey(),
                    readAt: now(),
                    space: $space,
                );

                if ($advanced->code->emitsFact() && $advanced->lastReadMessageId !== null) {
                    OutboundIntent::stage(
                        space: $this->spaces->get($space ?? 'default'),
                        event: OutboxEvent::MessageRead,
                        eventId: 'message.read:'.$channelId.':'.$reader->getChatomId().':'.$advanced->lastReadMessageId,
                        payload: [
                            'channel_id' => $channelId,
                            'message_id' => $advanced->lastReadMessageId,
                        ],
                        topic: $channelId,
                    );
                }

                return $advanced;
            },
        );

        if ($result->code->emitsFact() && $result->lastReadMessageId !== null) {
            $this->events->dispatch(new MessagesRead(
                space: SpaceId::from($this->scopes->spaceIdFromModel($channel)),
                channel: ChannelId::from($channel->getKey()),
                reader: $this->actors->refOf($reader),
                lastRead: MessageId::from($result->lastReadMessageId),
            ));
        }
    }

    /**
     * Unread message count for an actor in a channel, computed from their private
     * mark (F7): commit positions after last_read_position, excluding their own,
     * silent and soft-deleted messages. Zero when the actor is not an active member.
     */
    public function unreadCount(Channel $channel, Actor $actor): int
    {
        return $this->unreadCountForActorId($channel, $actor->getChatomId());
    }

    public function unreadCountForActorId(Channel $channel, string|int $actorId): int
    {
        $space = $this->spaceOf($channel);
        $channelId = (string) $channel->getKey();

        $member = $this->channels->memberOf(
            channelId: $channelId,
            userId: $actorId,
            space: $space,
        );

        if (! $member instanceof ChannelMember) {
            return 0;
        }

        return $this->messages->countUnread(
            channelId: $channelId,
            readerId: $actorId,
            afterPosition: $this->cursorPosition($member),
            space: $space,
        );
    }

    /**
     * Total unread across every channel the actor is an active member of, summed
     * from each channel's private mark.
     */
    public function totalUnread(Actor $actor, ?string $space = null): int
    {
        return $this->totalUnreadForActorId($actor->getChatomId(), $space);
    }

    public function totalUnreadForActorId(string|int $actorId, ?string $space = null): int
    {
        return $this->channels->totalUnreadForUser(
            userId: $actorId,
            space: $space,
        );
    }

    /**
     * Active members who have read a message — those whose watermark reached at
     * or past its commit position. The sender is excluded.
     *
     * @return Collection<int, ChannelMember>
     */
    public function readBy(Message $message): Collection
    {
        if ($message->trashed() || $message->status->isHiddenFromStream()) {
            return collect();
        }

        $channelId = (string) $message->getAttribute('channel_id');
        $space = $message->getAttribute('space');
        $space = is_string($space) ? $space : null;
        $messagePosition = (int) $message->getAttribute('position');
        $senderId = (string) $message->getAttribute('sender_id');

        return $this->channels->activeMembers(channelId: $channelId, space: $space)
            ->reject(fn (ChannelMember $member): bool => (string) $member->getAttribute('user_id') === $senderId)
            ->filter(function (ChannelMember $member) use ($messagePosition): bool {
                $position = $this->cursorPosition($member);

                return $position !== null && $position >= $messagePosition;
            })
            ->values();
    }

    private function isReadableTarget(Message $message, string $channelId): bool
    {
        if ($message->trashed() || $message->status->isHiddenFromStream()) {
            return false;
        }

        return (string) $message->getAttribute('channel_id') === $channelId;
    }

    private function cursorPosition(ChannelMember $member): ?int
    {
        $position = $member->getAttribute('last_read_position');

        return $position === null ? null : (int) $position;
    }

    private function spaceOf(Channel $channel): ?string
    {
        $space = $channel->getAttribute('space');

        return is_string($space) ? $space : null;
    }
}
