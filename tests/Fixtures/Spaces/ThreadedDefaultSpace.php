<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/** The built-in default space with the `threads` capability switched on (off by default). */
final class ThreadedDefaultSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('default')->channelType('messaging')->feature('threads', true);
    }
}
