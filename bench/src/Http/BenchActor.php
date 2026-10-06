<?php

declare(strict_types=1);

namespace Chatom\Bench\Http;

use Chatom\Actors\Contracts\Actor;

/** The identity behind `X-Bench-Actor`: just an id, there is no user table in the bench app. */
final readonly class BenchActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Bench '.$this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
