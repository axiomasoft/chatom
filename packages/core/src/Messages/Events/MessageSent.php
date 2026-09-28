<?php

declare(strict_types=1);

namespace Chatom\Messages\Events;

use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;

/**
 * The fact that a message was accepted by the server and persisted. Fired after
 * PersistMessage, carrying both the stored Message and the originating command.
 * Side-effect listeners (agents, integrations) react to this, not to the
 * cancellable MessageSending.
 */
final readonly class MessageSent
{
    public function __construct(
        public Message $message,
        public SendMessageInput $data,
    ) {}
}
