<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Repair;

use Chatom\Repair\Contracts\Projection;

/** The projections acme.badge owns. */
enum BadgeProjection: string implements Projection
{
    /** Badge award rows: each title is non-empty, as the badge.reject-empty stage guarantees on write. */
    case Awards = 'PRJ-ACME-BADGE-AWARDS';
}
