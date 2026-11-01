<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\SourceReference;
use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;

/** External owner contract, not an implemented Files/knowledge/Actions API. No URL, bytes or raw retrieval returned. */
interface OwnerVisibility
{
    /**
     * @param  list<SourceReference>  $sources
     * @return array<string, bool> SourceReference::key() => current display grant. Missing means deny.
     */
    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array;
}
