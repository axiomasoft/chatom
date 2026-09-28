<?php

declare(strict_types=1);

namespace Chatom\Channels\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

#[Api(since: '1.0')]
final class InvalidChannelTypeException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::InvalidChannelType->value, ErrorCode::InvalidChannelType->category(), $message, $context);
    }
}
