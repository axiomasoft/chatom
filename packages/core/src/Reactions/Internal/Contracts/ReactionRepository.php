<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Reactions\Internal\Data\ReactionTransitionContext;
use Chatom\Reactions\Internal\Data\ReactionTransitionResult;
use Chatom\Reactions\Models\Reaction;
use Illuminate\Support\Collection;

/**
 * Read/store access to message reactions, resolved space-aware (D3/D13): the
 * concrete model and physical table come from the space's model/table map. Opens
 * no transactions and dispatches no events — the ReactionService orchestrates.
 */
interface ReactionRepository
{
    /**
     * Lock channel, membership, message and the reaction key in D20 order (P05.4).
     */
    public function lockReactionTransition(
        string $channelId,
        string $messageId,
        ActorRef $userId,
        string $emoji,
        ?string $space = null,
    ): ReactionTransitionContext;

    /**
     * Add the reaction when absent; idempotent when already present.
     */
    public function transitionReactionAdd(ReactionTransitionContext $context): ReactionTransitionResult;

    /**
     * Remove the reaction when present; idempotent when absent.
     */
    public function transitionReactionRemove(ReactionTransitionContext $context): ReactionTransitionResult;

    /**
     * Applies the created transition as a delta to the locked message's reaction_summary;
     * never re-aggregates rows. `chatom:repair` (PRJ-REACTION) rebuilds drift. The message
     * row must already be locked on the context.
     */
    public function projectReactionSummary(ReactionTransitionContext $context): void;

    /**
     * @deprecated Prefer {@see transitionReactionAdd()} under {@see lockReactionTransition()}.
     */
    public function add(string $messageId, ActorRef $userId, string $emoji, ?string $space = null): Reaction;

    /**
     * @deprecated Prefer {@see transitionReactionRemove()} under {@see lockReactionTransition()}.
     */
    public function remove(string $messageId, ActorRef $userId, string $emoji, ?string $space = null): bool;

    /**
     * Every reaction on a message.
     *
     * @return Collection<int, Reaction>
     */
    public function forMessage(string $messageId, ?string $space = null): Collection;

    /**
     * The denormalised emoji => count summary for a message, built from the
     * reaction rows.
     *
     * @return array<string, int>
     */
    public function summaryFor(string $messageId, ?string $space = null): array;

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
    public function ownReactionsForViewer(array $messageIds, ActorRef $userId, ?string $space = null): array;
}
