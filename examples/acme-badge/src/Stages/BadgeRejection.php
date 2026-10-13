<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Stages;

use Chatom\Messages\Contracts\RejectionReason;

/** Why the badge plugin rejects a message; codes carry the plugin id, so they never collide with core or another plugin. */
enum BadgeRejection: string implements RejectionReason
{
    case Empty = 'acme.badge.empty';

    public function code(): string
    {
        return $this->value;
    }
}
