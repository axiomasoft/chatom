<?php

declare(strict_types=1);

namespace Chatom\Poll\Enums;

use Chatom\Attributes\Spi;
use Chatom\Repair\Contracts\Projection;

/** The derived values the poll plugin can verify and rebuild with chatom:repair. */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum PollProjection: string implements Projection
{
    /** Per-option vote tallies. */
    case Tally = 'PRJ-POLL-TALLY';
}
