<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Pins;

use Chatom\Enums\Pins\PinTransitionCode;
use Chatom\Exceptions\ChatomException;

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
