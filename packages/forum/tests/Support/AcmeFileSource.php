<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MessageFileSource;

/** An independent file provider that knows nothing of the attachments package. */
final class AcmeFileSource implements MessageFileSource
{
    public function files(Space $space, array $messageIds): array
    {
        return [];
    }
}
