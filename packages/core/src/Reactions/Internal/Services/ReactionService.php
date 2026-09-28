<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Services;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\SenderAuthorization;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Data\OutboundIntent;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Reactions\Contracts\ReactionRepository;
use Chatom\Reactions\Data\ReactionTransitionContext;
use Chatom\Reactions\Data\ReactionTransitionResult;
use Chatom\Reactions\Enums\ReactionTransitionCode;
use Chatom\Reactions\Events\ReactionAdded;
use Chatom\Reactions\Events\ReactionRemoved;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Exceptions\ReactionTransitionException;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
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
        private ReactionRepository $reactions,
        private SenderAuthorization $authorization,
        private Dispatcher $events,
        private PanelRegistry $panels,
    ) {}

    /**
     * Add an actor's emoji reaction to a message (idempotent on
     * message+user+emoji), refresh the message's reaction_summary, and fire
     * ReactionAdded ONLY on a real transition — when the row was created. The same
     * actor re-adding the same emoji returns the existing row without re-firing the
     * event (event = state transition, not request).
     *
     * @throws ReactionNotAllowedException when the actor may not react (member,
     *                                     flag and grant rules in canReact).
     */
    public function add(Message $message, Chatable $actor, string $emoji): Reaction
    {
        $panelId = $this->panelOf($message);
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = PanelTransaction::run($this->panels->get($panelId ?? 'default'), function () use (
            $channelId,
            $messageId,
            $actor,
            $emoji,
            $panelId,
        ): ReactionTransitionResult {
            $context = $this->reactions->lockReactionTransition(
                channelId: $channelId,
                messageId: $messageId,
                userId: $actor->getChatomId(),
                emoji: $emoji,
                panel: $panelId,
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
                    panel: $this->panels->get($panelId ?? 'default'),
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
            onCreated: function (ReactionTransitionResult $result) use ($message): void {
                if ($result->reaction instanceof Reaction) {
                    $this->events->dispatch(new ReactionAdded(message: $message, reaction: $result->reaction));
                }
            },
        );
    }

    /**
     * Remove an actor's emoji reaction (idempotent), refresh the message's
     * reaction_summary, and fire ReactionRemoved ONLY on a real transition — when a
     * row was actually deleted. Removing a reaction that was never there succeeds
     * without firing the event (event = state transition, not request).
     */
    public function remove(Message $message, Chatable $actor, string $emoji): void
    {
        $panelId = $this->panelOf($message);
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = PanelTransaction::run($this->panels->get($panelId ?? 'default'), function () use (
            $channelId,
            $messageId,
            $actor,
            $emoji,
            $panelId,
        ): ReactionTransitionResult {
            $context = $this->reactions->lockReactionTransition(
                channelId: $channelId,
                messageId: $messageId,
                userId: $actor->getChatomId(),
                emoji: $emoji,
                panel: $panelId,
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
                    panel: $this->panels->get($panelId ?? 'default'),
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
                    message: $message,
                    userId: $actor->getChatomId(),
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
    public function summary(Message $message, ?Chatable $for = null): Collection
    {
        $panel = $this->panelOf($message);
        $messageId = (string) $message->getKey();

        $counts = $this->reactions->summaryFor(messageId: $messageId, panel: $panel);

        $mine = $for instanceof Chatable
            ? $this->reactions->forMessage(messageId: $messageId, panel: $panel)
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
        Chatable $actor,
        ReactionTransitionResult $result,
        Closure $onCreated,
    ): Reaction {
        $this->assertReactionOutcome(message: $message, actor: $actor, result: $result);

        if ($result->code === ReactionTransitionCode::Created) {
            $onCreated($result);
        }

        if (! $result->reaction instanceof Reaction) {
            throw new ReactionTransitionException(
                outcome: ReactionTransitionCode::InvalidIntent,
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
        Chatable $actor,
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
        Chatable $actor,
        ReactionTransitionResult $result,
    ): void {
        if ($result->code === ReactionTransitionCode::Unauthorized) {
            throw new ReactionNotAllowedException(
                "Actor [{$actor->getChatomId()}] may not react on message [{$message->getKey()}].",
            );
        }

        if ($result->code === ReactionTransitionCode::InvalidIntent) {
            throw new ReactionTransitionException(
                outcome: $result->code,
                message: "Reaction transition on message [{$message->getKey()}] was rejected [{$result->code->value}].",
            );
        }
    }

    /**
     * Enforce the reaction rule under the held locks via SenderAuthorization::canReact.
     */
    private function authorizeAtLinearization(
        ReactionTransitionContext $context,
        Chatable $actor,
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
     * The panel a message lives on, read from its discriminator column (null for
     * the default panel).
     */
    private function panelOf(Message $message): ?string
    {
        $panel = $message->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
