<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Spaces\Data\SpaceId;

/** Exact operation-scoped owner preflight for an already trusted immutable response. */
interface ReferenceResponseAuthority extends ResponseAuthority
{
    public function permitsReference(SpaceId $space, ChannelId $channel, ActorRef $actor,
        ResponseIdentity $response, MessageDocument $content, SourceReference $source, ?int $revision): bool;
}
