<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Panel;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface MessagePurgeParticipant
{
    public function blocksPurge(Panel $panel, string $messageId): bool;

    public function purge(Panel $panel, Message $message): void;
}
