<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Enums;

/**
 * How a message row received its channel position.
 */
enum PositionSource: string
{
    case Commit = 'commit';
    case Backfill = 'backfill';
}
