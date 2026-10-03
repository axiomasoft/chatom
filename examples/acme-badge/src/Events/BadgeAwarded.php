<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Events;

final readonly class BadgeAwarded
{
    public const string FAMILY = 'acme.badge.awarded';

    public function __construct(public string $space, public string $messageId, public string $instanceId, public string $title) {}
}
