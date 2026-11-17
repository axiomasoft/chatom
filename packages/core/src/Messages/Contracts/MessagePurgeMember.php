<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Coordinates plugin-owned cleanup when a message is purged.
 *
 * @deprecated External-host model compatibility. New members implement MessagePurgeMemberV2.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessagePurgeMember
{
    public function blocksPurge(Space $space, string $messageId): bool;

    public function purge(Space $space, Message $message): void;
}
