<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Services;

use Carbon\CarbonInterface;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Settings\PresenceSettings;
use Chatom\Members\Models\ChannelMember;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Events\PresenceChanged;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;

/**
 * Online presence, EPHEMERAL by design (F10): an actor's online state is a
 * short-TTL heartbeat key in the PresenceStore (Redis/Cache/Array), never the
 * database. A client calls heartbeat() on an interval; the key self-expires, so a
 * dropped client goes offline without an explicit signal.
 *
 * Key shape: "online:{userId}" — the same convention NotifyOfflineMembers reads
 * to decide offline push fan-out. PresenceChanged fires only on a real
 * transition (offline -> online on the first heartbeat, online -> offline on
 * markOffline), not on every refreshing heartbeat.
 */
final readonly class PresenceService
{
    public function __construct(
        private PresenceSettings $settings,
        private PresenceStore $presence,
        private ChannelRepository $channels,
        private Dispatcher $events,
        private ActorDirectory $actors,
    ) {}

    /**
     * Refresh an actor's online heartbeat (TTL). Fires PresenceChanged(online)
     * only when this is the transition from offline to online.
     */
    public function heartbeat(Actor $actor): void
    {
        $key = $this->key($actor);

        $wasOnline = $this->presence->exists($key);

        $this->presence->touch(key: $key, ttlSeconds: $this->settings->heartbeatTtl);

        if (! $wasOnline) {
            $this->events->dispatch(new PresenceChanged(actor: $this->actors->refOf($actor), online: true));
        }
    }

    /**
     * Force an actor offline (clears the heartbeat key) and fire
     * PresenceChanged(offline) when they were online.
     */
    public function markOffline(Actor $actor): void
    {
        $key = $this->key($actor);

        if (! $this->presence->exists($key)) {
            return;
        }

        $this->presence->forget($key);

        $this->events->dispatch(new PresenceChanged(actor: $this->actors->refOf($actor), online: false));
    }

    /**
     * Whether the actor's heartbeat is still live.
     */
    public function isOnline(Actor $actor): bool
    {
        return $this->presence->exists($this->key($actor));
    }

    /**
     * The ids of a channel's active members who are currently online.
     *
     * @return Collection<int, string>
     */
    public function onlineInChannel(Channel $channel): Collection
    {
        $space = $channel->chatomSpaceId();

        return $this->channels->activeMembers(channelId: (string) $channel->getKey(), space: $space)
            ->map(fn (ChannelMember $member): string => (string) ActorRef::of($member->getAttribute('user_type'), $member->getAttribute('user_id')))
            ->filter(fn (string $userId): bool => $this->presence->exists("online:{$userId}"))
            ->values();
    }

    /**
     * When the actor was last seen online (their last heartbeat), or null when
     * never seen / expired.
     */
    public function lastSeen(Actor $actor): ?CarbonInterface
    {
        return $this->presence->lastTouchedAt($this->key($actor));
    }

    private function key(Actor $actor): string
    {
        return 'online:'.app(ActorDirectory::class)->refOf($actor);
    }
}
