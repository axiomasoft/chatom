<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Support;

use Chatom\Actors\Contracts\Actor;

final readonly class BadgeActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Badge test user';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
