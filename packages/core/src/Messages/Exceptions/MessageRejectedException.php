<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised by a MessagePipe to abort the send pipeline. The reason is a
 * machine-readable code surfaced to the caller (and mapped to 422).
 */
final class MessageRejectedException extends ChatomException
{
    public function __construct(
        private readonly string $reason,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
