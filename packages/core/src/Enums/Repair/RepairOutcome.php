<?php

declare(strict_types=1);

namespace Chatom\Enums\Repair;

/**
 * A24 outcomes for AUD-REPAIR / AUD-REDRIVE (D25).
 */
enum RepairOutcome: string
{
    case DryRun = 'dry-run';
    case Applied = 'applied';
    case Refused = 'refused';
    case Suppressed = 'suppressed';
    case Delivered = 'delivered';
}
