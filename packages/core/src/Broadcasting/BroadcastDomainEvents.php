<?php

declare(strict_types=1);

namespace Chatom\Broadcasting;

use Chatom\ChatManager;
use Chatom\Events\Extensions\ExtensionUpdated;
use Chatom\Events\Members\MemberAdded;
use Chatom\Events\Members\MemberRemoved;
use Chatom\Events\Members\MessagesRead;
use Chatom\Events\Messages\MessageDeleted;
use Chatom\Events\Messages\MessageEdited;
use Chatom\Events\Reactions\ReactionAdded;
use Chatom\Events\Reactions\ReactionRemoved;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Services\Members\ReadReceiptService;
use Chatom\Support\ChannelTypeRegistry;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The bridge from chatom domain events to the realtime transport (F4): the
 * services already dispatch one fact per mutation AFTER the row work commits, and
 * this subscriber fans each fact out over the panel's BroadcastDriver so the UI
 * stays in sync without re-querying. message.created is NOT handled here — the
 * send pipeline's BroadcastMessage pipe owns it; this covers only the mutations
 * (edit/delete, reaction add/remove, member add/remove, read cursor).
 *
 * Panel resolution mirrors PanelPolicyResolver: the model's `panel` discriminator
 * selects the panel, an unknown/missing one falls back to the default, and the
 * panel's broadcast override (panel-override ?? configured) names the driver.
 *
 * The fan-out is wrapped in DB::afterCommit for safety (F10 parity with
 * BroadcastMessage): every dispatch already happens after the service's
 * transaction commits, so outside a transaction afterCommit runs the callback
 * immediately — but the wrapper guarantees we never broadcast a mutation that a
 * surrounding transaction later rolls back. With the Null driver this is silent
 * (tests/CI).
 *
 * A read cursor advance ADDITIONALLY fans a viewer-scoped `viewer.read` out via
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
        private PanelRegistry $panels,
        private ChannelTypeRegistry $channelTypes,
        private ReadReceiptService $readReceipts,
    ) {}

    /**
     * Map each domain fact to its handler (idiomatic Laravel subscriber). The
     * dispatcher resolves this subscriber from the container, so the singleton
     * registries are injected once.
     *
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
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

        $this->fanOut(
            model: $message,
            channelId: (string) $message->getAttribute('channel_id'),
            event: 'message.updated',
            payload: [
                'id' => (string) $message->getKey(),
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

        $this->fanOut(
            model: $message,
            channelId: (string) $message->getAttribute('channel_id'),
            event: 'message.deleted',
            payload: [
                'id' => (string) $message->getKey(),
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

        $this->fanOut(
            model: $message,
            channelId: $channelId,
            event: 'reaction.added',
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
     * it), after-commit, panel-aware (the fanOut wrapper).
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

        $this->fanOut(
            model: $channel,
            channelId: (string) $channel->getKey(),
            event: 'member.added',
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

        $this->fanOut(
            model: $channel,
            channelId: (string) $channel->getKey(),
            event: 'member.removed',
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

        $this->fanOut(
            model: $channel,
            channelId: $channelId,
            event: 'message.read',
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
            payload: [
                'channel_id' => $channelId,
                'reader_id' => $readerId,
                'last_read_message_id' => $event->lastReadMessageId,
                // Computed as-of the read action (one query): markRead has already
                // persisted the reader's cursor (markMemberRead) before this subscriber
                // runs, so the count is correct here; only the toUser fan-out itself is
                // deferred to after-commit (fanOutToViewer).
                'unread_count' => $this->readReceipts->unreadCount(channel: $channel, actor: $event->reader),
            ],
        );
    }

    /**
     * Resolve the panel's broadcast driver from the model's discriminator and fan
     * the payload out to the channel, deferred to after the surrounding commit.
     *
     * @param  array<string, mixed>  $payload
     */
    private function fanOut(Model $model, string $channelId, string $event, array $payload): void
    {
        $driver = $this->panelOf($model)->driverOverride('broadcast');

        DB::afterCommit(fn () => $this->manager->broadcastDriver($driver)->toChannel(
            channelId: $channelId,
            event: $event,
            payload: $payload,
        ));
    }

    /**
     * Resolve the panel's broadcast driver from the model's discriminator and fan
     * the payload out to a single user's private channel (BroadcastDriver::toUser),
     * deferred to after the surrounding commit — mirrors fanOut(), but scoped to a
     * viewer instead of a channel. The HOST app is responsible for authorizing the
     * private `chatom.user.{userId}` channel (Echo) to the resolved chatom-actor
     * whose id === {userId}; /broadcasting/auth is a host/live-e2e concern and is
     * NOT built into this package.
     *
     * @param  array<string, mixed>  $payload
     */
    private function fanOutToViewer(Model $model, string $userId, string $event, array $payload): void
    {
        $driver = $this->panelOf($model)->driverOverride('broadcast');

        DB::afterCommit(fn () => $this->manager->broadcastDriver($driver)->toUser(
            userId: $userId,
            event: $event,
            payload: $payload,
        ));
    }

    /**
     * Whether the channel type opts into read events. A missing/unknown type
     * resolves to no read fan-out rather than throwing (mirrors the lenient panel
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
     * The panel that owns a model, by its `panel` discriminator. A non-string or
     * unregistered value falls back to the default panel (parity with
     * PanelPolicyResolver), so the broadcast override resolves to the right driver.
     */
    private function panelOf(Model $model): Panel
    {
        $name = $model->getAttribute('panel');

        if (! is_string($name) || ! $this->panels->has($name)) {
            return $this->panels->default();
        }

        return $this->panels->get($name);
    }
}
