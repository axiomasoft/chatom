<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MessageTransition
{
    public function __construct(
        public Channel $channel,
        public ?Message $message,
        public ?string $space,
    ) {}
}
