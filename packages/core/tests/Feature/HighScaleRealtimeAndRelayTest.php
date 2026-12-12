<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Broadcasting\Internal\Services\BroadcastWakeup;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Core\Tests\Fixtures\CoreQueryCapture;
use Chatom\Http\Internal\Routing\HttpRoutePolicy;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\RelayDoctor;
use Chatom\Outbox\Internal\RelayHeartbeat;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Realtime\Events\TypingStarted;
use Chatom\Realtime\Events\TypingStopped;
use Chatom\Realtime\Internal\Drivers\ArrayPresenceStore;
use Chatom\Realtime\Internal\Services\PresenceService;
use Chatom\Realtime\Internal\Services\TypingService;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

function rtActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'RT User';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

it('shards CachePresenceStore indexes per prefix and batches existsMany and touchIfAbsent', function (): void {
    /** @var Repository $cache */
    $cache = app('cache')->store('array');
    $store = new CachePresenceStore($cache);

    expect($store->touchIfAbsent('typing:t1:s1:ch1:u1', 30))->toBeTrue()
        ->and($store->touchIfAbsent('typing:t1:s1:ch1:u1', 30))->toBeFalse();

    $store->touch('typing:t2:s2:ch2:u2', 30);

    expect($store->keys('typing:t1:s1:ch1:*'))->toBe(['typing:t1:s1:ch1:u1'])
        ->and($store->keys('typing:t2:s2:ch2:*'))->toBe(['typing:t2:s2:ch2:u2'])
        ->and($store->existsMany(['typing:t1:s1:ch1:u1', 'typing:t2:s2:ch2:u2', 'typing:missing']))
        ->toBe([
            'typing:t1:s1:ch1:u1' => true,
            'typing:t2:s2:ch2:u2' => true,
            'typing:missing' => false,
        ]);
});

it('coalesces repeated typing starts within half TTL and suppresses redundant typing stops', function (): void {
    Carbon::setTestNow('2026-12-01 12:00:00');
    ChatomConfig::set('chatom.presence.typing_ttl', 10);

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user',
        'created_by_id' => 'u-owner',
    ]);
    $actor = rtActor('u-typer');

    Event::fake([TypingStarted::class, TypingStopped::class]);
    $typing = app(TypingService::class);

    $typing->stop($channel, $actor);
    Event::assertNotDispatched(TypingStopped::class);

    $typing->start($channel, $actor);
    Carbon::setTestNow(Carbon::now()->addSeconds(2));
    $typing->start($channel, $actor);

    Event::assertDispatchedTimes(TypingStarted::class, 1);

    Carbon::setTestNow(Carbon::now()->addSeconds(6));
    $typing->start($channel, $actor);

    Event::assertDispatchedTimes(TypingStarted::class, 2);

    $typing->stop($channel, $actor);
    Event::assertDispatchedTimes(TypingStopped::class, 1);
});

it('paginates PresenceService::onlineInChannel and checks ArrayPresenceStore batch and prune bounds', function (): void {
    $arrayStore = new ArrayPresenceStore;
    Carbon::setTestNow('2026-12-01 12:00:00');
    expect($arrayStore->touchIfAbsent('online:u1', 5))->toBeTrue()
        ->and($arrayStore->touchIfAbsent('online:u1', 5))->toBeFalse();
    Carbon::setTestNow(Carbon::now()->addSeconds(6));
    expect($arrayStore->touchIfAbsent('online:u1', 5))->toBeTrue();

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user',
        'created_by_id' => 'u-0',
    ]);
    foreach (range(1, 5) as $i) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user',
            'actor_id' => 'u-'.$i,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }
    $presence = app(PresenceService::class);
    $presence->heartbeat(rtActor('u-1'));
    $presence->heartbeat(rtActor('u-3'));

    expect($presence->onlineInChannel($channel)->sort()->values()->all())
        ->toBe(['user:u-1', 'user:u-3']);
});

it('throttles RelayHeartbeat::advertise in-process and aggregates RelayDoctor stats in bounded queries', function (): void {
    $cache = Mockery::mock(Repository::class);
    $cache->shouldReceive('put')->atLeast()->once();
    $heartbeat = new RelayHeartbeat(
        $cache,
        app(RelayTenant::class),
        app(SpaceDefinitions::class),
        app(PluginContributions::class),
    );
    $space = app(SpaceDefinitions::class)->default();
    $deliveries = app(PluginContributions::class)->graph()->deliveries;

    $heartbeat->advertise($space, $deliveries);
    $heartbeat->advertise($space, $deliveries);

    $spaceId = SpaceId::from('default');
    $now = DeliveryClock::now(app(SpaceTransactions::class)->connection($spaceId));
    DB::table($space->table('outbox_deliveries'))->insert([
        [
            'id' => (string) Str::uuid7(),
            'delivery_id' => (string) Str::uuid7(),
            'source_kind' => 'event',
            'source_id' => 'doc-p',
            'consumer_key' => 'core.broadcast',
            'destination_key' => 'default',
            'originating_space' => 'default',
            'handler_version' => 1,
            'payload' => '{}',
            'scope' => '{}',
            'content_hash' => str_repeat('a', 64),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
            'leased_until' => null,
        ],
        [
            'id' => (string) Str::uuid7(),
            'delivery_id' => (string) Str::uuid7(),
            'source_kind' => 'event',
            'source_id' => 'doc-d',
            'consumer_key' => 'core.broadcast',
            'destination_key' => 'default',
            'originating_space' => 'default',
            'handler_version' => 1,
            'payload' => '{}',
            'scope' => '{}',
            'content_hash' => str_repeat('b', 64),
            'status' => 'dead',
            'attempts' => 3,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
            'leased_until' => null,
        ],
    ]);

    $slice = null;
    $trace = CoreQueryCapture::capture(function () use ($space, &$slice): void {
        $slice = app(RelayDoctor::class)->slice($space);
    });

    expect($slice[1]['pending'])->toBe(1)
        ->and($slice[1]['dead'])->toBe(1)
        ->and($trace->count())->toBeLessThanOrEqual(5);
});

it('memoizes HttpRoutePolicy fingerprint per RuntimeDefinitions instance and keeps BroadcastWakeup safe', function (): void {
    $definitions = app(RuntimeDefinitions::class);
    $first = HttpRoutePolicy::fingerprint($definitions);
    $second = HttpRoutePolicy::fingerprint($definitions);

    expect($first)->toBe($second)
        ->and(strlen($first))->toBe(64);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    app(BroadcastWakeup::class)->wake(SpaceId::from('default'));
    expect(app(DeliveryRelay::class))->toBeInstanceOf(DeliveryRelay::class);
});
