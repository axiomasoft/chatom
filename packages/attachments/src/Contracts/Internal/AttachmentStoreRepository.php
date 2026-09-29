<?php

declare(strict_types=1);

namespace Chatom\Attachments\Contracts\Internal;

use Chatom\Attachments\Data\AttachmentData;

/**
 * Store access to a message's attachment rows, resolved space-aware (D3/D13): the
 * concrete model and physical table come from the space's model/table map, so the
 * same contract serves the shared default schema and any per-space schema.
 *
 * It opens no transactions and dispatches no events — the write runs inside the
 * send pipeline's surrounding transaction, so the attachment rows commit together
 * with their message (or roll back with a rejected send, leaving no orphans).
 */
interface AttachmentStoreRepository
{
    /**
     * Legacy contract retained for implementers. Secure send paths use
     * FinalizesValidatedAttachments with actor and channel context; this method
     * must fail closed for nonempty input if such context is unavailable.
     *
     * @param  array<int, AttachmentData>  $attachments
     */
    public function storeForMessage(string $messageId, array $attachments, ?string $space = null): void;
}
