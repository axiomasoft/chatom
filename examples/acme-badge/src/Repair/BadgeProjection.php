<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Repair;

use Chatom\Repair\Contracts\Projection;

/** The projections acme.badge owns. */
enum BadgeProjection: string implements Projection
{
    /** Read projection of authoritative badge awards; repairing it never repeats a notification. */
    case Awards = 'PRJ-ACME-BADGE-AWARDS';
}
