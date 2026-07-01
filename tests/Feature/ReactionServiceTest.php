<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Events\Reactions\ReactionAdded;
use Chatom\Events\Reactions\ReactionRemoved;
use Chatom\Exceptions\Reactions\ReactionNotAllowedException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Reactions\Reaction;
use Chatom\Services\Reactions\ReactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

/**
 * Drives ReactionService against the default-panel SQLite schema. Reactions carry
 * a denormalised reaction_summary (emoji => count) on the message, recomputed on
 * every add/remove so reads never aggregate. Authorization is delegated to
 * SenderAuthorization::canReact (BOTH the channel-type reactions flag AND the
 * AddReaction grant). The actor is a Chatable stub.
 */
uses(RefreshDatabase::class);

function reactionActor(string|int $id, string $name = 'Reactor'): Chatable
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

function reactionService(): ReactionService
{
    return app(ReactionService::class);
}

/**
 * A channel of the given type plus an active membership for each user id so
 * canReact (membership + flag + grant) resolves. The 'messaging' preset enables
 * reactions and grants member add_reaction; 'support' disables reactions.
 */
function reactionChannel(string $type = 'messaging', array $memberIds = ['reactor']): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by' => 'creator',
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'user_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

function reactionMessage(Channel $channel, string|int $senderId = 'author'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => $senderId,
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

    $channel = reactionChannel(memberIds: ['reactor']);
    $message = reactionMessage($channel);

    $reaction = reactionService()->add($message, reactionActor('reactor'), '👍');

    expect($reaction)->toBeInstanceOf(Reaction::class)
        ->and($reaction->exists)->toBeTrue()
        ->and($reaction->emoji)->toBe('👍')
        ->and((string) $reaction->user_id)->toBe('reactor');

    // The denormalised summary on the message reflects the new count.
    expect($message->fresh()->reaction_summary)->toBe(['👍' => 1]);

    Event::assertDispatched(ReactionAdded::class, function (ReactionAdded $event) use ($message): bool {
        return $event->message->getKey() === $message->getKey()
            && $event->reaction->emoji === '👍';
    });
});

it('aggregates distinct emojis and counts in the message summary', function (): void {
    $channel = reactionChannel(memberIds: ['alice', 'bob']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('alice'), '👍');
    reactionService()->add($message, reactionActor('bob'), '👍');
    reactionService()->add($message, reactionActor('alice'), '🎉');

    // Exact emoji => count map (order of the group-by keys is not part of the contract).
    expect($message->fresh()->reaction_summary)->toEqualCanonicalizing(['👍' => 2, '🎉' => 1]);
});

// ---------------------------------------------------------------------------
// add — idempotent on (message, user, emoji)
// ---------------------------------------------------------------------------

it('is idempotent on the same message+user+emoji: no duplicate row, count stays one', function (): void {
    $channel = reactionChannel(memberIds: ['reactor']);
    $message = reactionMessage($channel);

    $first = reactionService()->add($message, reactionActor('reactor'), '👍');
    $second = reactionService()->add($message, reactionActor('reactor'), '👍');

    expect($second->getKey())->toBe($first->getKey())
        ->and(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(1)
        ->and($message->fresh()->reaction_summary)->toBe(['👍' => 1]);
});

it('fires ReactionAdded exactly once on the transition, not on the idempotent repeat', function (): void {
    Event::fake([ReactionAdded::class]);

    $channel = reactionChannel(memberIds: ['reactor']);
    $message = reactionMessage($channel);

    // First add: a real transition (row created).
    reactionService()->add($message, reactionActor('reactor'), '👍');
    // Same actor, same emoji again: an idempotent no-op, NOT a transition.
    reactionService()->add($message, reactionActor('reactor'), '👍');

    // Event = state transition (mirrors PresenceService): one row created, one event.
    Event::assertDispatchedTimes(ReactionAdded::class, 1);
});

// ---------------------------------------------------------------------------
// add — channel type with reactions=false is rejected
// ---------------------------------------------------------------------------

it('rejects a reaction on a channel type with reactions disabled', function (): void {
    // 'support' ships with reactions => false.
    $channel = reactionChannel(type: 'support', memberIds: ['reactor']);
    $message = reactionMessage($channel);

    try {
        reactionService()->add($message, reactionActor('reactor'), '👍');
        $this->fail('Expected ReactionNotAllowedException on a reactions-disabled channel type.');
    } catch (ReactionNotAllowedException) {
        expect(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(0)
            ->and($message->fresh()->reaction_summary)->toBeNull();
    }
});

it('rejects a reaction from a non-member', function (): void {
    $channel = reactionChannel(memberIds: ['member']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('outsider'), '👍');
})->throws(ReactionNotAllowedException::class);

// ---------------------------------------------------------------------------
// remove — summary refresh + ReactionRemoved
// ---------------------------------------------------------------------------

it('removes a reaction, refreshes the summary and fires ReactionRemoved', function (): void {
    $channel = reactionChannel(memberIds: ['alice', 'bob']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('alice'), '👍');
    reactionService()->add($message, reactionActor('bob'), '👍');

    expect($message->fresh()->reaction_summary)->toBe(['👍' => 2]);

    Event::fake([ReactionRemoved::class]);

    reactionService()->remove($message, reactionActor('alice'), '👍');

    expect($message->fresh()->reaction_summary)->toBe(['👍' => 1])
        ->and(Reaction::query()->where('message_id', $message->getKey())->where('user_id', 'alice')->count())
        ->toBe(0);

    Event::assertDispatched(ReactionRemoved::class, function (ReactionRemoved $event) use ($message): bool {
        return $event->message->getKey() === $message->getKey()
            && (string) $event->userId === 'alice'
            && $event->emoji === '👍';
    });
});

it('nulls the message summary when the last reaction is removed', function (): void {
    $channel = reactionChannel(memberIds: ['reactor']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('reactor'), '👍');
    reactionService()->remove($message, reactionActor('reactor'), '👍');

    expect($message->fresh()->reaction_summary)->toBeNull();
});

it('removing a reaction that was never there is a no-op: fires NO ReactionRemoved', function (): void {
    Event::fake([ReactionRemoved::class]);

    $channel = reactionChannel(memberIds: ['reactor']);
    $message = reactionMessage($channel);

    // Nothing was ever added: removing succeeds harmlessly.
    reactionService()->remove($message, reactionActor('reactor'), '👍');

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
    $channel = reactionChannel(memberIds: ['alice', 'bob']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('alice'), '👍');
    reactionService()->add($message, reactionActor('bob'), '👍');
    reactionService()->add($message, reactionActor('alice'), '🎉');

    $summary = reactionService()->summary($message);

    expect($summary)->toBeInstanceOf(Collection::class)
        ->and($summary->get('👍')['count'])->toBe(2)
        ->and($summary->get('🎉')['count'])->toBe(1);
});

it('annotates the summary with `me` for the emojis the actor reacted with', function (): void {
    $channel = reactionChannel(memberIds: ['alice', 'bob']);
    $message = reactionMessage($channel);

    reactionService()->add($message, reactionActor('alice'), '👍');
    reactionService()->add($message, reactionActor('bob'), '🎉');

    $summary = reactionService()->summary($message, reactionActor('alice'));

    expect($summary->get('👍')['me'])->toBeTrue()
        // alice did not add 🎉, so it is not `me`.
        ->and($summary->get('🎉')['me'])->toBeFalse();
});
