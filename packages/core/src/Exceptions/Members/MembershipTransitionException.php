<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Members;

use Chatom\Enums\Members\MembershipTransitionCode;
use Chatom\Exceptions\ChatomException;

/**
 * Raised when a membership command is rejected under lock (P05.2).
 */
final class MembershipTransitionException extends ChatomException
{
    public function __construct(
        public readonly MembershipTransitionCode $outcome,
        string $message,
    ) {
        parent::__construct($message);
    }
}
