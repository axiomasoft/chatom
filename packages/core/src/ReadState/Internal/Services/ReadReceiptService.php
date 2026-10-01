<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\ReadState\Internal\Data\MarkReadInput;
use Chatom\Spaces\Internal\SpaceRegistry;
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
        private OperationRunner $runner,
        private OperationStarts $starts,
        private ChannelRepository $channels,
        private MessageRepository $messages,
        private SpaceRegistry $spaces,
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

        $target = $this->spaces->get($space);
        $this->runner->run($this->starts->for(
            operation: 'read.mark', space: $target, actor: $reader,
            command: new MarkReadInput(channelId: $channelId, space: $target->getId(), reader: $reader, upToMessageId: $upTo instanceof Message ? (string) $upTo->getKey() : null),
            channelType: $channel->type,
        ));
    }

    /**
     * Unread message count for an actor in a channel, computed from their private
     * mark (F7): commit positions after last_read_position, excluding their own,
     * silent and soft-deleted messages. Zero when the actor is not an active member.
     */
    public function unreadCount(Channel $channel, Actor $actor): int
    {
        return $this->unreadCountForActorId($channel, app(ActorDirectory::class)->refOf($actor));
    }

    public function unreadCountForActorId(Channel $channel, ActorRef $actorId): int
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
        return $this->totalUnreadForActorId(app(ActorDirectory::class)->refOf($actor), $space);
    }

    public function totalUnreadForActorId(ActorRef $actorId, ?string $space = null): int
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
        $space = $message->chatomSpaceId();
        $messagePosition = (int) $message->getAttribute('position');
        $senderId = ActorRef::of($message->getAttribute('sender_type'), $message->getAttribute('sender_id'));

        return $this->channels->activeMembers(channelId: $channelId, space: $space)
            ->reject(fn (ChannelMember $member): bool => ActorRef::of($member->getAttribute('user_type'), $member->getAttribute('user_id'))->equals($senderId))
            ->filter(function (ChannelMember $member) use ($messagePosition): bool {
                $position = $this->cursorPosition($member);

                return $position !== null && $position >= $messagePosition;
            })
            ->values();
    }

    private function cursorPosition(ChannelMember $member): ?int
    {
        $position = $member->getAttribute('last_read_position');

        return $position === null ? null : (int) $position;
    }

    private function spaceOf(Channel $channel): string
    {
        $space = $channel->chatomSpaceId();

        return $space;
    }
}
