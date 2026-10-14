<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;

/** A host namer, e.g. for a socket gateway that has its own channel scheme. */
final readonly class AcmeChannelNamer implements ChannelNamer
{
    public function channel(SpaceId $chatSpace, string $chatChannel): string
    {
        return 'acme-rt.'.$chatSpace->value.'.'.$chatChannel;
    }

    public function presence(SpaceId $chatSpace, string $chatChannel): string
    {
        return 'acme-rt-presence.'.$chatSpace->value.'.'.$chatChannel;
    }

    public function user(ActorRef $who): string
    {
        return 'acme-rt-user.'.$who->type.'.'.$who->id;
    }
}
