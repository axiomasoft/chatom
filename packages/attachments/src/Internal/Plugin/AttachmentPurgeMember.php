<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Collection;

/** @internal */
final class AttachmentPurgeMember implements MessagePurgeMember
{
    public function blocksPurge(Space $space, string $messageId): bool
    {
        return false;
    }

    public function purge(Space $space, Message $message): void
    {
        $connection = resolve(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
        $table = $space->table('attachments');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return;
        }

        /** @var class-string<Attachment> $attachmentModel */
        $attachmentModel = $space->model('attachment');

        if (! class_exists($attachmentModel) || new $attachmentModel()->getTable() !== $table) {
            // A core-only install has no attachment model or storage driver, and a space without a model of its own
            // would read the default space's attachments table instead. A leftover attachment table from an earlier
            // install must retain its rows and bytes until a model of the space is available to purge them.
            if ($connection->table($table)->where('message_id', StoredValue::string($message->getKey()))->exists()) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentPurgeBlocked);
            }

            return;
        }

        /** @var Collection<int,Attachment> $items */
        $items = $attachmentModel::query()->where('message_id', $message->getKey())->get();
        foreach ($items as $attachment) {
            if ($attachment->state !== MediaState::Deleted) {
                $locator = (! in_array($attachment->storage_key, [null, '', '0'], true) ? $attachment->storage_key : null) ?? $attachment->url;

                if ($locator !== '') {
                    $name = (! in_array($attachment->storage_driver, [null, '', '0'], true) ? $attachment->storage_driver : null) ?? $space->driverOverride('storage');
                    $driver = resolve(ChatManager::class)->storageDriver($name);

                    if (! $driver->delete($locator)) {
                        throw new MessageRejectedException(reason: RejectionCode::AttachmentDeleteFailed);
                    }
                }
            }

            $attachment->delete();
        }
    }
}
