<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\ChatManager;
use Chatom\Documents\Events\ExtensionUpdated;
use Chatom\Events\EventEnvelope;
use Chatom\Members\Events\MemberAdded;
use Chatom\Members\Events\MemberRemoved;
use Chatom\Messages\Events\MessageDeleted;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Reactions\Events\ReactionAdded;
use Chatom\Reactions\Events\ReactionRemoved;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\ReadState\Events\MessagesRead;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\ScopeResolver;
use Chatom\Spaces\Space;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The bridge from chatom domain events to the realtime transport (F4): the
 * services already dispatch one fact per mutation AFTER the row work commits, and
 * this subscriber fans each fact out over the space's BroadcastDriver so the UI
 * stays in sync without re-querying. message.created is NOT handled here — the
 * send pipeline's BroadcastMessage pipe owns it; this covers only the mutations
 * (edit/delete, reaction add/remove, member add/remove, watermark).
 *
 * Space resolution uses ScopeResolver: the model's `space` discriminator
 * selects the space; an unknown name fails closed and never defaults (P03.4).
 *
 * The fan-out is wrapped in DB::afterCommit for safety (F10 parity with
 * BroadcastMessage): every dispatch already happens after the service's
 * transaction commits, so outside a transaction afterCommit runs the callback
 * immediately — but the wrapper guarantees we never broadcast a mutation that a
 * surrounding transaction later rolls back. With the Null driver this is silent
 * (tests/CI).
 *
 * A watermark advance ADDITIONALLY fans a viewer-scoped `viewer.read` out via
 * BroadcastDriver::toUser(readerId), alongside the unchanged channel `message.read`
 * fan-out — so the reader's OTHER sessions (including ones not subscribed to that
 * channel, e.g. a channel-list / global unread badge) reconcile without a refetch.
 * A real extension-instance transition SIMILARLY, ADDITIONALLY fans a viewer-scoped
 * `viewer.extension_state` out via toUser(actorId) — but ONLY when the kind's handler
 * implements ProvidesViewerProjection (else honest skip, no event). The HOST app is
 * responsible for authorizing the private `chatom.user.{id}` channel (Echo) to the
 * resolved chatom-actor whose id === {id}; /broadcasting/auth is a host/live-e2e
 * concern, NOT built into this package.
 */
final readonly class BroadcastDomainEvents
{
    public function __construct(
        private ChatManager $manager,
        private ScopeResolver $scopes,
        private ChannelTypeRegistry $channelTypes,
        private ReadState $readState,
        private ActorDirectory $actors,
    ) {}

    /**
     * Map each domain fact to its handler (idiomatic Laravel subscriber). The
     * dispatcher resolves this subscriber from the container, so the singleton
     * registries are injected once.
     *
     * @return array<class-string, string>
     */
    public function subscribe(): array
    {
        return [
            MessageEdited::class => 'handleMessageEdited',
            MessageDeleted::class => 'handleMessageDeleted',
            ReactionAdded::class => 'handleReactionAdded',
            ReactionRemoved::class => 'handleReactionRemoved',
            ExtensionUpdated::class => 'handleExtensionUpdated',
            MemberAdded::class => 'handleMemberAdded',
            MemberRemoved::class => 'handleMemberRemoved',
            MessagesRead::class => 'handleMessagesRead',
        ];
    }

    public function handleMessageEdited(MessageEdited $event): void
    {
        $message = $event->message;

        $messageId = (string) $message->getKey();
        $revision = (int) $message->getAttribute('revision');

        $this->fanOut(
            model: $message,
            channelId: (string) $message->getAttribute('channel_id'),
            event: 'message.updated',
            eventId: 'message.updated:'.$messageId.':'.$revision,
            actorId: null,
            resourceRevision: $revision,
            channelPosition: $this->position($message),
            payload: [
                'id' => $messageId,
                'channel_id' => (string) $message->getAttribute('channel_id'),
                'type' => $message->type->value,
                'body' => $message->body,
                'edited_at' => $message->edited_at?->toIso8601String(),
            ],
        );
    }

    public function handleMessageDeleted(MessageDeleted $event): void
    {
        $message = $event->message;

        $messageId = (string) $message->getKey();
        $revision = (int) $message->getAttribute('revision');

        $this->fanOut(
            model: $message,
            channelId: (string) $message->getAttribute('channel_id'),
            event: 'message.deleted',
            eventId: 'message.deleted:'.$messageId.':'.$revision,
            actorId: null,
            resourceRevision: $revision,
            channelPosition: $this->position($message),
            payload: [
                'id' => $messageId,
                'channel_id' => (string) $message->getAttribute('channel_id'),
                'scope' => $event->scope->value,
            ],
        );
    }

    public function handleReactionAdded(ReactionAdded $event): void
    {
        $message = $event->message;
        $channelId = (string) $message->getAttribute('channel_id');

        $userId = (string) $event->reaction->getAttribute('user_id');

        $reactionId = (string) $event->reaction->getKey();

        $this->fanOut(
            model: $message,
            channelId: $channelId,
            event: 'reaction.added',
            eventId: 'reaction.added:'.$reactionId,
            actorId: $userId,
            payload: [
                'message_id' => (string) $message->getKey(),
                'channel_id' => $channelId,
                'emoji' => $event->reaction->getAttribute('emoji'),
                'user_id' => $userId,
                // Actor-tag (cross-cutting infra): the same `actor_id` every mutation
                // payload now carries, so one reconcile model dedups an optimistic
                // actor's own echo. Additive — `user_id` is kept for existing consumers.
                'actor_id' => $userId,
            ],
        );
    }

    public function handleReactionRemoved(ReactionRemoved $event): void
    {
        $message = $event->message;
        $channelId = (string) $message->getAttribute('channel_id');

        $userId = (string) $event->userId;

        $this->fanOut(
            model: $message,
            channelId: $channelId,
            event: 'reaction.removed',
            eventId: 'reaction.removed:'.(string) $message->getKey().':'.$userId.':'.$event->emoji,
            actorId: $userId,
            payload: [
                'message_id' => (string) $message->getKey(),
                'channel_id' => $channelId,
                'emoji' => $event->emoji,
                'user_id' => $userId,
                // Actor-tag (cross-cutting infra), additive — see handleReactionAdded.
                'actor_id' => $userId,
            ],
        );
    }

    /**
     * An interactive extension instance advanced to a new state (Slice 6a). Fans
     * `extension.updated` out to the message's channel, ACTOR-TAGGED: the payload
     * carries the acting `actor_id` (and the action's `idempotency_key` when one was
     * supplied) so the optimistic actor recognises its own echo and reconciles rather
     * than double-applying. The payload carries the shared resolved instance `data`
     * (the tally), NOT a per-viewer `voted` bit — that projection rides the REST
     * response. Dispatched only on a real transition (ExtensionActionService gates
     * it), after-commit, space-aware (the fanOut wrapper).
     *
     * ADDITIONALLY fans a viewer-scoped `viewer.extension_state` out to the ACTOR's
     * private user channel (toUser) — Slice p3s5b — carrying the actor's OWN
     * projected per-viewer state for this instance (a poll's voted/option_ids), so the
     * actor's OTHER sessions reconcile their own bit without a refetch. ONLY when
     * ExtensionActionService threaded a non-null `viewerState` onto the event — which
     * it does IFF the kind's handler implements ProvidesViewerProjection — else this is
     * an honest skip: no event, no fabricated state, for a kind with no viewer
     * projection contract. Gated by the SAME real-transition condition as
     * `extension.updated` (this handler only runs when ExtensionUpdated fired).
     */
    public function handleExtensionUpdated(ExtensionUpdated $event): void
    {
        $message = $event->message;
        $channelId = (string) $message->getAttribute('channel_id');

        $this->fanOut(
            model: $message,
            channelId: $channelId,
            event: 'extension.updated',
            eventId: 'extension.updated:'.$event->instanceId.':'.$event->version,
            actorId: $event->actorId,
            resourceRevision: $event->version,
            payload: [
                'message_id' => (string) $message->getKey(),
                'channel_id' => $channelId,
                'instance_id' => $event->instanceId,
                'type' => $event->type,
                'version' => $event->version,
                'data' => $event->data,
                'actor_id' => $event->actorId,
                'idempotency_key' => $event->idempotencyKey,
            ],
        );

        if ($event->viewerState === null) {
            return;
        }

        $this->fanOutToViewer(
            model: $message,
            userId: $event->actorId,
            event: 'viewer.extension_state',
            eventId: 'viewer.extension_state:'.$event->instanceId.':'.$event->actorId.':'.$event->version,
            actorId: $event->actorId,
            resourceRevision: $event->version,
            payload: [
                'message_id' => (string) $message->getKey(),
                'channel_id' => $channelId,
                'instance_id' => $event->instanceId,
                'type' => $event->type,
                'version' => $event->version,
                'viewer_state' => $event->viewerState,
                'actor_id' => $event->actorId,
                'idempotency_key' => $event->idempotencyKey,
            ],
        );
    }

    public function handleMemberAdded(MemberAdded $event): void
    {
        $channel = $event->channel;
        $member = $event->member;

        $channelId = (string) $channel->getKey();
        $userId = (string) $member->getAttribute('user_id');

        $this->fanOut(
            model: $channel,
            channelId: $channelId,
            event: 'member.added',
            eventId: 'member.added:'.$channelId.':'.$userId,
            actorId: null,
            payload: [
                'channel_id' => (string) $channel->getKey(),
                'user_id' => (string) $member->getAttribute('user_id'),
                'role' => $member->channel_role->value,
            ],
        );
    }

    public function handleMemberRemoved(MemberRemoved $event): void
    {
        $channel = $event->channel;

        $channelId = (string) $channel->getKey();
        $userId = (string) $event->userId;

        $this->fanOut(
            model: $channel,
            channelId: $channelId,
            event: 'member.removed',
            eventId: 'member.removed:'.$channelId.':'.$userId,
            actorId: null,
            payload: [
                'channel_id' => (string) $channel->getKey(),
                'user_id' => (string) $event->userId,
            ],
        );
    }

    /**
     * Read receipts fan out only when the channel type opts into read events
     * (ChannelTypeDefinition::readEvents). An unknown channel type does not throw
     * here — it simply means no read fan-out (config-flag honesty without a crash
     * on a stray type).
     *
     * Additionally fans a viewer-scoped `viewer.read` out to the reader's private
     * user channel (toUser), so the reader's OTHER sessions — including ones not
     * subscribed to this channel, e.g. a channel-list / global unread badge —
     * reconcile read state without a refetch. Gated by the same readEvents flag
     * and dispatched only on the same real cursor advance as `message.read` (this
     * handler only runs when MessagesRead fired, i.e. ReadReceiptService::markRead
     * already gated on a transition-or-noop check).
     */
    public function handleMessagesRead(MessagesRead $event): void
    {
        $channel = $event->channel;

        if (! $this->readEventsEnabled($channel->getAttribute('type'))) {
            return;
        }

        $channelId = (string) $channel->getKey();
        $readerId = (string) $event->reader->getChatomId();
        $space = $this->spaceOf($channel);

        $this->fanOut(
            model: $channel,
            channelId: $channelId,
            event: 'message.read',
            eventId: 'message.read:'.$channelId.':'.$readerId.':'.$event->lastReadMessageId,
            actorId: $readerId,
            payload: [
                'channel_id' => $channelId,
                'reader_id' => $readerId,
                'last_read_message_id' => $event->lastReadMessageId,
            ],
        );

        $this->fanOutToViewer(
            model: $channel,
            userId: $readerId,
            event: 'viewer.read',
            eventId: 'viewer.read:'.$channelId.':'.$readerId.':'.$event->lastReadMessageId,
            actorId: $readerId,
            payload: [
                'channel_id' => $channelId,
                'reader_id' => $readerId,
                'last_read_message_id' => $event->lastReadMessageId,
                // Computed as-of the read action (one query): markRead has already
                // persisted the reader's cursor (markMemberRead) before this subscriber
                // runs, so the count is correct here; only the toUser fan-out itself is
                // deferred to after-commit (fanOutToViewer).
                'unread_count' => $this->readState->unreadCount(new UnreadCount(
                    channel: ChannelId::from($channelId),
                    actor: $this->actors->refOf($event->reader),
                    space: SpaceId::from($space->getId()),
                )),
            ],
        );
    }

    /**
     * Resolve the space's broadcast driver from the model's discriminator and fan
     * the payload out to the channel, deferred to after the surrounding commit.
     *
     * @param  array<string, mixed>  $payload
     */
    /**
     * @param  array<string, mixed>  $payload
     */
    private function fanOut(
        Model $model,
        string $channelId,
        string $event,
        string $eventId,
        ?string $actorId,
        array $payload,
        ?int $resourceRevision = null,
        ?int $channelPosition = null,
    ): void {
        $space = $this->spaceOf($model);
        $driver = $space->driverOverride('broadcast');
        $envelope = EventEnvelope::wrap(
            wireKey: $event,
            eventId: $eventId,
            data: $payload,
            space: $space->getId(),
            actorId: $actorId,
            resourceRevision: $resourceRevision,
            channelPosition: $channelPosition,
        );

        DB::connection($space->connectionName())->afterCommit(fn () => $this->manager->broadcastDriver($driver)->toChannel(
            channelId: $channelId,
            event: $event,
            payload: $envelope,
        ));
    }

    /**
     * Resolve the space's broadcast driver from the model's discriminator and fan
     * the payload out to a single user's private channel (BroadcastDriver::toUser),
     * deferred to after the surrounding commit — mirrors fanOut(), but scoped to a
     * viewer instead of a channel. The HOST app is responsible for authorizing the
     * private `chatom.user.{userId}` channel (Echo) to the resolved chatom-actor
     * whose id === {userId}; /broadcasting/auth is a host/live-e2e concern and is
     * NOT built into this package.
     *
     * @param  array<string, mixed>  $payload
     */
    /**
     * @param  array<string, mixed>  $payload
     */
    private function fanOutToViewer(
        Model $model,
        string $userId,
        string $event,
        string $eventId,
        ?string $actorId,
        array $payload,
        ?int $resourceRevision = null,
    ): void {
        $space = $this->spaceOf($model);
        $driver = $space->driverOverride('broadcast');
        $envelope = EventEnvelope::wrap(
            wireKey: $event,
            eventId: $eventId,
            data: $payload,
            space: $space->getId(),
            actorId: $actorId,
            resourceRevision: $resourceRevision,
            shared: false,
        );

        DB::connection($space->connectionName())->afterCommit(fn () => $this->manager->broadcastDriver($driver)->toUser(
            userId: $userId,
            event: $event,
            payload: $envelope,
        ));
    }

    private function position(Model $model): ?int
    {
        $position = $model->getAttribute('position');

        return is_int($position) ? $position : (is_numeric($position) ? (int) $position : null);
    }

    /**
     * Whether the channel type opts into read events. A missing/unknown type
     * resolves to no read fan-out rather than throwing (mirrors the lenient space
     * resolution).
     */
    private function readEventsEnabled(mixed $type): bool
    {
        if (! is_string($type) || ! $this->channelTypes->has($type)) {
            return false;
        }

        return $this->channelTypes->get($type)->readEvents;
    }

    /**
     * The space that owns a model, by its `space` discriminator. Unknown names
     * never fall back to the default space (P03.4).
     */
    private function spaceOf(Model $model): Space
    {
        return $this->scopes->spaceFromModel($model);
    }
}
