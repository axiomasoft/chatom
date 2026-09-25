<?php

declare(strict_types=1);

namespace Chatom\Enums\Audit;

/**
 * Closed A24 actions (D25 AUD-*).
 *
 * @api
 */
enum AuditAction: string
{
    case Role = 'AUD-ROLE';
    case Remove = 'AUD-REMOVE';
    case Moderate = 'AUD-MODERATE';
    case Endpoint = 'AUD-ENDPOINT';
    case Repair = 'AUD-REPAIR';
    case Redrive = 'AUD-REDRIVE';
}
