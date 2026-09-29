<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised by a validation stage to abort the send pipeline. The reason is a
 * machine-readable code surfaced to the caller (and mapped to 422).
 */
#[Api(since: '1.0')]
final class MessageRejectedException extends ChatomException
{
    public function __construct(
        private readonly string $reason,
        string $message = '',
    ) {
        parent::__construct(
            ErrorCode::MessageRejected->value,
            ErrorCode::MessageRejected->category(), $message !== '' ? $message : $reason,
            [],
        );
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
