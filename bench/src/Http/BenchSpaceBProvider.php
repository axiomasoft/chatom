<?php

declare(strict_types=1);

namespace Chatom\Bench\Http;

use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Spaces\BenchB\Channel;
use Chatom\Bench\Spaces\BenchB\Member;
use Chatom\Bench\Spaces\BenchB\Message;
use Chatom\Bench\Spaces\BenchB\Reaction;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/**
 * The second space of the stand: same database, own table prefix — the noisy-neighbour and isolation target. Its Eloquent
 * models are bound to the prefixed tables (the REST layer reads through them; the generator writes the tables directly).
 */
final class BenchSpaceBProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id(Names::SPACE_B)
            ->tablePrefix(Names::SPACE_B_PREFIX)
            ->channelType('messaging')
            ->models([
                'channel' => Channel::class,
                'member' => Member::class,
                'message' => Message::class,
                'reaction' => Reaction::class,
            ]);
    }
}
