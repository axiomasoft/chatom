<?php

declare(strict_types=1);

namespace Chatom\Actors\Enums;

use Chatom\Attributes\Api;

#[Api(since: '1.0')]
enum ActorKind: string
{
    case Human = 'human';
    case Agent = 'agent';
}
