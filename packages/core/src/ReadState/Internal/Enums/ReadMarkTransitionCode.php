<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Enums;

/**
 * Domain outcome of one read.mark transition (P05.5 / transition-contract).
 */
enum ReadMarkTransitionCode: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case Rejected = 'rejected';

    public function emitsFact(): bool
    {
        return $this === self::Created;
    }
}
