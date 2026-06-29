<?php

declare(strict_types=1);

namespace Chatom\Services\Presence;

use Chatom\ChatManager;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Presence\PresenceStore;
use Chatom\Events\Presence\TypingStarted;
use Chatom\Events\Presence\TypingStopped;
use Chatom\Models\Channels\Channel;
use Chatom\Support\Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;

/**
 * Typing indicators, EPHEMERAL by design (F10): state is a short-TTL key in the
 * PresenceStore (Redis/Cache/Array), never the database. start/stop touch/forget
 * the key and broadcast over the configured BroadcastDriver (Null = silent), so
 * typing never persists and never fans out through the message tables.
 *
 * Key shape: "typing:{channelId}:{userId}". A live key means "still typing"; it
 * self-expires after the typing TTL, so a dropped client stops typing without an
 * explicit stop.
 */
final readonly class TypingService
{
    public function __construct(
        private PresenceStore $presence,
        private ChatManager $manager,
        private Dispatcher $events,
    ) {}

    /**
     * Mark an actor as typing in a channel (refreshes the TTL), fire TypingStarted
     * and broadcast it on the channel's presence channel.
     */
    public function start(Channel $channel, Chatable $actor): void
    {
        $this->presence->touch(
            key: $this->key(channel: $channel, actor: $actor),
            ttlSeconds: Config::presenceTtl('typing'),
        );

        $this->events->dispatch(new TypingStarted(channel: $channel, actor: $actor));

        $this->broadcast(channel: $channel, actor: $actor, event: 'typing.started');
    }

    /**
     * Clear an actor's typing key in a channel, fire TypingStopped and broadcast
     * it.
     */
    public function stop(Channel $channel, Chatable $actor): void
    {
        $this->presence->forget(key: $this->key(channel: $channel, actor: $actor));

        $this->events->dispatch(new TypingStopped(channel: $channel, actor: $actor));

        $this->broadcast(channel: $channel, actor: $actor, event: 'typing.stopped');
    }

    /**
     * The ids of actors currently typing in a channel, read from the live typing
     * keys (expired keys are pruned by the store).
     *
     * @return Collection<int, string>
     */
    public function typingIn(Channel $channel): Collection
    {
        $prefix = "typing:{$channel->getKey()}:";

        return collect($this->presence->keys("{$prefix}*"))
            ->map(fn (string $key): string => substr($key, strlen($prefix)))
            ->values();
    }

    /**
     * Broadcast a typing event on the channel's presence channel over the default
     * broadcast driver.
     *
     * Unlike the send pipeline (BroadcastMessage), this deliberately resolves the
     * driver WITHOUT a panel-level override: typing's public API carries no panel
     * context, so there is no panel to read driverOverride('broadcast') from. The
     * default driver is used by design — parity with the override-deferral note on
     * Panel::driverOverride() (search/storage). Wiring a panel-aware typing
     * broadcast is deferred until the typing API gains a panel selector.
     */
    private function broadcast(Channel $channel, Chatable $actor, string $event): void
    {
        $this->manager->broadcastDriver()->toPresence(
            channelId: (string) $channel->getKey(),
            event: $event,
            payload: [
                'channel_id' => (string) $channel->getKey(),
                'user_id' => (string) $actor->getChatomId(),
            ],
        );
    }

    private function key(Channel $channel, Chatable $actor): string
    {
        return "typing:{$channel->getKey()}:{$actor->getChatomId()}";
    }
}
