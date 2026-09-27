<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Models\Messages\Message;
use Chatom\Panels\Panel;
use Chatom\Plugins\Legacy\MessagePurgeParticipant;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Support\PanelTransaction;
use Illuminate\Database\Eloquent\Collection;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class AttachmentPurgeParticipant implements MessagePurgeParticipant
{
    public function blocksPurge(Panel $panel, string $messageId): bool
    {
        return false;
    }

    public function purge(Panel $panel, Message $message): void
    {
        foreach (LegacyRegistration::purgeParticipants(app()) as $participant) {
            if ($participant->blocksPurge($panel, (string) $message->getKey())) {
                throw new MessageRejectedException(reason: 'attachment_purge_blocked');
            }
        }
        $connection = PanelTransaction::connection($panel);
        $table = $panel->table('attachments');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return;
        }

        $attachmentModel = $panel->model('attachment');

        if (! class_exists($attachmentModel)) {
            // A core-only install has no attachment model or storage driver. A
            // leftover attachment table from an earlier install must retain its
            // rows and bytes until the owning package is available to purge them.
            if ($connection->table($table)->where('message_id', (string) $message->getKey())->exists()) {
                throw new MessageRejectedException(reason: 'attachment_purge_blocked');
            }

            return;
        }

        $message->loadMissing('attachments');

        /** @var Collection<int,Attachment> $items */
        $items = $message->getRelation('attachments');
        foreach ($items as $attachment) {
            if ($attachment->state !== MediaState::Deleted) {
                $locator = $attachment->storage_key ?: $attachment->url;

                if ($locator !== '') {
                    $name = $attachment->storage_driver ?: $panel->driverOverride('storage');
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
