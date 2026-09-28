<?php

declare(strict_types=1);

namespace Chatom\Pins\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Api;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;

#[Api(since: '1.0')]
final readonly class PinView
{
    public function __construct(
        public ChannelId $channel,
        public MessageId $message,
        public ActorRef $pinnedBy,
        public DateTimeImmutable $pinnedAt,
    ) {}
}
