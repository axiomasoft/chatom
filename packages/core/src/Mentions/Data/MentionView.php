<?php

declare(strict_types=1);

namespace Chatom\Mentions\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Api;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;

#[Api(since: '1.0')]
final readonly class MentionView
{
    public function __construct(
        public MessageId $message,
        public ChannelId $channel,
        public ActorRef $mentioned,
        public DateTimeImmutable $createdAt,
    ) {}
}
