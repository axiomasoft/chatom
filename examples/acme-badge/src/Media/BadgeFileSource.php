<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Media;

use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Data\FileReference;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Database\DatabaseManager;

/** Each badge award of a message is one image file of that message, read for the whole page in one query. */
final readonly class BadgeFileSource implements MessageFileSource
{
    public function __construct(private DatabaseManager $database) {}

    public function files(Space $chatSpace, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->database->connection($chatSpace->connectionName())->table($chatSpace->table('badge_awards'))
            ->whereIn('message_id', $ids)->orderBy('message_id')->orderBy('instance_id')
            ->get(['message_id', 'instance_id', 'title']);
        $files = [];

        foreach ($rows as $row) {
            $message = (string) $row->message_id;
            $files[$message][] = new FileReference(
                index: count($files[$message] ?? []),
                kind: MediaKind::Image,
                url: 'https://badges.acme.test/'.rawurlencode((string) $row->instance_id).'.svg',
                sizeBytes: 0,
                name: (string) $row->title,
            );
        }

        return $files;
    }
}
