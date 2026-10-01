<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Events\MessagesRead;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * Drives ReadReceiptService against the default-space SQLite schema. Read-state is
 * a cursor on the membership row (last_read_message_id / last_read_at + a zeroed
 * unread_count), never a row per recipient (F7). unreadCount is computed on demand
 * and MUST exclude the reader's own messages, silent messages and soft-deleted
 * rows. The actor is a Actor stub.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

function readReceiptActor(string|int $id, string $name = 'Reader'): Actor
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

function readReceiptService(): ReadReceiptService
{
    return app(ReadReceiptService::class);
}

function rrChannel(array $attributes = []): Channel
{
    return Channel::query()->create(array_merge([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ], $attributes));
}

function rrMember(Channel $channel, string|int $userId, array $attributes = []): ChannelMember
{
    return ChannelMember::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'user_type' => 'user',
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
        'sender_type' => 'user',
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
    $member = rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', ['unread_count' => 7]);

    $m1 = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'one']);
    Carbon::setTestNow(now()->addSecond());
    $latest = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'two']);

    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'));

    $member->refresh();

    expect((string) $member->last_read_message_id)->toBe((string) $latest->getKey())
        ->and($member->last_read_at)->not->toBeNull()
        ->and($member->last_read_at)->toBeInstanceOf(Carbon::class)
        ->and($member->unread_count)->toBe(0);

    Event::assertDispatched(MessagesRead::class, function (MessagesRead $event) use ($channel, $latest): bool {
        return $event->channel->value === (string) $channel->getKey()
            && $event->reader->id === '1de9b0a3-0075-ae8c-303e-b420c103c320'
            && $event->lastRead->value === (string) $latest->getKey();
    });
});

it('marks read up to an explicit message rather than the latest', function (): void {
    $channel = rrChannel();
    $member = rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    $target = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'target']);
    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'later']);

    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    expect((string) $member->refresh()->last_read_message_id)->toBe((string) $target->getKey());
});

it('is a no-op when the reader is not an active member', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');

    readReceiptService()->markRead($channel, readReceiptActor('7fbf8a8b-90bc-bb2b-a650-cc8b0714b739'));

    Event::assertNotDispatched(MessagesRead::class);
});

it('is a no-op when the channel has no messages', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    $member = rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', ['unread_count' => 3]);

    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'));

    expect($member->refresh()->last_read_message_id)->toBeNull()
        ->and($member->unread_count)->toBe(3);

    Event::assertNotDispatched(MessagesRead::class);
});

it('does not rewind the watermark when marking an older message after a newer one', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    $member = rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    Carbon::setTestNow('2026-06-29 12:00:00');
    $older = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'older']);
    Carbon::setTestNow(now()->addSecond());
    $newer = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'newer']);

    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $newer);
    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $older);

    $member->refresh();

    expect((string) $member->last_read_message_id)->toBe((string) $newer->getKey())
        ->and($member->last_read_position)->toBe((int) $newer->position);

    Event::assertDispatchedTimes(MessagesRead::class, 1);
});

it('does NOT fire MessagesRead when re-marking the position the cursor already holds', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    $member = rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    $target = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'only']);
    $member->forceFill([
        'last_read_message_id' => $target->getKey(),
        'last_read_position' => (int) $target->position,
    ])->save();

    // The cursor already sits on this message: re-marking advances nothing, so the
    // read fact (and any realtime fan-out) must stay silent — event = transition.
    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    Event::assertNotDispatched(MessagesRead::class);
});

it('fires MessagesRead exactly once on a forward cursor advance', function (): void {
    Event::fake([MessagesRead::class]);
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = rrChannel();
    rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    $first = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'one']);
    Carbon::setTestNow(now()->addSecond());
    $second = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'two']);

    // First read up to $first is a real advance; re-marking $first changes nothing
    // (silent); advancing to $second is a second real transition.
    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $first);
    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $first);
    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $second);

    Event::assertDispatchedTimes(MessagesRead::class, 2);
});

// ---------------------------------------------------------------------------
// unreadCount (F7) — excludes own / silent / soft-deleted, honours the cursor
// ---------------------------------------------------------------------------

it('counts unread messages after the cursor, excluding the reader own messages', function (): void {
    $channel = rrChannel();
    rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'from-other-1']);
    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'from-other-2']);
    // The reader's own message must NOT count towards their unread.
    rrMessage($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', ['body' => 'mine']);

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320')))->toBe(2);
});

it('excludes silent messages from the unread count', function (): void {
    $channel = rrChannel();
    rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'loud']);
    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'silent', 'silent' => true]);

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320')))->toBe(1);
});

it('excludes soft-deleted messages from the unread count', function (): void {
    $channel = rrChannel();
    rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'kept']);
    $deleted = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'gone']);
    $deleted->delete();

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320')))->toBe(1);
});

it('excludes moderation-hidden messages from history, unread and read targets', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    $readerId = '1de9b0a3-0075-ae8c-303e-b420c103c320';
    $member = rrMember($channel, $readerId);
    $senderId = '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef';
    $visible = rrMessage($channel, $senderId, ['body' => 'visible']);
    $pending = rrMessage($channel, $senderId, ['body' => 'pending', 'status' => MessageStatus::Pending]);
    $hidden = rrMessage($channel, $senderId, ['body' => 'hidden', 'status' => MessageStatus::Hidden]);

    expect(readReceiptService()->unreadCount($channel, readReceiptActor($readerId)))->toBe(1);
    expect(app(MessageRepository::class)
        ->getHistory((string) $channel->getKey())->pluck('id')->all())->toBe([$visible->getKey()]);

    readReceiptService()->markRead($channel, readReceiptActor($readerId), $hidden);
    readReceiptService()->markRead($channel, readReceiptActor($readerId), $pending);
    expect($member->fresh()->last_read_position)->toBeNull();

    readReceiptService()->markRead($channel, readReceiptActor($readerId));
    expect($member->fresh()->last_read_position)->toBe((int) $visible->position);
    Event::assertDispatchedTimes(MessagesRead::class, 1);

    $later = rrMessage($channel, $senderId, ['body' => 'later']);
    readReceiptService()->markRead($channel, readReceiptActor($readerId), $later);
    expect(readReceiptService()->readBy($hidden))->toBeEmpty();
});

it('rejects a read target deleted after the caller loaded it', function (): void {
    Event::fake([MessagesRead::class]);

    $channel = rrChannel();
    $readerId = '1de9b0a3-0075-ae8c-303e-b420c103c320';
    $member = rrMember($channel, $readerId);
    $target = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $target->newQuery()->whereKey($target->getKey())->delete();

    readReceiptService()->markRead($channel, readReceiptActor($readerId), $target);

    expect($member->fresh()->last_read_position)->toBeNull();
    Event::assertNotDispatched(MessagesRead::class);
});

it('counts only messages created after the cursor', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = rrChannel();
    rrMember($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    $read = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'already-read']);

    Carbon::setTestNow(now()->addSecond());
    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'new-1']);
    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'new-2']);

    Carbon::setTestNow();

    readReceiptService()->markRead($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $read);

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320')))->toBe(2);
});

it('returns zero unread for a non-member', function (): void {
    $channel = rrChannel();
    rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');

    expect(readReceiptService()->unreadCount($channel, readReceiptActor('7fbf8a8b-90bc-bb2b-a650-cc8b0714b739')))->toBe(0);
});

// ---------------------------------------------------------------------------
// totalUnread — summed across the actor's channels
// ---------------------------------------------------------------------------

it('sums unread across every channel the actor is an active member of', function (): void {
    $reader = readReceiptActor('1de9b0a3-0075-ae8c-303e-b420c103c320');

    $channelA = rrChannel();
    rrMember($channelA, '1de9b0a3-0075-ae8c-303e-b420c103c320');
    rrMessage($channelA, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'a1']);
    rrMessage($channelA, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'a2']);

    $channelB = rrChannel();
    rrMember($channelB, '1de9b0a3-0075-ae8c-303e-b420c103c320');
    rrMessage($channelB, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'b1']);
    // Reader's own message in B does not count.
    rrMessage($channelB, '1de9b0a3-0075-ae8c-303e-b420c103c320', ['body' => 'b-mine']);

    // A channel the reader has LEFT does not contribute.
    $channelC = rrChannel();
    rrMember($channelC, '1de9b0a3-0075-ae8c-303e-b420c103c320', ['left_at' => now()]);
    rrMessage($channelC, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'c1']);

    expect(readReceiptService()->totalUnread($reader))->toBe(3);
});

// ---------------------------------------------------------------------------
// readBy — members whose cursor reached the message, sender excluded
// ---------------------------------------------------------------------------

it('reports the active members who have read a message, excluding the sender', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = rrChannel();
    rrMember($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    rrMember($channel, 'c69a3852-f2a1-65c7-a9f3-70f28996e486');
    rrMember($channel, '3eceb9aa-b184-aef4-e75e-d7d143c559d2');

    $message = rrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'who saw this']);

    // reader-yes read AFTER the message; reader-no never read.
    Carbon::setTestNow(now()->addMinute());
    readReceiptService()->markRead($channel, readReceiptActor('c69a3852-f2a1-65c7-a9f3-70f28996e486'), $message);

    Carbon::setTestNow();

    $readers = readReceiptService()->readBy($message)
        ->map(fn (ChannelMember $member): string => (string) $member->user_id)
        ->all();

    expect($readers)->toContain('c69a3852-f2a1-65c7-a9f3-70f28996e486')
        ->and($readers)->not->toContain('3eceb9aa-b184-aef4-e75e-d7d143c559d2')
        // The sender is never reported among the readers.
        ->and($readers)->not->toContain('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
});
