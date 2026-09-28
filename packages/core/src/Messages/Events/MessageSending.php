<?php

declare(strict_types=1);

namespace Chatom\Messages\Events;

use Chatom\Messages\Internal\Data\SendMessageInput;

/**
 * Fired before a message enters the send pipeline. Cancellable: a listener may
 * return false to abort the send (Event::until short-circuits on the first
 * non-null return), letting a consumer veto a message without a custom pipe.
 *
 * Carries the command DTO only — no Message exists yet.
 */
final readonly class MessageSending
{
    public function __construct(
        public SendMessageInput $data,
    ) {}
}
