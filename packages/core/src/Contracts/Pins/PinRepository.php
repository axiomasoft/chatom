<?php

declare(strict_types=1);

namespace Chatom\Contracts\Pins;

use Chatom\Models\Pins\Pin;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Read/store access to channel pins, resolved panel-aware (D3/D13): the concrete
 * model and physical table come from the panel's model/table map. Opens no
 * transactions and dispatches no events — the PinService orchestrates.
 */
interface PinRepository
{
    /**
     * Pin a message idempotently (unique channel+message): returns the existing
     * row when the message is already pinned, else creates it stamping pinned_by /
     * pinned_at.
     */
    public function pin(
        string $channelId,
        string $messageId,
        string|int $pinnedBy,
        ?string $panel = null,
    ): Pin;

    /**
     * Remove a channel's pin for a message. Idempotent: a missing pin is a no-op.
     */
    public function unpin(string $channelId, string $messageId, ?string $panel = null): void;

    /**
     * Cursor-paginated pins of a channel, newest pin first, with each pin's message
     * eager-loaded (no N+1).
     *
     * @return CursorPaginator<int, Pin>
     */
    public function paginateForChannel(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $panel = null,
    ): CursorPaginator;
}
