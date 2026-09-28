<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Views;

use Chatom\Actors\Internal\Services\ActorRefs;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Pins\Data\PinView;
use Chatom\Pins\Models\Pin;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class PinViewMapper
{
    public function __construct(private ActorRefs $actors) {}

    public function map(Pin $pin): PinView
    {
        $pinnedAt = $pin->getAttribute('pinned_at');

        return new PinView(
            channel: ChannelId::from($pin->getAttribute('channel_id')),
            message: MessageId::from($pin->getAttribute('message_id')),
            pinnedBy: $this->actors->fromStoredId($pin->getAttribute('pinned_by')),
            pinnedAt: $pinnedAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($pinnedAt)
                : new DateTimeImmutable('@0'),
        );
    }
}
