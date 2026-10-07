<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy\Internal;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Collection;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class AttachmentPurgeMember implements MessagePurgeMember
{
    public function blocksPurge(Space $space, string $messageId): bool
    {
        return false;
    }

    public function purge(Space $space, Message $message): void
    {
        $connection = app(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
        $table = $space->table('attachments');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return;
        }

        $attachmentModel = $space->model('attachment');

        if (! class_exists($attachmentModel)) {
            // A core-only install has no attachment model or storage driver. A
            // leftover attachment table from an earlier install must retain its
            // rows and bytes until the owning package is available to purge them.
            if ($connection->table($table)->where('message_id', StoredValue::string($message->getKey()))->exists()) {
                throw new MessageRejectedException(reason: 'attachment_purge_blocked');
            }

            return;
        }

        $message->loadMissing('attachments');

        /** @var Collection<int,Attachment> $items */
        $items = $message->getRelation('attachments');
        foreach ($items as $attachment) {
            if ($attachment->state !== MediaState::Deleted) {
                $locator = ($attachment->storage_key !== null && $attachment->storage_key !== '' && $attachment->storage_key !== '0' ? $attachment->storage_key : null) ?? $attachment->url;

                if ($locator !== '') {
                    $name = ($attachment->storage_driver !== null && $attachment->storage_driver !== '' && $attachment->storage_driver !== '0' ? $attachment->storage_driver : null) ?? $space->driverOverride('storage');
                    $driver = app(ChatManager::class)->storageDriver($name);

                    if (! $driver->delete($locator)) {
                        throw new MessageRejectedException(reason: 'attachment_delete_failed');
                    }
                }
            }

            $attachment->delete();
        }
    }
}
