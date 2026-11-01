<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Data\ResponseIdentity;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Spaces\Data\SpaceId;

/** Safe defaults while external owner adapters are unavailable. Ordinary human messages need no AI dependency. */
final class UnavailableOwners implements AssistantDirectory, OwnerVisibility, ResponseAuthority
{
    public function resolveMany(array $ids): array
    {
        return [];
    }

    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        return [];
    }

    public function permits(SpaceId $space, ChannelId $channel, ActorRef $actor, ResponseIdentity $response, MessageDocument $content): bool
    {
        return false;
    }
}
