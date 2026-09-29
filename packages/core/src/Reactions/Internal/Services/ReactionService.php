<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Reactions\Events\ReactionAdded;
use Chatom\Reactions\Events\ReactionRemoved;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Exceptions\ReactionTransitionException;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Data\ReactionTransitionContext;
use Chatom\Reactions\Internal\Data\ReactionTransitionResult;
use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;

/**
 * Reactions with a denormalised summary on the message. Authorization is NOT
 * re-implemented here: it delegates to SenderAuthorization::canReact, which
 * enforces BOTH the channel-type reactions flag AND the role's AddReaction grant
 * (F4). Adding/removing a reaction recomputes the message's reaction_summary
 * (emoji => count) so reads never need to aggregate the rows.
 *
 * P09.4 feature-first home; caller-public FQCN is the Services\\Reactions bridge (ADR-0003).
 */
readonly class ReactionService
{
    public function __construct(
        private SpaceTransactions $transactions,
        private ReactionRepository $reactions,
        private SenderAuthorization $authorization,
        private Dispatcher $events,
        private SpaceRegistry $spaces,
        private ActorDirectory $actors,
        private ScopeResolver $scopes,
    ) {}

    /**
     * Add an actor's reaction to a message (idempotent on
     * message+user+emoji), refresh the message's reaction_summary, and fire
     * ReactionAdded ONLY on a real transition — when the row was created. The same
     * actor re-adding the same emoji returns the existing row without re-firing the
     * event (event = state transition, not request).
     *
     * @throws ReactionNotAllowedException when the actor may not react (member,
     *                                     flag and grant rules in canReact).
     */
    public function add(Message $message, Actor $actor, string $emoji): Reaction
    {
        $spaceId = $this->spaceOf($message);
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = $this->transactions->run($this->spaces->get($spaceId ?? 'default')->spaceId(), function () use (
            $channelId,
            $messageId,
            $actor,
            $emoji,
            $spaceId,
        ): ReactionTransitionResult {
            $context = $this->reactions->lockReactionTransition(
                channelId: $channelId,
                messageId: $messageId,
                userId: $actor->getChatomId(),
                emoji: $emoji,
                space: $spaceId,
            );

            $authorized = $this->authorizeAtLinearization(context: $context, actor: $actor);

            if ($authorized instanceof ReactionTransitionResult) {
                return $authorized;
            }

            $result = $this->reactions->transitionReactionAdd(context: $context);

            if ($result->code->writesState()) {
                $this->reactions->projectReactionSummary(context: $context);
            }

            if ($result->code === ReactionTransitionCode::Created && $result->reaction instanceof Reaction) {
                OutboundIntent::stage(
                    space: $this->spaces->get($spaceId ?? 'default'),
                    event: OutboxEvent::ReactionAdded,
                    eventId: 'reaction.added:'.$result->reaction->getKey(),
                    payload: [
                        'message_id' => $messageId,
                        'channel_id' => $channelId,
                        'emoji' => $emoji,
                    ],
                    topic: $channelId,
                );
            }

            return $result;
        });

        return $this->finishReactionMutation(
            message: $message,
            actor: $actor,
            result: $result,
            onCreated: function (ReactionTransitionResult $result) use ($message, $actor, $emoji): void {
                if ($result->reaction instanceof Reaction) {
                    $this->events->dispatch(new ReactionAdded(space: SpaceId::from($this->scopes->spaceIdFromModel($message)), channel: ChannelId::from($message->getAttribute('channel_id')), message: MessageId::from($message->getKey()), actor: $this->actors->refOf($actor), emoji: $emoji, reactionId: (string) $result->reaction->getKey()));
                }
            },
        );
    }

    /**
     * Remove an actor's reaction (idempotent), refresh the message's
     * reaction_summary, and fire ReactionRemoved ONLY on a real transition — when a
     * row was actually deleted. Removing a reaction that was never there succeeds
     * without firing the event (event = state transition, not request).
     */
    public function remove(Message $message, Actor $actor, string $emoji): void
    {
        $spaceId = $this->spaceOf($message);
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = $this->transactions->run($this->spaces->get($spaceId ?? 'default')->spaceId(), function () use (
            $channelId,
            $messageId,
            $actor,
            $emoji,
            $spaceId,
        ): ReactionTransitionResult {
            $context = $this->reactions->lockReactionTransition(
                channelId: $channelId,
                messageId: $messageId,
                userId: $actor->getChatomId(),
                emoji: $emoji,
                space: $spaceId,
            );

            $authorized = $this->authorizeAtLinearization(context: $context, actor: $actor);

            if ($authorized instanceof ReactionTransitionResult) {
                return $authorized;
            }

            $result = $this->reactions->transitionReactionRemove(context: $context);

            if ($result->code->writesState()) {
                $this->reactions->projectReactionSummary(context: $context);
            }

            if ($result->code === ReactionTransitionCode::Created) {
                OutboundIntent::stage(
                    space: $this->spaces->get($spaceId ?? 'default'),
                    event: OutboxEvent::ReactionRemoved,
                    eventId: 'reaction.removed:'.$messageId.':'.$actor->getChatomId().':'.$emoji,
                    payload: [
                        'message_id' => $messageId,
                        'channel_id' => $channelId,
                        'emoji' => $emoji,
                    ],
                    topic: $channelId,
                );
            }

            return $result;
        });

        $this->finishReactionRemove(
            message: $message,
            actor: $actor,
            result: $result,
            onCreated: function () use ($message, $actor, $emoji): void {
                $this->events->dispatch(new ReactionRemoved(
                    space: SpaceId::from($this->scopes->spaceIdFromModel($message)),
                    channel: ChannelId::from($message->getAttribute('channel_id')),
                    message: MessageId::from($message->getKey()),
                    actor: $this->actors->refOf($actor),
                    emoji: $emoji,
                ));
            },
        );
    }

    /**
     * The emoji => count summary for a message, optionally annotating which emojis
     * the given actor reacted with under a `me` key.
     *
     * @return Collection<string, array{count: int, me: bool}>
     */
    public function summary(Message $message, ?Actor $for = null): Collection
    {
        $space = $this->spaceOf($message);
        $messageId = (string) $message->getKey();

        $counts = $this->reactions->summaryFor(messageId: $messageId, space: $space);

        $mine = $for instanceof Actor
            ? $this->reactions->forMessage(messageId: $messageId, space: $space)
                ->where('user_id', $for->getChatomId())
                ->pluck('emoji')
                ->all()
            : [];

        return collect($counts)->map(fn (int $count, string $emoji): array => [
            'count' => $count,
            'me' => in_array($emoji, $mine, strict: true),
        ]);
    }

    /**
     * @param  Closure(ReactionTransitionResult):void  $onCreated
     */
    private function finishReactionMutation(
        Message $message,
        Actor $actor,
        ReactionTransitionResult $result,
        Closure $onCreated,
    ): Reaction {
        $this->assertReactionOutcome(message: $message, actor: $actor, result: $result);

        if ($result->code === ReactionTransitionCode::Created) {
            $onCreated($result);
        }

        if (! $result->reaction instanceof Reaction) {
            throw ReactionTransitionException::fromOutcome(
                outcome: ReactionTransitionCode::InvalidIntent->value,
                message: "Reaction transition on message [{$message->getKey()}] finished without a reaction row.",
            );
        }

        return $result->reaction;
    }

    /**
     * @param  Closure(): void  $onCreated
     */
    private function finishReactionRemove(
        Message $message,
        Actor $actor,
        ReactionTransitionResult $result,
        Closure $onCreated,
    ): void {
        $this->assertReactionOutcome(message: $message, actor: $actor, result: $result);

        if ($result->code === ReactionTransitionCode::Created) {
            $onCreated();
        }
    }

    private function assertReactionOutcome(
        Message $message,
        Actor $actor,
        ReactionTransitionResult $result,
    ): void {
        if ($result->code === ReactionTransitionCode::Unauthorized) {
            throw ReactionNotAllowedException::forMessage(
                "Actor [{$actor->getChatomId()}] may not react on message [{$message->getKey()}].",
            );
        }

        if ($result->code === ReactionTransitionCode::InvalidIntent) {
            throw ReactionTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: "Reaction transition on message [{$message->getKey()}] was rejected [{$result->code->value}].",
            );
        }
    }

    /**
     * Enforce the reaction rule under the held locks via SenderAuthorization::canReact.
     */
    private function authorizeAtLinearization(
        ReactionTransitionContext $context,
        Actor $actor,
    ): ?ReactionTransitionResult {
        if (! $context->message instanceof Message) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::Unauthorized);
        }

        if ((string) $context->message->getAttribute('channel_id') !== (string) $context->channel->getKey()) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::Unauthorized);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::Unauthorized);
        }

        if (! $this->authorization->canReact(
            member: $member,
            channelType: (string) $context->channel->getAttribute('type'),
        )) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::Unauthorized);
        }

        return null;
    }

    /**
     * The space a message lives on, read from its discriminator column (null for
     * the default space).
     */
    private function spaceOf(Message $message): ?string
    {
        $space = $message->getAttribute('space');

        return is_string($space) ? $space : null;
    }
}
