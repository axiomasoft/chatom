<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Realtime\Events\PresenceChanged;
use Chatom\Realtime\Internal\Services\PresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

/**
 * Drives PresenceService over the bound (ephemeral) PresenceStore. Online state is
 * a short-TTL heartbeat key "online:{userId}", never the database (F10): the key
 * self-expires, so a dropped client goes offline without a signal. PresenceChanged
 * fires ONLY on a real transition (offline->online on the first heartbeat,
 * online->offline on markOffline), never on a refreshing heartbeat.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

function presenceActor(string|int $id, string $name = 'User'): Actor
{
    return new class($id, $name) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
            private readonly string $name,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function presenceService(): PresenceService
{
    return app(PresenceService::class);
}

function presenceChannel(array $memberIds = [], array $leftMemberIds = []): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    foreach ($leftMemberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'left_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

// ---------------------------------------------------------------------------
// heartbeat — sets online, fires PresenceChanged only on the offline->online edge
// ---------------------------------------------------------------------------

it('marks an actor online on heartbeat', function (): void {
    $actor = presenceActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');

    expect(presenceService()->isOnline($actor))->toBeFalse();

    presenceService()->heartbeat($actor);

    expect(presenceService()->isOnline($actor))->toBeTrue();
});

it('fires PresenceChanged(online) exactly once on the offline->online transition', function (): void {
    Event::fake([PresenceChanged::class]);

    $actor = presenceActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');

    // First heartbeat: a real transition.
    presenceService()->heartbeat($actor);
    // Second heartbeat while already online: a refresh, NOT a transition.
    presenceService()->heartbeat($actor);

    Event::assertDispatchedTimes(PresenceChanged::class, 1);
    Event::assertDispatched(PresenceChanged::class, function (PresenceChanged $event): bool {
        return (string) $event->actor->id === '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c' && $event->online === true;
    });
});

// ---------------------------------------------------------------------------
// markOffline — clears online, fires PresenceChanged(offline) only when online
// ---------------------------------------------------------------------------

it('marks an actor offline and fires PresenceChanged(offline) when they were online', function (): void {
    $actor = presenceActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');
    presenceService()->heartbeat($actor);

    Event::fake([PresenceChanged::class]);

    presenceService()->markOffline($actor);

    expect(presenceService()->isOnline($actor))->toBeFalse();

    Event::assertDispatchedTimes(PresenceChanged::class, 1);
    Event::assertDispatched(PresenceChanged::class, function (PresenceChanged $event): bool {
        return (string) $event->actor->id === '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c' && $event->online === false;
    });
});

it('markOffline is a no-op (no event) for an already-offline actor', function (): void {
    Event::fake([PresenceChanged::class]);

    presenceService()->markOffline(presenceActor('never-online'));

    Event::assertNotDispatched(PresenceChanged::class);
});

// ---------------------------------------------------------------------------
// onlineInChannel — channel's active members who are currently online
// ---------------------------------------------------------------------------

it('lists a channel active members who are currently online', function (): void {
    $channel = presenceChannel(
        memberIds: ['000036e1-a3be-7498-63d1-f668555272f5', '55345539-3f43-5704-c289-50eee6768de1', '4602b3f2-6ffd-eceb-0b44-8d2aa1f95885'],
        leftMemberIds: ['bb041dde-c324-d60a-068c-f220ffcfa65d'],
    );

    presenceService()->heartbeat(presenceActor('000036e1-a3be-7498-63d1-f668555272f5'));
    presenceService()->heartbeat(presenceActor('4602b3f2-6ffd-eceb-0b44-8d2aa1f95885'));
    // 'bb041dde-c324-d60a-068c-f220ffcfa65d' is online but no longer an active member — must be excluded.
    presenceService()->heartbeat(presenceActor('bb041dde-c324-d60a-068c-f220ffcfa65d'));

    $online = presenceService()->onlineInChannel($channel);

    expect($online)->toBeInstanceOf(Collection::class)
        ->and($online->sort()->values()->all())->toBe(['user:000036e1-a3be-7498-63d1-f668555272f5', 'user:4602b3f2-6ffd-eceb-0b44-8d2aa1f95885']);
});

// ---------------------------------------------------------------------------
// lastSeen — the actor's last heartbeat as a CarbonInterface, null when unseen
// ---------------------------------------------------------------------------

it('returns the last-seen time as a CarbonInterface after a heartbeat', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $actor = presenceActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');
    presenceService()->heartbeat($actor);

    $lastSeen = presenceService()->lastSeen($actor);

    expect($lastSeen)->toBeInstanceOf(CarbonInterface::class)
        ->and($lastSeen->getTimestamp())->toBe(Carbon::now()->getTimestamp());
});

it('returns null lastSeen for an actor that was never seen', function (): void {
    expect(presenceService()->lastSeen(presenceActor('ghost')))->toBeNull();
});

// ---------------------------------------------------------------------------
// TTL — the heartbeat key self-expires after the configured heartbeat TTL
// ---------------------------------------------------------------------------

it('goes offline once the heartbeat key passes the configured heartbeat TTL', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $ttl = config('chatom.presence.heartbeat_ttl');

    $actor = presenceActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');
    presenceService()->heartbeat($actor);

    expect(presenceService()->isOnline($actor))->toBeTrue();

    Carbon::setTestNow(now()->addSeconds($ttl + 1));

    expect(presenceService()->isOnline($actor))->toBeFalse()
        ->and(presenceService()->lastSeen($actor))->toBeNull();
});

it('re-fires PresenceChanged(online) when a heartbeat follows TTL expiry', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $ttl = config('chatom.presence.heartbeat_ttl');
    $actor = presenceActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');

    Event::fake([PresenceChanged::class]);

    presenceService()->heartbeat($actor);

    // After the key expires the actor is offline again, so the next heartbeat is a
    // genuine offline->online transition and fires PresenceChanged once more.
    Carbon::setTestNow(now()->addSeconds($ttl + 1));
    presenceService()->heartbeat($actor);

    Event::assertDispatchedTimes(PresenceChanged::class, 2);
});
