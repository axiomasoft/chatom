<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Messages\Message;
use RuntimeException;

/**
 * A per-send mutable holder threaded through the send pipeline alongside the
 * SendMessageData command. The pipeline payload stays the immutable command DTO
 * (so MessagePipe::handle keeps typing SendMessageData); the persisted Message
 * is recorded here by PersistMessage so the side-effect pipes after the boundary
 * (Broadcast / Webhooks / Notify) and the MessageService can read it.
 *
 * One instance per send (bound fresh by the runner), never a singleton.
 */
final class SendContext
{
    private ?Message $message = null;

    public function setMessage(Message $message): void
    {
        $this->message = $message;
    }

    /**
     * Whether PersistMessage has already stored the message (i.e. we are past
     * the boundary). Side-effect pipes guard on this to no-op pre-boundary.
     */
    public function hasMessage(): bool
    {
        return $this->message instanceof Message;
    }

    /**
     * The persisted message. Only valid after PersistMessage; calling it before
     * the boundary is a programming error.
     */
    public function message(): Message
    {
        return $this->message
            ?? throw new RuntimeException('No message has been persisted in this send context yet.');
    }
}
