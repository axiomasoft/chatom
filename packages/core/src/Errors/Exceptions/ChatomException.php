<?php

declare(strict_types=1);

namespace Chatom\Errors\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCategory;
use Chatom\Errors\Enums\ErrorCode;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Root of every chatom failure. Machine identity is errorCode() (the wire `code`), never the class name:
 * core codes are ErrorCode values, a companion uses "<package_slug>.<code>" from its own enum.
 * context() carries identifiers and limits only — never secrets or payloads.
 */
#[Api(since: '1.0')]
abstract class ChatomException extends RuntimeException
{
    private const string CODE = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$/';

    private const string SECRET_KEY = '/(secret|token|password|signature|credential|authorization|api_?key)/i';

    /**
     * @param  array<string, scalar|null>  $context
     */
    public function __construct(
        private readonly string $errorCode,
        private readonly ErrorCategory $category,
        string $message,
        private readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        if (preg_match(self::CODE, $errorCode) !== 1) {
            throw new InvalidArgumentException("Error code [{$errorCode}] must be snake_case, optionally \"<package>.<code>\".");
        }
        foreach ($context as $key => $value) {
            if (preg_match(self::SECRET_KEY, (string) $key) === 1 || ! $this->isSafeDiagnosticValue($value)) {
                throw new InvalidArgumentException("Error context key [{$key}] is not a safe scalar diagnostic.");
            }
        }
        parent::__construct($message, 0, $previous);
    }

    private function isSafeDiagnosticValue(mixed $value): bool
    {
        return is_scalar($value) || $value === null;
    }

    final public function errorCode(): string
    {
        return $this->errorCode;
    }

    final public function category(): ErrorCategory
    {
        return $this->category;
    }

    /** @return array<string, scalar|null> */
    final public function context(): array
    {
        return $this->context;
    }

    final public function is(ErrorCode $code): bool
    {
        return $this->errorCode === $code->value;
    }
}
