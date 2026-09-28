<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Messages\Enums\MessageTransitionCode;

/**
 * Raised when a message command is rejected under lock (P05.3, D14).
 */
final class MessageTransitionException extends ChatomException
{
    public function __construct(
        public readonly MessageTransitionCode $outcome,
        string $message,
    ) {
        parent::__construct($message);
    }
}
