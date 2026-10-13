<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Files;

use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Data\FileReference;
use Chatom\Storage\Enums\MediaKind;

/** An independent file provider: fixed files per message, knows nothing of the attachments module. */
final class AcmeFileSource implements MessageFileSource
{
    /** @var list<array{string, list<string>}> every call: space id and the message ids asked for */
    public static array $calls = [];

    public function files(Space $space, array $messageIds): array
    {
        self::$calls[] = [$space->getId(), $messageIds];

        $files = [];

        foreach ($messageIds as $id) {
            $files[$id] = [
                new FileReference(index: 0, kind: MediaKind::Image, url: "https://acme.test/{$id}/a.png", sizeBytes: 11, name: 'a.png', meta: ['width' => 2]),
                new FileReference(index: 1, kind: MediaKind::Voice, url: "https://acme.test/{$id}/b.ogg", sizeBytes: 22, meta: ['duration_ms' => 1500]),
            ];
        }

        return $files;
    }
}
