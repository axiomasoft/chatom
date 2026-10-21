<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Events\ReactionAdded;
use Chatom\Reactions\Events\ReactionRemoved;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Services\ReactionService;
use Chatom\Reactions\Models\Reaction;
use Chatom\Testkit\Internal\Services\QueryProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

/**
 * Drives ReactionService against the default-space SQLite schema. Reactions carry
 * a denormalised reaction_summary (emoji => count) on the message, recomputed on
 * every add/remove so reads never aggregate. Authorization is delegated to
 * SenderAuthorization::canReact (BOTH the channel-type reactions flag AND the
 * AddReaction grant). The actor is a Actor stub.
 */
uses(RefreshDatabase::class);

function reactionActor(string|int $id, string $name = 'Reactor'): Actor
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

function reactionService(): ReactionService
{
    return app(ReactionService::class);
}

/**
 * A channel of the given type plus an active membership for each actor identifier so
 * canReact (membership + flag + grant) resolves. The 'messaging' preset enables
 * reactions and grants member add_reaction; 'support' disables reactions.
 */
function reactionChannel(string $type = 'messaging', array $memberIds = ['14106c7e-2907-6a75-01b2-5177e2848fcc']): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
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

    return $channel;
}

function reactionMessage(Channel $channel, string|int $senderId = '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'body' => 'react to me',
        'status' => MessageStatus::Sent,
        'silent' => false,
    ]);
}

// ---------------------------------------------------------------------------
// add — reaction row + summary refresh + ReactionAdded
// ---------------------------------------------------------------------------

it('adds a reaction, refreshes the message summary and fires ReactionAdded', function (): void {
    Event::fake([ReactionAdded::class]);

    $channel = reactionChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = reactionMessage($channel);

    $reaction = reactionService()->add($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    expect($reaction)->toBeInstanceOf(Reaction::class)
        ->and($reaction->exists)->toBeTrue()
        ->and($reaction->emoji)->toBe('👍')
        ->and((string) $reaction->actor_id)->toBe('14106c7e-2907-6a75-01b2-5177e2848fcc');

    // The denormalised summary on the message reflects the new count.
    expect($message->fresh()->reaction_summary)->toBe(['👍' => 1]);

    Event::assertDispatched(ReactionAdded::class, function (ReactionAdded $event) use ($message): bool {
        return $event->message->value === (string) $message->getKey()
            && $event->emoji === '👍';
    });
});

it('aggregates distinct emojis and counts in the message summary', function (): void {
    $channel = reactionChannel(memberIds: ['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), '👍');
    reactionService()->add($message, reactionActor('9f9d51bc-70ef-21ca-5c14-f307980a29d8'), '👍');
    reactionService()->add($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), '🎉');

    // Exact emoji => count map (order of the group-by keys is not part of the contract).
    expect($message->fresh()->reaction_summary)->toEqualCanonicalizing(['👍' => 2, '🎉' => 1]);
});

it('projects real reaction transitions without recounting the entire reaction set', function (): void {
    $id = '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c';
    $channel = reactionChannel(memberIds: [$id]);
    $message = reactionMessage($channel);
    $actor = reactionActor($id);

    $trace = QueryProbe::capture(function () use ($message, $actor): void {
        reactionService()->add($message, $actor, '👍');
        reactionService()->add($message, $actor, '👍');
        reactionService()->add($message, $actor, '🎉');
        reactionService()->remove($message, $actor, '👍');
        reactionService()->remove($message, $actor, '👍');
    });

    expect($message->fresh()->reaction_summary)->toBe(['🎉' => 1])
        ->and(strtolower($trace->sqlBlob()))->not->toContain('group by');
});

// ---------------------------------------------------------------------------
// add — idempotent on (message, user, emoji)
// ---------------------------------------------------------------------------

it('is idempotent on the same message+user+emoji: no duplicate row, count stays one', function (): void {
    $channel = reactionChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = reactionMessage($channel);

    $first = reactionService()->add($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');
    $second = reactionService()->add($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    expect($second->getKey())->toBe($first->getKey())
        ->and(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(1)
        ->and($message->fresh()->reaction_summary)->toBe(['👍' => 1]);
});

it('fires ReactionAdded exactly once on the transition, not on the idempotent repeat', function (): void {
    Event::fake([ReactionAdded::class]);

    $channel = reactionChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = reactionMessage($channel);

    // First add: a real transition (row created).
    reactionService()->add($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');
    // Same actor, same emoji again: an idempotent no-op, NOT a transition.
    reactionService()->add($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    // Event = state transition (mirrors PresenceService): one row created, one event.
    Event::assertDispatchedTimes(ReactionAdded::class, 1);
});

// ---------------------------------------------------------------------------
// add — channel type with reactions=false is rejected
// ---------------------------------------------------------------------------

it('rejects a reaction on a channel type with reactions disabled', function (): void {
    // 'support' ships with reactions => false.
    $channel = reactionChannel(type: 'support', memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = reactionMessage($channel);

    try {
        reactionService()->add($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');
        $this->fail('Expected ReactionNotAllowedException on a reactions-disabled channel type.');
    } catch (ReactionNotAllowedException) {
        expect(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(0)
            ->and($message->fresh()->reaction_summary)->toBeNull();
    }
});

it('rejects a reaction from a non-member', function (): void {
    $channel = reactionChannel(memberIds: ['aa08769c-dcb2-6674-c670-6093503ff0a3']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('bed945e0-718a-8762-91b2-2dd13f70586a'), '👍');
})->throws(ReactionNotAllowedException::class);

// ---------------------------------------------------------------------------
// remove — summary refresh + ReactionRemoved
// ---------------------------------------------------------------------------

it('removes a reaction, refreshes the summary and fires ReactionRemoved', function (): void {
    $channel = reactionChannel(memberIds: ['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), '👍');
    reactionService()->add($message, reactionActor('9f9d51bc-70ef-21ca-5c14-f307980a29d8'), '👍');

    expect($message->fresh()->reaction_summary)->toBe(['👍' => 2]);

    Event::fake([ReactionRemoved::class]);

    reactionService()->remove($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), '👍');

    expect($message->fresh()->reaction_summary)->toBe(['👍' => 1])
        ->and(Reaction::query()->where('message_id', $message->getKey())->where('actor_id', '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c')->count())
        ->toBe(0);

    Event::assertDispatched(ReactionRemoved::class, function (ReactionRemoved $event) use ($message): bool {
        return $event->message->value === (string) $message->getKey()
            && $event->actor->id === '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'
            && $event->emoji === '👍';
    });
});

it('nulls the message summary when the last reaction is removed', function (): void {
    $channel = reactionChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');
    reactionService()->remove($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    expect($message->fresh()->reaction_summary)->toBeNull();
});

it('removing a reaction that was never there is a no-op: fires NO ReactionRemoved', function (): void {
    Event::fake([ReactionRemoved::class]);

    $channel = reactionChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = reactionMessage($channel);

    // Nothing was ever added: removing succeeds harmlessly.
    reactionService()->remove($message, reactionActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    expect(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(0)
        ->and($message->fresh()->reaction_summary)->toBeNull();

    // Event = state transition: no row deleted, so ReactionRemoved must NOT fire
    // (mirrors PresenceService markOffline on an already-offline actor).
    Event::assertNotDispatched(ReactionRemoved::class);
});

// ---------------------------------------------------------------------------
// summary(message, for) — aggregate with optional `me`
// ---------------------------------------------------------------------------

it('returns the emoji counts as a summary collection', function (): void {
    $channel = reactionChannel(memberIds: ['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), '👍');
    reactionService()->add($message, reactionActor('9f9d51bc-70ef-21ca-5c14-f307980a29d8'), '👍');
    reactionService()->add($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), '🎉');

    $summary = reactionService()->summary($message);

    expect($summary)->toBeInstanceOf(Collection::class)
        ->and($summary->get('👍')['count'])->toBe(2)
        ->and($summary->get('🎉')['count'])->toBe(1);
});

it('annotates the summary with `me` for the emojis the actor reacted with', function (): void {
    $channel = reactionChannel(memberIds: ['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), '👍');
    reactionService()->add($message, reactionActor('9f9d51bc-70ef-21ca-5c14-f307980a29d8'), '🎉');

    $summary = reactionService()->summary($message, reactionActor('6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));

    expect($summary->get('👍')['me'])->toBeTrue()
        // alice did not add 🎉, so it is not `me`.
        ->and($summary->get('🎉')['me'])->toBeFalse();
});

it('treats a lost insert race on the reaction identity as unchanged, not as an error', function (): void {
    // A concurrent writer committed the same (message, actor, emoji) after this
    // transition read "no reaction": the unique index fires and the repository
    // must recognise its own identity key instead of rethrowing.
    $actorId = '14106c7e-2907-6a75-01b2-5177e2848fcc';
    $channel = reactionChannel(memberIds: [$actorId]);
    $message = reactionMessage($channel);
    $repository = app(ReactionRepository::class);
    $context = $repository->lockReactionTransition((string) $channel->getKey(), (string) $message->getKey(), ActorRef::of('user', $actorId), '👍');

    Reaction::query()->create(['message_id' => $message->getKey(), 'actor_type' => 'user', 'actor_id' => $actorId, 'emoji' => '👍', 'created_at' => now()]);

    $result = $repository->transitionReactionAdd($context);

    expect($result->reaction)->toBeInstanceOf(Reaction::class)
        ->and(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(1);
});
