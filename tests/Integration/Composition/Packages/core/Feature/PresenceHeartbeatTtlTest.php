<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Realtime\Events\PresenceChanged;
use Chatom\Realtime\Internal\Services\PresenceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

it('refreshes the heartbeat TTL on every call without repeating the online transition', function (): void {
    ChatomConfig::override(values: [
        'chatom.drivers.presence' => 'cache',
        'chatom.presence.heartbeat_ttl' => 10,
    ]);
    Event::fake([PresenceChanged::class]);
    $actor = new class implements Actor
    {
        public function getChatomId(): string
        {
            return '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c';
        }

        public function getChatomName(): string
        {
            return 'Heartbeat TTL fixture';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };

    try {
        Carbon::setTestNow('2026-06-29 12:00:00');
        $service = app(PresenceService::class);
        $service->heartbeat($actor);

        Carbon::setTestNow('2026-06-29 12:00:06');
        $service->heartbeat($actor);

        // The original key would have expired at :10; the refreshing heartbeat keeps it alive.
        Carbon::setTestNow('2026-06-29 12:00:11');
        expect($service->isOnline($actor))->toBeTrue()
            ->and($service->lastSeen($actor)?->format('H:i:s'))->toBe('12:00:06');
        Event::assertDispatchedTimes(PresenceChanged::class, 1);

        $service->heartbeat($actor);
        // The second key would have expired at :16; the third call extends it again.
        Carbon::setTestNow('2026-06-29 12:00:17');
        expect($service->isOnline($actor))->toBeTrue()
            ->and($service->lastSeen($actor)?->format('H:i:s'))->toBe('12:00:11');
        Event::assertDispatchedTimes(PresenceChanged::class, 1);

        Carbon::setTestNow('2026-06-29 12:00:22');
        expect($service->isOnline($actor))->toBeFalse()
            ->and($service->lastSeen($actor))->toBeNull();
        Event::assertDispatchedTimes(PresenceChanged::class, 1);
    } finally {
        Carbon::setTestNow();
    }
});
