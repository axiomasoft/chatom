<?php

declare(strict_types=1);

namespace Chatom\Services\Pins;

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Pins\PinRepository;
use Chatom\Enums\ChannelTypes\ChannelAction;
use Chatom\Events\Pins\MessagePinned;
use Chatom\Events\Pins\MessageUnpinned;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Pins\Pin;
use Chatom\Services\ChannelTypes\SenderAuthorization;
use Chatom\Support\Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;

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
        private PinRepository $pins,
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
        private Dispatcher $events,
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
    public function pin(Message $message, Chatable $actor): Pin
    {
        $panel = $this->panelOf($message);
        $channel = $this->authorize(message: $message, actor: $actor, panel: $panel);

        $pin = DB::transaction(fn (): Pin => $this->pins->pin(
            channelId: (string) $channel->getKey(),
            messageId: (string) $message->getKey(),
            pinnedBy: $actor->getChatomId(),
            panel: $panel,
        ));

        if ($pin->wasRecentlyCreated) {
            $this->events->dispatch(new MessagePinned(channel: $channel, message: $message, pin: $pin));
        }

        return $pin;
    }

    /**
     * Unpin a message from its channel (idempotent: a missing pin is a no-op),
     * then fire MessageUnpinned after commit ONLY on a real transition — when a row
     * was actually deleted. Unpinning a non-pinned message succeeds without firing
     * the event (event = state transition, not request). Requires the actor to be a
     * member granted ChannelAction::PinMessage.
     *
     * @throws NotAMemberException when the actor is not a member of the channel
     * @throws ActionNotAllowedException when the member lacks the PinMessage grant
     */
    public function unpin(Message $message, Chatable $actor): void
    {
        $panel = $this->panelOf($message);
        $channel = $this->authorize(message: $message, actor: $actor, panel: $panel);

        $unpinned = DB::transaction(fn (): bool => $this->pins->unpin(
            channelId: (string) $channel->getKey(),
            messageId: (string) $message->getKey(),
            panel: $panel,
        ));

        if ($unpinned) {
            $this->events->dispatch(new MessageUnpinned(
                channel: $channel,
                message: $message,
                userId: $actor->getChatomId(),
            ));
        }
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
            limit: $limit ?? Config::paginationDefault(),
            panel: $this->panelOf($channel),
        );
    }

    /**
     * Resolve the message's channel and enforce the PinMessage rule (membership +
     * grant). Returns the channel so callers reuse it for the row write and event.
     */
    private function authorize(Message $message, Chatable $actor, ?string $panel): Channel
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
            throw new NotAMemberException("Actor [{$actor->getChatomId()}] is not a member of channel [{$channelId}].");
        }

        if (! $this->authorization->allows(
            member: $member,
            action: ChannelAction::PinMessage,
            channelType: (string) $channel->getAttribute('type'),
        )) {
            throw new ActionNotAllowedException("Actor [{$actor->getChatomId()}] may not pin messages in channel [{$channelId}].");
        }

        return $channel;
    }

    /**
     * The panel a model lives on, read from its discriminator attribute (null for
     * the default panel).
     */
    private function panelOf(Channel|Message $model): ?string
    {
        $panel = $model->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
