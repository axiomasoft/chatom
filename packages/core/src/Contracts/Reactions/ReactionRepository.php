<?php

declare(strict_types=1);

namespace Chatom\Contracts\Reactions;

use Chatom\Models\Reactions\Reaction;
use Illuminate\Support\Collection;

/**
 * Read/store access to message reactions, resolved panel-aware (D3/D13): the
 * concrete model and physical table come from the panel's model/table map. Opens
 * no transactions and dispatches no events — the ReactionService orchestrates.
 */
interface ReactionRepository
{
    /**
     * Add a reaction idempotently (unique message+user+emoji): returns the
     * existing row when the actor already reacted with this emoji, else creates it.
     * The returned model carries `wasRecentlyCreated` so the caller can tell a real
     * reaction from an idempotent no-op (event = state transition).
     */
    public function add(string $messageId, string|int $userId, string $emoji, ?string $panel = null): Reaction;

    /**
     * Remove an actor's reaction with a given emoji from a message. Idempotent: a
     * missing reaction is a no-op. Returns true when a row was actually deleted,
     * false on a no-op, so the caller fires ReactionRemoved only on a real removal.
     */
    public function remove(string $messageId, string|int $userId, string $emoji, ?string $panel = null): bool;

    /**
     * Every reaction on a message.
     *
     * @return Collection<int, Reaction>
     */
    public function forMessage(string $messageId, ?string $panel = null): Collection;

    /**
     * The denormalised emoji => count summary for a message, built from the
     * reaction rows.
     *
     * @return array<string, int>
     */
    public function summaryFor(string $messageId, ?string $panel = null): array;

    /**
     * The viewer's OWN reactions across a whole page of messages in ONE batched
     * query (SELECT message_id, emoji WHERE user_id = ? AND message_id = ANY(?)),
     * the read-path per-viewer overlay (Part A). Keyed by message id => the emoji
     * list the viewer left on that message; a message the viewer never reacted to
     * is omitted (the map stays sparse). Opens no transaction, dispatches nothing.
     *
     * @param  array<int, string>  $messageIds
     * @return array<string, array<int, string>>
     */
    public function ownReactionsForViewer(array $messageIds, string|int $userId, ?string $panel = null): array;
}
