<?php

declare(strict_types=1);

namespace Chatom\Reactions\Pipeline;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ReactionMutation
{
    public function __construct(
        public string $channelId,
        public string $messageId,
        public string $actorId,
        public string $emoji,
        public ?string $reactionId = null,
    ) {}
}
