<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MessageTransition
{
    public function __construct(
        public Channel $channel,
        public ?Message $message,
        public ?string $space,
    ) {}
}
