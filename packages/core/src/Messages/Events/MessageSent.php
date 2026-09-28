<?php

declare(strict_types=1);

namespace Chatom\Messages\Events;

use Chatom\Attributes\Api;
use Chatom\Messages\Data\MessageView;
use Chatom\Spaces\Data\SpaceId;

#[Api(since: '1.0')]
final readonly class MessageSent
{
    public function __construct(
        public SpaceId $space,
        public MessageView $message,
        public ?string $clientMessageId = null,
    ) {}
}
