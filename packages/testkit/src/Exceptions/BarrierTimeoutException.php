<?php

declare(strict_types=1);

namespace Chatom\Testkit\Exceptions;

use Chatom\Attributes\Spi;
use RuntimeException;

#[Spi(kind: Spi::CALL, since: '1.0')]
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
