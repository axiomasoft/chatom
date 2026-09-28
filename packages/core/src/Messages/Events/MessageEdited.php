<?php

declare(strict_types=1);

namespace Chatom\Messages\Events;

use Chatom\Messages\Models\Message;

/**
 * The fact that a message body (or extra data) was edited. Carries the updated
 * Message; the original body is intentionally not retained in core (edit history
 * is a SaaS concern — here only edited_at marks the change).
 */
final readonly class MessageEdited
{
    public function __construct(
        public Message $message,
    ) {}
}
