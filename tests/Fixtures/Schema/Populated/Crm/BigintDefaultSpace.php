<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/** The default space of the populated installation at runtime: bigint ids, everything else built in. */
final class BigintDefaultSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('default')->idStrategy('bigint')->channelType('messaging');
    }
}
