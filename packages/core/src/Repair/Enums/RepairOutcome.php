<?php

declare(strict_types=1);

namespace Chatom\Repair\Enums;

use Chatom\Attributes\Spi;

/**
 * A24 outcomes for AUD-REPAIR / AUD-REDRIVE (D25).
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum RepairOutcome: string
{
    case DryRun = 'dry-run';
    case Applied = 'applied';
    case Refused = 'refused';
    case Suppressed = 'suppressed';
    case Delivered = 'delivered';
}
