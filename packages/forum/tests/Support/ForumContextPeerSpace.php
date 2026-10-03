<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/** A second space claiming the forum topic table, as a dedicated host space would. */
final class ForumContextPeerSpace extends ChatSpaceProvider
{
    public static ?string $connection = null;

    public function space(Space $space): Space
    {
        $peer = $space->id('board')->tablePrefix('chatom_board')->tables(['topics' => 'chatom_forum_topics']);

        return self::$connection === null ? $peer : $peer->connection(self::$connection);
    }
}
