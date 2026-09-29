<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Pins\Events\MessagePinned;
use Chatom\Pins\Events\MessageUnpinned;
use Chatom\Pins\Exceptions\PinTransitionException;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinTransitionContext;
use Chatom\Pins\Internal\Data\PinTransitionResult;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Internal\Views\PinViewMapper;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Pinning a message in a channel (F1). Authorization is not re-implemented here:
 * it resolves the actor's membership and the channel's type, then delegates the
 * grant decision to SenderAuthorization::allows with ChannelAction::PinMessage. A
 * non-member is a NotAMemberException, a member without the grant is an
 * ActionNotAllowedException — both 403, distinct error codes. Pinning is
 * idempotent on the channel+message unique key, and the pinned/unpinned facts are
 * dispatched only after the write commits.
 */
final readonly class PinService
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private PinRepository $pins,
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
        private Dispatcher $events,
        private SpaceRegistry $spaces,
        private ActorDirectory $actors,
        private ScopeResolver $scopes,
        private PinViewMapper $views,
    ) {}

    /**
     * Pin a message in its channel (idempotent on channel+message), then fire
     * MessagePinned after commit ONLY on a real transition — when the row was
     * created. A repeated pin returns the existing row without re-firing the event
     * (event = state transition, not request). Requires the actor to be a member
     * granted ChannelAction::PinMessage by the channel type.
     *
     * @throws NotAMemberException when the actor is not a member of the channel
     * @throws ActionNotAllowedException when the member lacks the PinMessage grant
     */
    public function pin(Message $message, Actor $actor): Pin
    {
        $space = $this->spaceOf($message);
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = $this->transactions->run($this->spaces->get($space ?? 'default')->spaceId(), function () use (
            $channelId,
            $messageId,
            $actor,
            $space,
        ): PinTransitionResult {
            $context = $this->pins->lockPinTransition(
                channelId: $channelId,
                messageId: $messageId,
                pinnedBy: $actor->getChatomId(),
                space: $space,
            );

            $authorized = $this->authorizeAtLinearization(context: $context, actor: $actor);

            if ($authorized instanceof PinTransitionResult) {
                return $authorized;
            }

            $result = $this->pins->transitionPin(context: $context);

            if ($result->code === PinTransitionCode::Created && $result->pin instanceof Pin) {
                OutboundIntent::stage(
                    space: $this->spaces->get($space ?? 'default'),
                    event: OutboxEvent::MessagePinned,
                    eventId: 'message.pinned:'.$result->pin->getKey(),
                    payload: ['message_id' => $messageId, 'channel_id' => $channelId],
                    topic: $channelId,
                );
            }

            return $result;
        });

        $channel = $this->channels->find(id: $channelId, space: $space);

        if (! $channel instanceof Channel) {
            throw ActionNotAllowedException::forMessage("Unknown channel [{$channelId}].");
        }

        return $this->finishPinMutation(
            channel: $channel,
            message: $message,
            actor: $actor,
            result: $result,
            onCreated: function (PinTransitionResult $result) use ($channel): void {
                if ($result->pin instanceof Pin) {
                    $this->events->dispatch(new MessagePinned(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), pin: $this->views->map($result->pin)));
                }
            },
        );
    }

    /**
     * Unpin a message from its channel (idempotent: a missing pin is a no-op),
     * then fire MessageUnpinned after commit ONLY on a real transition — when a row
     * was actually deleted. Unpinning a non-pin succeeds without firing
     * the event (event = state transition, not request). Requires the actor to be a
     * member granted ChannelAction::PinMessage.
     *
     * @throws NotAMemberException when the actor is not a member of the channel
     * @throws ActionNotAllowedException when the member lacks the PinMessage grant
     */
    public function unpin(Message $message, Actor $actor): void
    {
        $space = $this->spaceOf($message);
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = $this->transactions->run($this->spaces->get($space ?? 'default')->spaceId(), function () use (
            $channelId,
            $messageId,
            $actor,
            $space,
        ): PinTransitionResult {
            $context = $this->pins->lockPinTransition(
                channelId: $channelId,
                messageId: $messageId,
                pinnedBy: $actor->getChatomId(),
                space: $space,
            );

            $authorized = $this->authorizeAtLinearization(context: $context, actor: $actor);

            if ($authorized instanceof PinTransitionResult) {
                return $authorized;
            }

            $result = $this->pins->transitionUnpin(context: $context);

            if ($result->code === PinTransitionCode::Created) {
                OutboundIntent::stage(
                    space: $this->spaces->get($space ?? 'default'),
                    event: OutboxEvent::MessageUnpinned,
                    eventId: 'message.unpinned:'.$messageId,
                    payload: ['message_id' => $messageId, 'channel_id' => $channelId],
                    topic: $channelId,
                );
            }

            return $result;
        });

        $channel = $this->channels->find(id: $channelId, space: $space)
            ?? throw ActionNotAllowedException::forMessage("Unknown channel [{$channelId}].");

        $this->finishPinRemove(
            channel: $channel,
            message: $message,
            actor: $actor,
            result: $result,
            onCreated: function () use ($channel, $message, $actor): void {
                $this->events->dispatch(new MessageUnpinned(
                    space: SpaceId::from($this->scopes->spaceIdFromModel($channel)),
                    channel: ChannelId::from($channel->getKey()),
                    message: MessageId::from($message->getKey()),
                    actor: $this->actors->refOf($actor),
                ));
            },
        );
    }

    /**
     * Cursor-paginated pins of a channel, newest pin first, each with its message
     * eager-loaded. Membership/view is the caller's (controller's) precondition.
     *
     * @return CursorPaginator<int, Pin>
     */
    public function pinsFor(Channel $channel, ?string $cursor = null, ?int $limit = null): CursorPaginator
    {
        return $this->pins->paginateForChannel(
            channelId: (string) $channel->getKey(),
            cursor: $cursor,
            limit: $limit ?? $this->pagination->defaultLimit,
            space: $this->spaceOf($channel),
        );
    }

    /**
     * @param  Closure(PinTransitionResult):void  $onCreated
     */
    private function finishPinMutation(
        Channel $channel,
        Message $message,
        Actor $actor,
        PinTransitionResult $result,
        Closure $onCreated,
    ): Pin {
        $this->assertPinOutcome(channel: $channel, message: $message, actor: $actor, result: $result);

        if ($result->code === PinTransitionCode::Created) {
            $onCreated($result);
        }

        if (! $result->pin instanceof Pin) {
            throw PinTransitionException::fromOutcome(
                outcome: PinTransitionCode::InvalidIntent->value,
                message: "Pin transition on channel [{$channel->getKey()}] finished without a pin row.",
            );
        }

        return $result->pin;
    }

    /**
     * @param  Closure(): void  $onCreated
     */
    private function finishPinRemove(
        Channel $channel,
        Message $message,
        Actor $actor,
        PinTransitionResult $result,
        Closure $onCreated,
    ): void {
        $this->assertPinOutcome(channel: $channel, message: $message, actor: $actor, result: $result);

        if ($result->code === PinTransitionCode::Created) {
            $onCreated();
        }
    }

    private function assertPinOutcome(
        Channel $channel,
        Message $message,
        Actor $actor,
        PinTransitionResult $result,
    ): void {
        if ($result->code === PinTransitionCode::Unauthorized) {
            $member = $this->authorization->memberOf(
                channelId: (string) $channel->getKey(),
                userId: $actor->getChatomId(),
                space: $this->spaceOf($channel),
            );

            if (! $member instanceof ChannelMember) {
                throw NotAMemberException::forMessage(
                    "Actor [{$actor->getChatomId()}] is not a member of channel [{$channel->getKey()}].",
                );
            }

            throw ActionNotAllowedException::forMessage(
                "Actor [{$actor->getChatomId()}] may not pin messages in channel [{$channel->getKey()}].",
            );
        }

        if ($result->code === PinTransitionCode::InvalidIntent) {
            throw PinTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: "Pin transition on message [{$message->getKey()}] was rejected [{$result->code->value}].",
            );
        }
    }

    private function authorizeAtLinearization(
        PinTransitionContext $context,
        Actor $actor,
    ): ?PinTransitionResult {
        if (! $context->message instanceof Message) {
            return PinTransitionResult::rejected(PinTransitionCode::Unauthorized);
        }

        if ((string) $context->message->getAttribute('channel_id') !== (string) $context->channel->getKey()) {
            return PinTransitionResult::rejected(PinTransitionCode::Unauthorized);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return PinTransitionResult::rejected(PinTransitionCode::Unauthorized);
        }

        if (! $this->authorization->allows(
            member: $member,
            action: ChannelAction::PinMessage,
            channelType: (string) $context->channel->getAttribute('type'),
        )) {
            return PinTransitionResult::rejected(PinTransitionCode::Unauthorized);
        }

        return null;
    }

    /**
     * The space a model lives on, read from its discriminator attribute (null for
     * the default space).
     */
    private function spaceOf(Channel|Message $model): ?string
    {
        $space = $model->getAttribute('space');

        return is_string($space) ? $space : null;
    }
}
