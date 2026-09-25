<?php

declare(strict_types=1);

namespace Chatom\Contracts\Attachments;

use Chatom\Contracts\Chatable;
use Chatom\Data\Attachments\AttachmentData;

/** Finalize only server-validated uploads owned by the sending actor and channel. */
interface FinalizesValidatedAttachments extends AttachmentStoreRepository
{
    /** @param array<int, AttachmentData> $attachments */
    public function finalizeForMessage(
        string $messageId,
        array $attachments,
        Chatable $actor,
        string $channelId,
        ?string $panel = null,
    ): void;
}
