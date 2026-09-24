<?php

declare(strict_types=1);

namespace Chatom\Enums\Messages;

/**
 * How a message row received its channel position (D20).
 */
enum PositionSource: string
{
    case Commit = 'commit';
    case Backfill = 'backfill';
}
