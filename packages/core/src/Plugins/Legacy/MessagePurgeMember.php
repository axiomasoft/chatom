<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Attributes\Spi;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;

/** @internal Temporary seam; replaced by the plugin registrar. */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface MessagePurgeMember
{
    public function blocksPurge(Space $space, string $messageId): bool;

    public function purge(Space $space, Message $message): void;
}
