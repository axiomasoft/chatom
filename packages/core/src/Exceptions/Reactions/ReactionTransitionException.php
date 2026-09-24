<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Reactions;

use Chatom\Enums\Reactions\ReactionTransitionCode;
use Chatom\Exceptions\ChatomException;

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
