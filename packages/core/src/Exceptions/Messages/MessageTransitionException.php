<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Messages;

use Chatom\Enums\Messages\MessageTransitionCode;
use Chatom\Exceptions\ChatomException;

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
