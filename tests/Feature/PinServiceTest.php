<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Events\Pins\MessagePinned;
use Chatom\Events\Pins\MessageUnpinned;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Pins\Pin;
use Chatom\Services\Pins\PinService;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Drives PinService against the default-panel SQLite schema (Unit F1). The service
 * owns the membership + PinMessage grant rule (delegated to SenderAuthorization)
 * and the after-commit dispatch of MessagePinned / MessageUnpinned. Authorization
 * tells a non-member (NotAMemberException) apart from a seated member lacking the
 * grant (ActionNotAllowedException). Pinning is idempotent on channel+message; an
 * unpin of a non-pinned message is a no-op. The actor is a Chatable stub.
 */
uses(RefreshDatabase::class);

function pinServiceActor(string|int $id): Chatable
{
    return new class($id) implements Chatable
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function pinService(): PinService
{
    return app(PinService::class);
}

/**
 * A channel of the given type plus a membership for each [userId => role] pair.
 */
function pinServiceChannel(string $type = 'messaging', array $members = ['owner' => MemberRole::Owner]): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by' => 'creator',
    ]);

    foreach ($members as $userId => $role) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'user_id' => $userId,
            'channel_role' => $role,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

function pinServiceMessage(Channel $channel, string|int $senderId = 'author', string $body = 'pin me'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => $body,
    ]);
}

// ---------------------------------------------------------------------------
// pin — row + after-commit MessagePinned
// ---------------------------------------------------------------------------

it('pins a message and returns the Pin row stamped with the actor', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    $pin = pinService()->pin($message, pinServiceActor('owner'));

    expect($pin)->toBeInstanceOf(Pin::class)
        ->and($pin->exists)->toBeTrue()
        ->and((string) $pin->channel_id)->toBe((string) $channel->getKey())
        ->and((string) $pin->message_id)->toBe((string) $message->getKey())
        ->and((string) $pin->pinned_by)->toBe('owner')
        ->and($pin->pinned_at)->not->toBeNull();
});

it('dispatches MessagePinned only after the pin transaction closes', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    // Under RefreshDatabase the whole test runs inside one wrapper transaction, so
    // the baseline level is >= 1. The service opens its OWN nested transaction for
    // the write; "after commit" means that nested transaction has already closed by
    // the time the event fires, i.e. the level is back to the baseline (not deeper).
    $baseline = DB::transactionLevel();

    $levelAtDispatch = null;
    Event::listen(MessagePinned::class, function () use (&$levelAtDispatch): void {
        $levelAtDispatch = DB::transactionLevel();
    });

    $pin = pinService()->pin($message, pinServiceActor('owner'));

    expect($levelAtDispatch)->toBe($baseline)
        ->and(Pin::query()->whereKey($pin->getKey())->exists())->toBeTrue();
});

// ---------------------------------------------------------------------------
// pin — idempotent on channel+message
// ---------------------------------------------------------------------------

it('is idempotent on channel+message: a repeated pin returns the same row', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    $first = pinService()->pin($message, pinServiceActor('owner'));
    $second = pinService()->pin($message, pinServiceActor('owner'));

    expect($second->getKey())->toBe($first->getKey())
        ->and(Pin::query()->where('message_id', $message->getKey())->count())->toBe(1);
});

it('fires MessagePinned exactly once on the transition, not on the idempotent repeat', function (): void {
    Event::fake([MessagePinned::class]);

    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    // First pin: a real transition (row created).
    pinService()->pin($message, pinServiceActor('owner'));
    // Second pin while already pinned: an idempotent no-op, NOT a transition.
    pinService()->pin($message, pinServiceActor('owner'));

    // Event = state transition (mirrors PresenceService heartbeat): one row created,
    // one event — the repeat does not re-fire.
    Event::assertDispatchedTimes(MessagePinned::class, 1);
});

// ---------------------------------------------------------------------------
// pin — authorization split: non-member vs member-without-grant
// ---------------------------------------------------------------------------

it('rejects a pin from a non-member with NotAMemberException and writes no row', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    try {
        pinService()->pin($message, pinServiceActor('outsider'));
        $this->fail('Expected NotAMemberException for a non-member pinning.');
    } catch (NotAMemberException) {
        expect(Pin::query()->count())->toBe(0);
    }
});

it('rejects a pin from a seated member without the grant with ActionNotAllowedException', function (): void {
    // messaging member lacks pin_message.
    $channel = pinServiceChannel(members: ['member' => MemberRole::Member]);
    $message = pinServiceMessage($channel);

    try {
        pinService()->pin($message, pinServiceActor('member'));
        $this->fail('Expected ActionNotAllowedException for a member without the PinMessage grant.');
    } catch (ActionNotAllowedException) {
        expect(Pin::query()->count())->toBe(0);
    }
});

it('throws ChannelNotFoundException when the message channel is gone', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    // Detach the message from any resolvable channel.
    $message->forceFill(['channel_id' => 'ghost-channel'])->save();

    pinService()->pin($message->fresh(), pinServiceActor('owner'));
})->throws(ChannelNotFoundException::class);

// ---------------------------------------------------------------------------
// unpin — removes the row, no-op when absent, after-commit MessageUnpinned
// ---------------------------------------------------------------------------

it('unpins a pinned message and dispatches MessageUnpinned after the transaction closes', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    pinService()->pin($message, pinServiceActor('owner'));

    // Same after-commit proof as the pin test: the nested delete transaction has
    // already closed (level back to the RefreshDatabase baseline) when the event fires.
    $baseline = DB::transactionLevel();

    $levelAtDispatch = null;
    $eventUserId = null;
    Event::listen(MessageUnpinned::class, function (MessageUnpinned $event) use (&$levelAtDispatch, &$eventUserId): void {
        $levelAtDispatch = DB::transactionLevel();
        $eventUserId = (string) $event->userId;
    });

    pinService()->unpin($message, pinServiceActor('owner'));

    expect($levelAtDispatch)->toBe($baseline)
        ->and($eventUserId)->toBe('owner')
        ->and(Pin::query()->where('message_id', $message->getKey())->count())->toBe(0);
});

it('treats an unpin of a non-pinned message as a no-op: succeeds but fires NO event', function (): void {
    Event::fake([MessageUnpinned::class]);

    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $message = pinServiceMessage($channel);

    // Authorized and harmless: nothing to delete, no error.
    pinService()->unpin($message, pinServiceActor('owner'));

    expect(Pin::query()->count())->toBe(0);

    // Event = state transition: no row was deleted, so MessageUnpinned must NOT fire
    // (mirrors PresenceService markOffline on an already-offline actor).
    Event::assertNotDispatched(MessageUnpinned::class);
});

it('rejects an unpin from a member without the grant with ActionNotAllowedException', function (): void {
    $channel = pinServiceChannel(members: [
        'owner' => MemberRole::Owner,
        'member' => MemberRole::Member,
    ]);
    $message = pinServiceMessage($channel);

    pinService()->pin($message, pinServiceActor('owner'));

    try {
        pinService()->unpin($message, pinServiceActor('member'));
        $this->fail('Expected ActionNotAllowedException for a member without the PinMessage grant.');
    } catch (ActionNotAllowedException) {
        // The pin survives the denied unpin.
        expect(Pin::query()->where('message_id', $message->getKey())->count())->toBe(1);
    }
});

// ---------------------------------------------------------------------------
// pinsFor — cursor-paginated, newest-first, message eager-loaded
// ---------------------------------------------------------------------------

it('paginates channel pins newest-first with the message eager-loaded', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);

    $older = pinServiceMessage($channel, body: 'older');
    $newer = pinServiceMessage($channel, body: 'newer');

    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $older->getKey(),
        'pinned_by' => 'owner',
        'pinned_at' => now()->subMinutes(10),
    ]);
    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $newer->getKey(),
        'pinned_by' => 'owner',
        'pinned_at' => now(),
    ]);

    $page = pinService()->pinsFor($channel);

    expect($page)->toBeInstanceOf(CursorPaginator::class);

    $items = collect($page->items());

    expect($items->pluck('message_id')->map(fn ($id): string => (string) $id)->all())
        ->toBe([(string) $newer->getKey(), (string) $older->getKey()])
        // The message relation is eager-loaded (no lazy query needed).
        ->and($items->first()->relationLoaded('message'))->toBeTrue()
        ->and($items->first()->message->body)->toBe('newer');
});

it('scopes pinsFor to the given channel only', function (): void {
    $channel = pinServiceChannel(members: ['owner' => MemberRole::Owner]);
    $other = pinServiceChannel(members: ['owner' => MemberRole::Owner]);

    $mine = pinServiceMessage($channel, body: 'mine');
    $theirs = pinServiceMessage($other, body: 'theirs');

    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $mine->getKey(),
        'pinned_by' => 'owner',
        'pinned_at' => now(),
    ]);
    Pin::query()->create([
        'channel_id' => $other->getKey(),
        'message_id' => $theirs->getKey(),
        'pinned_by' => 'owner',
        'pinned_at' => now(),
    ]);

    $items = collect(pinService()->pinsFor($channel)->items());

    expect($items->pluck('message_id')->map(fn ($id): string => (string) $id)->all())
        ->toBe([(string) $mine->getKey()]);
});
