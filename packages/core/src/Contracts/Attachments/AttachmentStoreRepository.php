<?php

declare(strict_types=1);

namespace Chatom\Contracts\Attachments;

use Chatom\Data\Attachments\AttachmentData;

/**
 * Store access to a message's attachment rows, resolved panel-aware (D3/D13): the
 * concrete model and physical table come from the panel's model/table map, so the
 * same contract serves the shared default schema and any per-panel schema.
 *
 * It opens no transactions and dispatches no events — the write runs inside the
 * send pipeline's surrounding transaction, so the attachment rows commit together
 * with their message (or roll back with a rejected send, leaving no orphans).
 */
interface AttachmentStoreRepository
{
    /**
     * Persist the attachment rows for a just-sent message: one row per
     * AttachmentData the client attached, linked by message_id. Idempotent — a
     * retried send (where PersistMessage returned the already-stored message)
     * replaces the message's rows rather than duplicating them — and a no-op for an
     * empty list. Opens no transaction (the send pipeline already wraps it).
     *
     * NOTE: each AttachmentData.meta is persisted AS-IS. It was validated and
     * enriched at upload time (AttachmentProbe populated e.g. meta.duration_ms
     * while the raw temp file was still probeable); it is NOT re-probed or
     * re-verified at send. Server-verified tamper-resistance of the referenced
     * binary is a deferred follow-up (planning/next-roadmap.md, Phase 2).
     *
     * @param  array<int, AttachmentData>  $attachments
     */
    public function storeForMessage(string $messageId, array $attachments, ?string $panel = null): void;
}
