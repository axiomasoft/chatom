<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageView;
use Chatom\Spaces\Data\SpaceId;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentTrigger
{
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MessageView $message,
        public ActorRef $agent,
        public string $channelType = 'messaging',
        public int $depth = 0,
    ) {}
}
