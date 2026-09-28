<?php

declare(strict_types=1);

namespace Chatom\Testkit\Concurrency;

use RuntimeException;

final class BarrierTimeoutException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        string $message,
        public readonly array $diagnostics = [],
    ) {
        parent::__construct($message);
    }
}
