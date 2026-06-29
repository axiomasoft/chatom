<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Events\Members\MessagesRead;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Services\Members\ReadReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * Drives ReadReceiptService against the default-panel SQLite schema. Read-state is
 * a cursor on the membership row (last_read_message_id / last_read_at + a zeroed
 * unread_count), never a row per recipient (F7). unreadCount is computed on demand
 * and MUST exclude the reader's own messages, silent messages and soft-deleted
 * rows. The actor is a Chatable stub.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

function readReceiptActor(string|int $id, string $name = 'Reader'): Chatable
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

function readReceiptService(): ReadReceiptService
{
    return app(ReadReceiptService::class);
}

function rrChannel(array $attributes = []): Channel
{
    return Channel::query()->create(array_merge([
        'type' => 'messaging',
        'created_by' => 'creator',
    ], $attributes));
}

function rrMember(Channel $channel, string|int $userId, array $attributes = []): ChannelMember
{
    return ChannelMember::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'user_id' => $userId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ], $attributes));
}

function rrMessage(Channel $channel, string|int $senderId, array $attributes = []): Message
{
    return Message::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'body' => 'hi',
        'status' => MessageStatus::Sent,
        'silent' => false,
    ], $attributes));
}

// ---------------------------------------------------------------------------
// markRead — advance the cursor, zero the counter, fire MessagesRead
// ---------------------------------------------------------------------------

it('advances the cursor, zeroes the unread counter and fires MessagesRead', function (): void {
    Event::fake([MessagesRead::class]);
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = rrChannel();
    $member = rrMember($channel, 'reader', ['unread_count' => 7]);

    $m1 = rrMessage($channel, 'author', ['body' => 'one']);
    Carbon::setTestNow(now()->addSecond());
    $latest = rrMessage($channel, 'author', ['body' => 'two']);

    readReceiptService()->markRead($channel, readReceiptActor('reader'));

    $member->refresh();

    expect((string) $member->last_read_message_id)->toBe((string) $latest->getKey())
        ->and($member->last_read_at)->not->toBeNull()
        ->and($member->last_read_at)->toBeInstanceOf(Carbon::class)
        ->and($member->unread_count)->toBe(0);

    Event::assertDispatched(MessagesRead::class, function (MessagesRead $event) use ($channel, $latest): bool {
        return $event->channel->getKey() === $channel->getKey()
            && (string) $event->reader->getChatomId() === 'reader'
            && $event->lastReadMessageId === (string) $latest->getKey();
    });
});

it('marks read up to an explicit message rather than the latest', function (): void {
    $channel = rrChannel();
    $member = rrMember($channel, 'reader');

    $target = rrMessage($channel, 'author', ['body' => 'target']);
    rrMessage($channel, 'author', ['body' => 'later']);

    readReceiptService()->markRead($channel, readReceiptActor('reader'), $target);

    expect((string) $member->refresh()->last_read_message_id)->toBe((string) $target->getKey());
});

it('is a no-op when the reader is not an active member', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    rrMessage($channel, 'author');

    readReceiptService()->markRead($channel, readReceiptActor('stranger'));

    Event::assertNotDispatched(MessagesRead::class);
});

it('is a no-op when the channel has no messages', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    $member = rrMember($channel, 'reader', ['unread_count' => 3]);

    readReceiptService()->markRead($channel, readReceiptActor('reader'));

    expect($member->refresh()->last_read_message_id)->toBeNull()
        ->and($member->unread_count)->toBe(3);

    Event::assertNotDispatched(MessagesRead::class);
});

it('does NOT fire MessagesRead when re-marking the position the cursor already holds', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    $member = rrMember($channel, 'reader');

    $target = rrMessage($channel, 'author', ['body' => 'only']);
    $member->forceFill(['last_read_message_id' => $target->getKey()])->save();

    // The cursor already sits on this message: re-marking advances nothing, so the
    // read fact (and any realtime fan-out) must stay silent — event = transition.
    readReceiptService()->markRead($channel, readReceiptActor('reader'), $target);

    Event::assertNotDispatched(MessagesRead::class);
});

it('fires MessagesRead exactly once on a forward cursor advance', function (): void {
    Event::fake([MessagesRead::class]);
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = rrChannel();
    rrMember($channel, 'reader');

    $first = rrMessage($channel, 'author', ['body' => 'one']);
    Carbon::setTestNow(now()->addSecond());
    $second = rrMessage($channel, 'author', ['body' => 'two']);

    // First read up to $first is a real advance; re-marking $first changes nothing
    // (silent); advancing to $second is a second real transition.
    readReceiptService()->markRead($channel, readReceiptActor('reader'), $first);
    readReceiptService()->markRead($channel, readReceiptActor('reader'), $first);
    readReceiptService()->markRead($channel, readReceiptActor('reader'), $second);

    Event::assertDispatchedTimes(MessagesRead::class, 2);
});

// ---------------------------------------------------------------------------
// unreadCount (F7) — excludes own / silent / soft-deleted, honours the cursor
// ---------------------------------------------------------------------------

it('counts unread messages after the cursor, excluding the reader own messages', function (): void {
    $channel = rrChannel();
    rrMember($channel, 'reader');

    rrMessage($channel, 'author', ['body' => 'from-other-1']);
    rrMessage($channel, 'author', ['body' => 'from-other-2']);
    // The reader's own message must NOT count towards their unread.
    rrMessage($channel, 'reader', ['body' => 'mine']);

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('reader')))->toBe(2);
});

it('excludes silent messages from the unread count', function (): void {
    $channel = rrChannel();
    rrMember($channel, 'reader');

    rrMessage($channel, 'author', ['body' => 'loud']);
    rrMessage($channel, 'author', ['body' => 'silent', 'silent' => true]);

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('reader')))->toBe(1);
});

it('excludes soft-deleted messages from the unread count', function (): void {
    $channel = rrChannel();
    rrMember($channel, 'reader');

    rrMessage($channel, 'author', ['body' => 'kept']);
    $deleted = rrMessage($channel, 'author', ['body' => 'gone']);
    $deleted->delete();

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('reader')))->toBe(1);
});

it('counts only messages created after the cursor', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = rrChannel();
    rrMember($channel, 'reader');

    $read = rrMessage($channel, 'author', ['body' => 'already-read']);

    Carbon::setTestNow(now()->addSecond());
    rrMessage($channel, 'author', ['body' => 'new-1']);
    rrMessage($channel, 'author', ['body' => 'new-2']);

    Carbon::setTestNow();

    readReceiptService()->markRead($channel, readReceiptActor('reader'), $read);

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('reader')))->toBe(2);
});

it('returns zero unread for a non-member', function (): void {
    $channel = rrChannel();
    rrMessage($channel, 'author');

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('stranger')))->toBe(0);
});

// ---------------------------------------------------------------------------
// totalUnread — summed across the actor's channels
// ---------------------------------------------------------------------------

it('sums unread across every channel the actor is an active member of', function (): void {
    $reader = readReceiptActor('reader');

    $channelA = rrChannel();
    rrMember($channelA, 'reader');
    rrMessage($channelA, 'author', ['body' => 'a1']);
    rrMessage($channelA, 'author', ['body' => 'a2']);

    $channelB = rrChannel();
    rrMember($channelB, 'reader');
    rrMessage($channelB, 'author', ['body' => 'b1']);
    // Reader's own message in B does not count.
    rrMessage($channelB, 'reader', ['body' => 'b-mine']);

    // A channel the reader has LEFT does not contribute.
    $channelC = rrChannel();
    rrMember($channelC, 'reader', ['left_at' => now()]);
    rrMessage($channelC, 'author', ['body' => 'c1']);

    expect(readReceiptService()->totalUnread($reader))->toBe(3);
});

// ---------------------------------------------------------------------------
// readBy — members whose cursor reached the message, sender excluded
// ---------------------------------------------------------------------------

it('reports the active members who have read a message, excluding the sender', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = rrChannel();
    rrMember($channel, 'author');
    rrMember($channel, 'reader-yes');
    rrMember($channel, 'reader-no');

    $message = rrMessage($channel, 'author', ['body' => 'who saw this']);

    // reader-yes read AFTER the message; reader-no never read.
    Carbon::setTestNow(now()->addMinute());
    readReceiptService()->markRead($channel, readReceiptActor('reader-yes'), $message);

    Carbon::setTestNow();

    $readers = readReceiptService()->readBy($message)
        ->map(fn (ChannelMember $member): string => (string) $member->user_id)
        ->all();

    expect($readers)->toContain('reader-yes')
        ->and($readers)->not->toContain('reader-no')
        // The sender is never reported among the readers.
        ->and($readers)->not->toContain('author');
});
