<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when an actor exceeds the allowed rate. Carries the cooldown in
 * seconds for the Retry-After header (mapped to 429).
 */
final class RateLimitExceededException extends ChatomException
{
    public function __construct(
        private readonly int $retryAfter,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : "Rate limit exceeded, retry after {$retryAfter}s.");
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
