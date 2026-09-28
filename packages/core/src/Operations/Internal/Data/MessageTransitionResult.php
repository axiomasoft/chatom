<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Data;

use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Models\Message;

/**
 * Typed outcome of one message command after locks are held (P05.3).
 */
final readonly class MessageTransitionResult
{
    public function __construct(
        public MessageTransitionCode $code,
        public ?Message $message = null,
    ) {}

    public static function unchanged(Message $message): self
    {
        return new self(code: MessageTransitionCode::Unchanged, message: $message);
    }

    public static function created(Message $message): self
    {
        return new self(code: MessageTransitionCode::Created, message: $message);
    }

    public static function rejected(MessageTransitionCode $code): self
    {
        return new self(code: $code);
    }
}
