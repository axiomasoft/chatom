<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when a composed send pipeline omits or reorders a mandatory stage
 * (validation, authorization, persistence). Checked before the transaction opens.
 */
#[Api(since: '1.0')]
final class InvalidPipelineException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::InvalidPipeline->value, ErrorCode::InvalidPipeline->category(), $message, $context);
    }
}
