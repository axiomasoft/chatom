<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when an ExtensionTypeDefinition is built with a malformed slug or an
 * out-of-set enum-ish field (storage, referencePolicy, nodeKind). Caught at the
 * config boundary so a typo in the `nodes` block fails fast at boot rather
 * than silently producing a definition the validator can never honour.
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
