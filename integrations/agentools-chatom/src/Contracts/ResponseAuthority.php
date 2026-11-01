<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\ResponseIdentity;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Spaces\Data\SpaceId;

/** External AgenTools contract: attest immutable response + actor/destination/content, never generate or deliver. */
interface ResponseAuthority
{
    public function permits(SpaceId $space, ChannelId $channel, ActorRef $actor, ResponseIdentity $response, MessageDocument $content): bool;
}
