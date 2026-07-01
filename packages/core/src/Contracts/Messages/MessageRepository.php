<?php

declare(strict_types=1);

namespace Chatom\Contracts\Messages;

use Chatom\Models\Messages\Message;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Read/store access to messages, resolved panel-aware (D3/D13): the concrete
 * model and physical table come from the panel's model/table map, so the same
 * contract serves the shared default schema and any per-panel schema. The
 * optional $panel argument selects the panel; null resolves the default panel
 * through the central PanelRegistry.
 *
 * This is the swap seam for extreme scale (a ScyllaDB store on the SaaS) — the
 * core never touches Eloquent for messages except through here.
 */
interface MessageRepository
{
    /**
     * Persist a new message from already-validated attributes. status is set by
     * the pipeline ('sent' = accepted by server). Implementations stay inside
     * the caller's transaction and dispatch no events.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, ?string $panel = null): Message;

    /**
     * Look up a message by its key within a panel, or null when absent.
     */
    public function find(string $id, ?string $panel = null): ?Message;

    /**
     * Idempotency lookup: the existing message for a (channel, client_message_id)
     * pair, or null. Lets a retried send return the original instead of a dupe.
     */
    public function findByClientMessageId(string $channelId, string $clientMessageId, ?string $panel = null): ?Message;

    /**
     * Apply a partial update to a message and return it refreshed.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Message $message, array $attributes): Message;

    /**
     * Soft-delete a message (scope handling lives in the caller).
     */
    public function softDelete(Message $message): void;

    /**
     * Cursor-paginated channel history, newest first (ADR-003, cursor-only).
     *
     * @return CursorPaginator<int, Message>
     */
    public function getHistory(string $channelId, ?string $cursor = null, int $limit = 50, ?string $panel = null): CursorPaginator;

    /**
     * The most recent non-deleted message in a channel, or null when empty. Used
     * by read receipts to resolve "mark everything read" without an explicit
     * upper bound.
     */
    public function latestInChannel(string $channelId, ?string $panel = null): ?Message;

    /**
     * Count of unread messages for a reader: messages created after the reader's
     * cursor message, excluding the reader's own messages, silent messages and
     * soft-deleted rows (F7). A null cursor counts from the start of the channel.
     */
    public function countUnread(
        string $channelId,
        string|int $readerId,
        ?string $afterMessageId,
        ?string $panel = null,
    ): int;
}
