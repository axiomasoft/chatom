<?php

declare(strict_types=1);

namespace Chatom\ReadState\Pipeline;

use Chatom\Attributes\Spi;

#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class ReadMutation
{
    public function __construct(public string $channelId, public string $readerId, public string $lastReadMessageId) {}
}
