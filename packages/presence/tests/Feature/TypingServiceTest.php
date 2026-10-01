<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Realtime\Events\TypingStarted;
use Chatom\Realtime\Events\TypingStopped;
use Chatom\Realtime\Internal\Services\TypingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

/**
 * Drives TypingService over the bound (ephemeral) PresenceStore. Typing state is a
 * short-TTL key "typing:{channelId}:{userId}", never the database (F10): start
 * touches it, stop forgets it, and the key self-expires after the configured
 * typing TTL so a dropped client stops typing on its own. Broadcasting goes to the
 * Null driver (config default), so it must be silent and never throw.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

function typingActor(string|int $id, string $name = 'Typer'): Actor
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

function typingService(): TypingService
{
    return app(TypingService::class);
}

function typingChannel(): Channel
{
    return Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);
}

// ---------------------------------------------------------------------------
// start — actor appears in typingIn, TypingStarted fired
// ---------------------------------------------------------------------------

it('marks an actor typing so typingIn contains them and fires TypingStarted', function (): void {
    Event::fake([TypingStarted::class]);

    $channel = typingChannel();

    typingService()->start($channel, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));

    $typing = typingService()->typingIn($channel);

    expect($typing)->toBeInstanceOf(Collection::class)
        ->and($typing->all())->toContain('user:6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');

    Event::assertDispatched(TypingStarted::class, function (TypingStarted $event) use ($channel): bool {
        return $event->channel->value === $channel->getKey()
            && (string) $event->actor->id === '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c';
    });
});

it('lists every actor currently typing in a channel', function (): void {
    $channel = typingChannel();

    typingService()->start($channel, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));
    typingService()->start($channel, typingActor('9f9d51bc-70ef-21ca-5c14-f307980a29d8'));

    expect(typingService()->typingIn($channel)->sort()->values()->all())->toBe(['user:6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', 'user:9f9d51bc-70ef-21ca-5c14-f307980a29d8']);
});

it('scopes typingIn to the given channel', function (): void {
    $channelA = typingChannel();
    $channelB = typingChannel();

    typingService()->start($channelA, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));
    typingService()->start($channelB, typingActor('9f9d51bc-70ef-21ca-5c14-f307980a29d8'));

    expect(typingService()->typingIn($channelA)->all())->toBe(['user:6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'])
        ->and(typingService()->typingIn($channelB)->all())->toBe(['user:9f9d51bc-70ef-21ca-5c14-f307980a29d8']);
});

// ---------------------------------------------------------------------------
// stop — actor leaves typingIn, TypingStopped fired
// ---------------------------------------------------------------------------

it('stops an actor typing so typingIn no longer contains them and fires TypingStopped', function (): void {
    $channel = typingChannel();
    typingService()->start($channel, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));

    Event::fake([TypingStopped::class]);

    typingService()->stop($channel, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));

    expect(typingService()->typingIn($channel)->all())->not->toContain('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');

    Event::assertDispatched(TypingStopped::class, function (TypingStopped $event) use ($channel): bool {
        return $event->channel->value === $channel->getKey()
            && (string) $event->actor->id === '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c';
    });
});

// ---------------------------------------------------------------------------
// TTL — a typing key self-expires after the configured typing TTL
// ---------------------------------------------------------------------------

it('expires a typing key after the configured typing TTL', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $ttl = config('chatom.presence.typing_ttl');

    $channel = typingChannel();
    typingService()->start($channel, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));

    expect(typingService()->typingIn($channel)->all())->toContain('user:6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');

    // Past the TTL boundary: the key is pruned, so the actor is no longer typing.
    Carbon::setTestNow(now()->addSeconds($ttl + 1));

    expect(typingService()->typingIn($channel)->all())->not->toContain('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c');
});

// ---------------------------------------------------------------------------
// broadcast on the Null driver is a silent no-op (does not throw)
// ---------------------------------------------------------------------------

it('broadcasts typing over the Null driver without throwing', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $channel = typingChannel();

    // start and stop both fan out to the Null broadcast driver; neither must throw.
    typingService()->start($channel, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));
    typingService()->stop($channel, typingActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));

    expect(typingService()->typingIn($channel)->all())->toBe([]);
});
