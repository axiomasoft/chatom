<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Pins\Internal\Data\PinTransitionContext;
use Chatom\Pins\Internal\Data\PinTransitionResult;
use Chatom\Pins\Models\Pin;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Read/store access to channel pins, resolved space-aware (D3/D13): the concrete
 * model and physical table come from the space's model map. Opens no
 * transactions and dispatches no events — the PinService orchestrates.
 */
interface PinRepository
{
    /**
     * Lock channel, membership, message and the pin key in D20 order (P05.4).
     */
    public function lockPinTransition(
        string $channelId,
        string $messageId,
        ActorRef $pinnedBy,
        ?string $space = null,
    ): PinTransitionContext;

    public function transitionPin(PinTransitionContext $context): PinTransitionResult;

    public function transitionUnpin(PinTransitionContext $context): PinTransitionResult;

    /**
     * Pin a message idempotently (unique channel+message): returns the existing
     * row when the message is already pinned, else creates it stamping pinned_by /
     * pinned_at. The returned model carries `wasRecentlyCreated` so the caller can
     * tell a real pin from an idempotent no-op (event = state transition).
     *
     * @deprecated Prefer {@see transitionPin()} under {@see lockPinTransition()}.
     */
    public function pin(
        string $channelId,
        string $messageId,
        ActorRef $pinnedBy,
        ?string $space = null,
    ): Pin;

    /**
     * Remove a channel's pin for a message. Idempotent: a missing pin is a no-op.
     * Returns true when a row was actually deleted, false on a no-op, so the caller
     * fires MessageUnpinned only on a real unpin transition.
     *
     * @deprecated Prefer {@see transitionUnpin()} under {@see lockPinTransition()}.
     */
    public function unpin(string $channelId, string $messageId, ?string $space = null): bool;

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
        ?string $space = null,
    ): CursorPaginator;
}
