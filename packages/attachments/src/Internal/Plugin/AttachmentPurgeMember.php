<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final class AttachmentPurgeMember implements MessagePurgeMemberV2
{
    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        return false;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        $space = resolve(SpaceDefinitions::class)->get($space);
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
            if ($connection->table($table)->where('message_id', $message->id->value)->exists()) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentPurgeBlocked);
            }

            return;
        }

        /** @var Collection<int,Attachment> $items */
        $items = $attachmentModel::query()->where('message_id', $message->id->value)->get();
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
