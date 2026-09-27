<?php

declare(strict_types=1);

namespace Chatom\Actors\Enums;

use Chatom\Attributes\Api;

/** Kind of an actor type; the server derives an event's `origin` from the sender's kind. */
#[Api(since: '1.0')]
enum ActorKind: string
{
    case Human = 'human';
    case Agent = 'agent';
}
