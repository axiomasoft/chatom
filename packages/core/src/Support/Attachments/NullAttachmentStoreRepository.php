<?php

declare(strict_types=1);

namespace Chatom\Support\Attachments;

use Chatom\Contracts\Attachments\AttachmentStoreRepository;
use RuntimeException;

/**
 * Core-only attachment slot. An empty list is a no-op. Rows without the
 * attachments package are refused when the method is called, not at boot.
 */
final class NullAttachmentStoreRepository implements AttachmentStoreRepository
{
    public function storeForMessage(string $messageId, array $attachments, ?string $panel = null): void
    {
        if ($attachments === []) {
            return;
        }

        throw new RuntimeException(
            'Attachment storage is absent. Require axioma-studio/chatom-attachments to persist attachment rows.',
        );
    }
}
