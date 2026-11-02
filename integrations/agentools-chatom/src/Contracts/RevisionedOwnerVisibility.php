<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\SourceReference;
use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;

interface RevisionedOwnerVisibility extends OwnerVisibility
{
    /** Missing/denied refs have no version. A version never substitutes for a grant.
     * @param list<SourceReference> $sources
     * @return array<string,?int> */
    public function revisions(SpaceId $space, ActorRef $viewer, array $sources): array;
}
