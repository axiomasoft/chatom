<?php

declare(strict_types=1);

namespace Chatom\Reactions\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Reactions\Enums\ReactionTransitionCode;

/**
 * Raised when a reaction command is rejected under lock (P05.4).
 */
final class ReactionTransitionException extends ChatomException
{
    public function __construct(
        public readonly ReactionTransitionCode $outcome,
        string $message,
    ) {
        parent::__construct($message);
    }
}
