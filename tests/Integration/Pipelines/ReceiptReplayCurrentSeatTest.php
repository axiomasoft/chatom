<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * R6 / D24: a receipt replay decides in a decision frame of its own — the receipt gate opens it through the mandatory
 * currentReads — and a locked seat read outside a frame is refused, so a gate that replayed without the frame fails on
 * every engine instead of silently reading the host transaction's snapshot.
 */
uses(RefreshDatabase::class);

const REPLAY_ACTOR = '2b7c4d1e-8f90-7a12-b345-c6d7e8f9a0b1';

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function replayActor(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return REPLAY_ACTOR;
        }

        public function getChatomName(): string
        {
            return 'Replay';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function replayChannel(): Channel
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => REPLAY_ACTOR]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => REPLAY_ACTOR,
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);

    return $channel;
}

function replaySend(Channel $channel, string $body): Message
{
    return app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: replayActor(), body: $body, clientMessageId: 'replay-key'));
}

it('refuses a locked seat read outside a decision frame', function (): void {
    $channel = replayChannel();

    expect(fn () => app(SenderAuthorization::class)->lockedMemberOf((string) $channel->getKey(), ActorRef::of('user', REPLAY_ACTOR)))
        ->toThrow(LogicException::class, 'needs an open decision frame');
});

it('reads a seat plainly outside a frame and holds one seat row per frame inside it', function (): void {
    $channel = replayChannel();
    $authorization = app(SenderAuthorization::class);
    $ref = ActorRef::of('user', REPLAY_ACTOR);

    $plain = $authorization->memberOf((string) $channel->getKey(), $ref);
    [$first, $again] = $authorization->deciding(static fn (): array => [
        $authorization->lockedMemberOf((string) $channel->getKey(), $ref),
        $authorization->memberOf((string) $channel->getKey(), $ref),
    ]);

    expect($plain)->toBeInstanceOf(ChannelMember::class)
        ->and($first)->toBeInstanceOf(ChannelMember::class)
        ->and($again)->toBe($first);
});

it('replays a send key in a decision frame of the receipt gate, reading the seat with a lock', function (): void {
    $channel = replayChannel();
    $sent = replaySend($channel, 'first body');
    $locks = 0;
    DB::listen(static function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from ["`]?chatom_members["`]?.*\bfor update\b/i', $query->sql) === 1) {
            $locks++;
        }
    });

    $replayed = replaySend($channel, 'first body');

    expect($replayed->getKey())->toBe($sent->getKey())
        ->and(Message::query()->count())->toBe(1);

    if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        // Reauthorize locks the seat in its frame, the replay in its own: both decide on the row as committed now.
        expect($locks)->toBe(2);
    }
});
