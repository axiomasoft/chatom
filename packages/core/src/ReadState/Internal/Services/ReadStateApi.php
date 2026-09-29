<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Internal\Services\ActorRefs;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\ReadBy;
use Chatom\ReadState\Data\TotalUnread;
use Chatom\ReadState\Data\UnreadCount;

final readonly class ReadStateApi implements ReadState
{
    public function __construct(
        private ReadReceiptService $readState,
        private ChannelRepository $channels,
        private MessageRepository $messages,
        private ActorDirectory $actors,
        private ActorRefs $refs,
    ) {}

    public function markRead(MarkRead $command): void
    {
        $channel = $this->channel($command->channel->value, $command->space?->value);
        $message = $command->upTo instanceof MessageId ? $this->message($command->upTo->value, $command->space?->value) : null;
        $this->readState->markRead(
            channel: $channel,
            reader: $this->actors->resolve($command->reader),
            upTo: $message,
            requestedMessageId: $command->upTo?->value,
        );
    }

    public function unreadCount(UnreadCount $query): int
    {
        return $this->readState->unreadCountForActorId(
            $this->channel($query->channel->value, $query->space?->value),
            $query->actor->id,
        );
    }

    public function totalUnread(TotalUnread $query): int
    {
        return $this->readState->totalUnreadForActorId(
            $query->actor->id,
            $query->space?->value,
        );
    }

    public function readBy(ReadBy $query): array
    {
        return $this->readState->readBy($this->message($query->message->value, $query->space?->value))
            ->map(fn (ChannelMember $member): ActorRef => $this->refs->fromStoredId($member->getAttribute('user_id')))
            ->values()
            ->all();
    }

    private function channel(string $id, ?string $space): Channel
    {
        return $this->channels->find($id, $space)
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
    }

    private function message(string $id, ?string $space): Message
    {
        return $this->messages->find($id, $space)
            ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
    }
}
