<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use Chatom\Actors\Contracts\Actor;

final readonly class AssistantActor implements Actor
{
    public function __construct(public string $id, public string $name) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
