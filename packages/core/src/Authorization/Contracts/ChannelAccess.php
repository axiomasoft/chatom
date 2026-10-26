<?php

declare(strict_types=1);

namespace Chatom\Authorization\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Authorization\Data\AccessDecision;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Spaces\Data\SpaceId;

#[Spi(kind: SpiKind::Call, since: '1.0')]
/** Read-only access. Operation-bound lock/reauthorize are a separate implementation step. */
interface ChannelAccess
{
    public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool;

    public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision;
}
