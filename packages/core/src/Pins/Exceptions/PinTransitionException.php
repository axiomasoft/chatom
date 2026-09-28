<?php

declare(strict_types=1);

namespace Chatom\Pins\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Pins\Enums\PinTransitionCode;

/**
 * Raised when a pin command is rejected under lock (P05.4).
 */
final class PinTransitionException extends ChatomException
{
    public function __construct(
        public readonly PinTransitionCode $outcome,
        string $message,
    ) {
        parent::__construct($message);
    }
}
