<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Events\Presence\TypingStarted;
use Chatom\Events\Presence\TypingStopped;
use Chatom\Models\Channels\Channel;
use Chatom\Services\Presence\TypingService;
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

function typingActor(string|int $id, string $name = 'Typer'): Chatable
{
    return new class($id, $name) implements Chatable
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
        'created_by' => 'creator',
    ]);
}

// ---------------------------------------------------------------------------
// start — actor appears in typingIn, TypingStarted fired
// ---------------------------------------------------------------------------

it('marks an actor typing so typingIn contains them and fires TypingStarted', function (): void {
    Event::fake([TypingStarted::class]);

    $channel = typingChannel();

    typingService()->start($channel, typingActor('alice'));

    $typing = typingService()->typingIn($channel);

    expect($typing)->toBeInstanceOf(Collection::class)
        ->and($typing->all())->toContain('alice');

    Event::assertDispatched(TypingStarted::class, function (TypingStarted $event) use ($channel): bool {
        return $event->channel->getKey() === $channel->getKey()
            && (string) $event->actor->getChatomId() === 'alice';
    });
});

it('lists every actor currently typing in a channel', function (): void {
    $channel = typingChannel();

    typingService()->start($channel, typingActor('alice'));
    typingService()->start($channel, typingActor('bob'));

    expect(typingService()->typingIn($channel)->sort()->values()->all())->toBe(['alice', 'bob']);
});

it('scopes typingIn to the given channel', function (): void {
    $channelA = typingChannel();
    $channelB = typingChannel();

    typingService()->start($channelA, typingActor('alice'));
    typingService()->start($channelB, typingActor('bob'));

    expect(typingService()->typingIn($channelA)->all())->toBe(['alice'])
        ->and(typingService()->typingIn($channelB)->all())->toBe(['bob']);
});

// ---------------------------------------------------------------------------
// stop — actor leaves typingIn, TypingStopped fired
// ---------------------------------------------------------------------------

it('stops an actor typing so typingIn no longer contains them and fires TypingStopped', function (): void {
    $channel = typingChannel();
    typingService()->start($channel, typingActor('alice'));

    Event::fake([TypingStopped::class]);

    typingService()->stop($channel, typingActor('alice'));

    expect(typingService()->typingIn($channel)->all())->not->toContain('alice');

    Event::assertDispatched(TypingStopped::class, function (TypingStopped $event) use ($channel): bool {
        return $event->channel->getKey() === $channel->getKey()
            && (string) $event->actor->getChatomId() === 'alice';
    });
});

// ---------------------------------------------------------------------------
// TTL — a typing key self-expires after the configured typing TTL
// ---------------------------------------------------------------------------

it('expires a typing key after the configured typing TTL', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $ttl = config('chatom.presence.typing_ttl');

    $channel = typingChannel();
    typingService()->start($channel, typingActor('alice'));

    expect(typingService()->typingIn($channel)->all())->toContain('alice');

    // Past the TTL boundary: the key is pruned, so the actor is no longer typing.
    Carbon::setTestNow(now()->addSeconds($ttl + 1));

    expect(typingService()->typingIn($channel)->all())->not->toContain('alice');
});

// ---------------------------------------------------------------------------
// broadcast on the Null driver is a silent no-op (does not throw)
// ---------------------------------------------------------------------------

it('broadcasts typing over the Null driver without throwing', function (): void {
    config()->set('chatom.drivers.broadcast', 'null');

    $channel = typingChannel();

    // start and stop both fan out to the Null broadcast driver; neither must throw.
    typingService()->start($channel, typingActor('alice'));
    typingService()->stop($channel, typingActor('alice'));

    expect(typingService()->typingIn($channel)->all())->toBe([]);
});
