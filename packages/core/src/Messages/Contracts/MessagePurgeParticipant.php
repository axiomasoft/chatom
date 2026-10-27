<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;

/** Own-table cleanup inside the core purge transaction. Every veto runs before cleanup. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessagePurgeParticipant
{
    public function blocksPurge(SpaceId $space, MessageId $message): bool;

    public function purge(SpaceId $space, MessageSnapshot $message): void;
}
