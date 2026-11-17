<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Data\FileReference;
use Chatom\Storage\Enums\MediaKind;
use Packman\Attributes\Internal;

/**
 * The attachments module as the provider of message files: one batch read of the space's own attachments table.
 * A space without an attachment model of its own (its model would read another table) has no files here.
 *
 * @internal
 */
#[Internal]
final readonly class AttachmentFileSource implements MessageFileSource
{
    public function files(Space $space, array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }

        /** @var class-string<Attachment> $class */
        $class = $space->model('attachment');

        if (! class_exists($class) || new $class()->getTable() !== $space->table('attachments')) {
            return [];
        }

        $files = [];

        $model = new $class;
        $keys = $model->getKeyType() === 'int' ? array_map(intval(...), $messageIds) : $messageIds;

        foreach ($class::query()->whereIn('message_id', $keys)->orderBy('position')->oldest()->orderBy($model->getKeyName())->get() as $attachment) {
            $messageId = StoredValue::string($attachment->message_id);
            $index = count($files[$messageId] ?? []);
            $finalized = $attachment->state === MediaState::Finalized;

            $files[$messageId][] = new FileReference(
                index: $index,
                kind: MediaKind::from($attachment->type->value),
                url: $finalized ? $attachment->url : StoredValue::string($attachment->getKey()),
                sizeBytes: $attachment->size_bytes,
                name: $attachment->name,
                meta: $attachment->meta ?? [],
            );
        }

        return $files;
    }
}
