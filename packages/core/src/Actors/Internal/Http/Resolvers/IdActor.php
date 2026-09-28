<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Http\Resolvers;

use Chatom\Actors\Contracts\Actor;

/**
 * A minimal Actor carrying only an id. Membership operations (add/remove a
 * member by id) identify the target purely by getChatomId(); the access layer
 * wraps a request-supplied id in this adapter so the services keep taking a
 * Actor object rather than a bare id, without forcing the HTTP layer to load
 * the full target model just to seat or unseat them.
 */
final readonly class IdActor implements Actor
{
    public function __construct(
        private string|int $id,
    ) {}

    public function getChatomId(): string|int
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return (string) $this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
