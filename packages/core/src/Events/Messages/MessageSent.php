<?php

declare(strict_types=1);

namespace Chatom\Events\Messages;

use Chatom\Data\Messages\SendMessageData;
use Chatom\Models\Messages\Message;

/**
 * The fact that a message was accepted by the server and persisted. Fired after
 * PersistMessage, carrying both the stored Message and the originating command.
 * Side-effect listeners (agents, integrations) react to this, not to the
 * cancellable MessageSending.
 */
final class MessageSent
{
    public function __construct(
        public readonly Message $message,
        public readonly SendMessageData $data,
    ) {}
}
