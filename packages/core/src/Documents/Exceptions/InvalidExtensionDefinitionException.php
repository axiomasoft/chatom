<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised when a node definition of the legacy registration bridge is malformed (an out-of-set storage, reference
 * policy or node kind, or an interactive node without a handler), so a typo fails fast at boot rather than silently
 * producing a definition the validator can never honour.
 */
#[Api(since: '1.0')]
final class InvalidExtensionDefinitionException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::InvalidExtensionDefinition->value, ErrorCode::InvalidExtensionDefinition->category(), $message, $context);
    }
}
