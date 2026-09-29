<?php

declare(strict_types=1);

namespace Chatom\Audit\Enums;

use Chatom\Attributes\Spi;

/**
 * Closed A24 actions (D25 AUD-*).
 *
 * @api
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum AuditAction: string
{
    case Role = 'AUD-ROLE';
    case Remove = 'AUD-REMOVE';
    case Moderate = 'AUD-MODERATE';
    case Endpoint = 'AUD-ENDPOINT';
    case Repair = 'AUD-REPAIR';
    case Redrive = 'AUD-REDRIVE';
}
