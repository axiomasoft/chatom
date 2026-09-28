<?php

declare(strict_types=1);

namespace Chatom\Configuration\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when configuration cannot be compiled into a runtime snapshot: unknown
 * core keys, missing FQCNs, invalid SQL identifiers, duplicate space ids, or a
 * malformed pipeline/model/strategy map. Compilation never opens a database.
 */
#[Api(since: '1.0')]
class InvalidConfigurationException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::InvalidConfiguration->value, ErrorCode::InvalidConfiguration->category(), $message, $context);
    }
}
