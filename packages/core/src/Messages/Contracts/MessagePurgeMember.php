<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;

/**
 * Coordinates plugin-owned cleanup when a message is purged.
 *
 * @deprecated External-host model compatibility. New participants implement MessagePurgeParticipant.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessagePurgeMember
{
    public function blocksPurge(Space $space, string $messageId): bool;

    public function purge(Space $space, Message $message): void;
}
