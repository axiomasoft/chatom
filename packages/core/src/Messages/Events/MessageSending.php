<?php

declare(strict_types=1);

namespace Chatom\Messages\Events;

use Chatom\Attributes\Api;
use Chatom\Messages\Data\SendMessage;

#[Api(since: '1.0')]
final readonly class MessageSending
{
    /** A listener returning false vetoes the send before persistence. */
    public function __construct(
        public SendMessage $command,
    ) {}
}
