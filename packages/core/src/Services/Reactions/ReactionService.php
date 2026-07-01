<?php

declare(strict_types=1);

namespace Chatom\Services\Reactions;

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Contracts\Reactions\ReactionRepository;
use Chatom\Events\Reactions\ReactionAdded;
use Chatom\Events\Reactions\ReactionRemoved;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\Reactions\ReactionNotAllowedException;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Reactions\Reaction;
use Chatom\Services\ChannelTypes\SenderAuthorization;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reactions with a denormalised summary on the message. Authorization is NOT
 * re-implemented here: it delegates to SenderAuthorization::canReact, which
 * enforces BOTH the channel-type reactions flag AND the role's AddReaction grant
 * (F4). Adding/removing a reaction recomputes the message's reaction_summary
 * (emoji => count) so reads never need to aggregate the rows.
 */
final readonly class ReactionService
{
    public function __construct(
        private ReactionRepository $reactions,
        private MessageRepository $messages,
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
        private Dispatcher $events,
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
        $panel = $this->panelOf($message);

        $this->authorize(message: $message, actor: $actor, panel: $panel);

        $reaction = DB::transaction(function () use ($message, $actor, $emoji, $panel): Reaction {
            $reaction = $this->reactions->add(
                messageId: (string) $message->getKey(),
                userId: $actor->getChatomId(),
                emoji: $emoji,
                panel: $panel,
            );

            $this->refreshSummary(message: $message, panel: $panel);

            return $reaction;
        });

        if ($reaction->wasRecentlyCreated) {
            $this->events->dispatch(new ReactionAdded(message: $message, reaction: $reaction));
        }

        return $reaction;
    }

    /**
     * Remove an actor's emoji reaction (idempotent), refresh the message's
     * reaction_summary, and fire ReactionRemoved ONLY on a real transition — when a
     * row was actually deleted. Removing a reaction that was never there succeeds
     * without firing the event (event = state transition, not request).
     */
    public function remove(Message $message, Chatable $actor, string $emoji): void
    {
        $panel = $this->panelOf($message);

        $removed = DB::transaction(function () use ($message, $actor, $emoji, $panel): bool {
            $removed = $this->reactions->remove(
                messageId: (string) $message->getKey(),
                userId: $actor->getChatomId(),
                emoji: $emoji,
                panel: $panel,
            );

            $this->refreshSummary(message: $message, panel: $panel);

            return $removed;
        });

        if ($removed) {
            $this->events->dispatch(new ReactionRemoved(
                message: $message,
                userId: $actor->getChatomId(),
                emoji: $emoji,
            ));
        }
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

        $mine = $for !== null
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
     * Enforce the reaction rule via SenderAuthorization::canReact (flag + grant),
     * resolving the actor's membership and the channel's type first.
     */
    private function authorize(Message $message, Chatable $actor, ?string $panel): void
    {
        $channelId = (string) $message->getAttribute('channel_id');

        $channel = $this->channels->find(id: $channelId, panel: $panel);

        if ($channel === null) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$channelId}].");
        }

        $member = $this->authorization->memberOf(
            channelId: $channelId,
            userId: $actor->getChatomId(),
            panel: $panel,
        );

        if (! $member instanceof ChannelMember) {
            throw new ReactionNotAllowedException("Actor [{$actor->getChatomId()}] is not a member of channel [{$channelId}].");
        }

        if (! $this->authorization->canReact(member: $member, channelType: (string) $channel->getAttribute('type'))) {
            throw new ReactionNotAllowedException("Actor [{$actor->getChatomId()}] may not react in channel [{$channelId}].");
        }
    }

    /**
     * Recompute and persist the message's denormalised reaction_summary (emoji =>
     * count) from the reaction rows, so reads never aggregate. Runs inside the
     * caller's transaction.
     */
    private function refreshSummary(Message $message, ?string $panel): void
    {
        $summary = $this->reactions->summaryFor(messageId: (string) $message->getKey(), panel: $panel);

        $this->messages->update(
            message: $message,
            attributes: ['reaction_summary' => $summary === [] ? null : $summary],
        );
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
