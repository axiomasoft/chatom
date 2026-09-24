<?php

declare(strict_types=1);

namespace Chatom\Services\Members;

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Events\Members\MessagesRead;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Operations\ReadWatermarkAdvanceResult;
use Chatom\Panels\PanelRegistry;
use Chatom\Services\Webhooks\DeliveryIntent;
use Chatom\Support\PanelTransaction;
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
        private ChannelRepository $channels,
        private MessageRepository $messages,
        private Dispatcher $events,
        private PanelRegistry $panels,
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
        Chatable $reader,
        ?Message $upTo = null,
        ?string $requestedMessageId = null,
    ): void {
        $panel = $this->panelOf($channel);
        $channelId = (string) $channel->getKey();

        if ($requestedMessageId !== null && ! $upTo instanceof Message) {
            return;
        }

        $result = PanelTransaction::run(
            $this->panels->get($panel ?? 'default'),
            function () use ($reader, $upTo, $panel, $channelId): ReadWatermarkAdvanceResult {
                $member = $this->channels->lockMemberForReadMark(
                    channelId: $channelId,
                    userId: $reader->getChatomId(),
                    panel: $panel,
                );

                if (! $member instanceof ChannelMember) {
                    return ReadWatermarkAdvanceResult::rejected();
                }

                // A caller may hold a model loaded before a concurrent delete or
                // moderation transition. Resolve its current state on this panel.
                $target = $upTo instanceof Message
                    ? $this->messages->find(id: (string) $upTo->getKey(), panel: $panel)
                    : $this->messages->latestInChannel(channelId: $channelId, panel: $panel);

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
                    panel: $panel,
                );

                if ($advanced->code->emitsFact() && $advanced->lastReadMessageId !== null) {
                    DeliveryIntent::stage(
                        panel: $this->panels->get($panel ?? 'default'),
                        event: WebhookEvent::MessageRead,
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
                channel: $channel,
                reader: $reader,
                lastReadMessageId: $result->lastReadMessageId,
            ));
        }
    }

    /**
     * Unread message count for an actor in a channel, computed from their private
     * mark (F7): commit positions after last_read_position, excluding their own,
     * silent and soft-deleted messages. Zero when the actor is not an active member.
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

        if (! $member instanceof ChannelMember) {
            return 0;
        }

        return $this->messages->countUnread(
            channelId: $channelId,
            readerId: $actor->getChatomId(),
            afterPosition: $this->cursorPosition($member),
            panel: $panel,
        );
    }

    /**
     * Total unread across every channel the actor is an active member of, summed
     * from each channel's private mark.
     */
    public function totalUnread(Chatable $actor, ?string $panel = null): int
    {
        return $this->channels->membershipsOf(userId: $actor->getChatomId(), panel: $panel)
            ->sum(fn (ChannelMember $member): int => $this->messages->countUnread(
                channelId: (string) $member->getAttribute('channel_id'),
                readerId: $actor->getChatomId(),
                afterPosition: $this->cursorPosition($member),
                panel: $panel,
            ));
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
        $panel = $message->getAttribute('panel');
        $panel = is_string($panel) ? $panel : null;
        $messagePosition = (int) $message->getAttribute('position');
        $senderId = (string) $message->getAttribute('sender_id');

        return $this->channels->activeMembers(channelId: $channelId, panel: $panel)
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

    private function panelOf(Channel $channel): ?string
    {
        $panel = $channel->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
