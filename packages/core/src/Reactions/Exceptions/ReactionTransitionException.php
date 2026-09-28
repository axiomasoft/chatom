<?php

declare(strict_types=1);

namespace Chatom\Reactions\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use LogicException;

/**
 * Raised when a reaction command is rejected under lock (P05.4).
 */
#[Api(since: '1.0')]
final class ReactionTransitionException extends ChatomException
{
    public static function fromOutcome(string $outcome, string $message): self
    {
        $code = ErrorCode::tryFrom($outcome)
            ?? throw new LogicException("Transition outcome [{$outcome}] is not an error identity.");

        return new self($code->value, $code->category(), $message);
    }
}
