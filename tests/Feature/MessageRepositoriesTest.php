<?php

declare(strict_types=1);

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

/**
 * Drives the panel-aware Eloquent repositories directly against the default-panel
 * SQLite schema: create/find/idempotency-lookup/update/softDelete/getHistory on
 * messages, and the membership lookups the send pipeline relies on (memberOf /
 * isMember / roleOf / notifiableMemberIds) on channels.
 */
uses(RefreshDatabase::class);

function messageRepo(): MessageRepository
{
    return app(MessageRepository::class);
}

function channelRepo(): ChannelRepository
{
    return app(ChannelRepository::class);
}

function repoChannel(array $attributes = []): Channel
{
    return Channel::query()->create(array_merge([
        'type' => 'messaging',
        'created_by' => 'creator',
    ], $attributes));
}

function repoMember(Channel $channel, string|int $userId, array $attributes = []): ChannelMember
{
    return ChannelMember::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'user_id' => $userId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ], $attributes));
}

// ---------------------------------------------------------------------------
// EloquentMessageRepository
// ---------------------------------------------------------------------------

it('creates a message via the repository with the given attributes', function (): void {
    $channel = repoChannel();

    $message = messageRepo()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'u-1',
        'type' => MessageType::Regular,
        'body' => 'persisted',
        'status' => MessageStatus::Sent,
    ]);

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->exists)->toBeTrue()
        ->and($message->body)->toBe('persisted')
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and(messageRepo()->find((string) $message->getKey()))->not->toBeNull();
});

it('returns null when finding a missing message', function (): void {
    expect(messageRepo()->find('does-not-exist'))->toBeNull();
});

it('looks up a message by client_message_id for idempotency, scoped to the channel', function (): void {
    $channelA = repoChannel();
    $channelB = repoChannel();

    $message = messageRepo()->create([
        'channel_id' => $channelA->getKey(),
        'sender_id' => 'u-1',
        'type' => MessageType::Regular,
        'body' => 'keyed',
        'status' => MessageStatus::Sent,
        'client_message_id' => 'cmid-9',
    ]);

    expect(messageRepo()->findByClientMessageId((string) $channelA->getKey(), 'cmid-9')?->getKey())
        ->toBe($message->getKey())
        // Same client id in a different channel is not a match.
        ->and(messageRepo()->findByClientMessageId((string) $channelB->getKey(), 'cmid-9'))
        ->toBeNull();
});

it('updates a message and returns it refreshed', function (): void {
    $channel = repoChannel();

    $message = messageRepo()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'u-1',
        'type' => MessageType::Regular,
        'body' => 'before',
        'status' => MessageStatus::Sent,
    ]);

    $updated = messageRepo()->update($message, ['body' => 'after', 'edited_at' => now()]);

    expect($updated->body)->toBe('after')
        ->and($updated->edited_at)->toBeInstanceOf(Carbon::class)
        ->and(messageRepo()->find((string) $message->getKey())->body)->toBe('after');
});

it('soft-deletes a message through the repository', function (): void {
    $channel = repoChannel();

    $message = messageRepo()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'u-1',
        'type' => MessageType::Regular,
        'body' => 'gone',
        'status' => MessageStatus::Sent,
    ]);

    messageRepo()->softDelete($message);

    expect($message->trashed())->toBeTrue()
        ->and(messageRepo()->find((string) $message->getKey()))->toBeNull();
});

it('returns a cursor-paginated history newest-first, clamped to the configured max', function (): void {
    config()->set('chatom.pagination.max_limit', 3);

    $channel = repoChannel();

    $keys = [];

    foreach (range(1, 4) as $i) {
        Carbon::setTestNow(now()->addSeconds($i));

        $keys[] = messageRepo()->create([
            'channel_id' => $channel->getKey(),
            'sender_id' => 'u-1',
            'type' => MessageType::Regular,
            'body' => "m{$i}",
            'status' => MessageStatus::Sent,
        ])->getKey();
    }

    Carbon::setTestNow();

    // limit 1000 is clamped down to max_limit (3); newest first.
    $history = messageRepo()->getHistory((string) $channel->getKey(), limit: 1000);

    expect($history)->toBeInstanceOf(CursorPaginator::class)
        ->and($history->perPage())->toBe(3)
        ->and($history->items())->toHaveCount(3)
        ->and($history->items()[0]->getKey())->toBe($keys[3])
        ->and($history->items()[2]->getKey())->toBe($keys[1]);
});

// ---------------------------------------------------------------------------
// EloquentChannelRepository — membership lookups
// ---------------------------------------------------------------------------

it('finds and creates channels via the repository', function (): void {
    $created = channelRepo()->create(['type' => 'messaging', 'created_by' => 'c-1']);

    expect($created->exists)->toBeTrue()
        ->and(channelRepo()->find((string) $created->getKey())?->getKey())->toBe($created->getKey())
        ->and(channelRepo()->find('missing'))->toBeNull();
});

it('resolves an active membership and ignores a member who has left', function (): void {
    $channel = repoChannel();
    repoMember($channel, 'active-user');
    repoMember($channel, 'left-user', ['left_at' => now()]);

    expect(channelRepo()->memberOf((string) $channel->getKey(), 'active-user'))
        ->toBeInstanceOf(ChannelMember::class)
        ->and(channelRepo()->isMember((string) $channel->getKey(), 'active-user'))->toBeTrue()
        // left_at set => no longer an active member
        ->and(channelRepo()->memberOf((string) $channel->getKey(), 'left-user'))->toBeNull()
        ->and(channelRepo()->isMember((string) $channel->getKey(), 'left-user'))->toBeFalse()
        ->and(channelRepo()->isMember((string) $channel->getKey(), 'never-joined'))->toBeFalse();
});

it('reports a member role, or null for a non-member', function (): void {
    $channel = repoChannel();
    repoMember($channel, 'owner-user', ['channel_role' => MemberRole::Owner]);

    expect(channelRepo()->roleOf((string) $channel->getKey(), 'owner-user'))->toBe(MemberRole::Owner)
        ->and(channelRepo()->roleOf((string) $channel->getKey(), 'stranger'))->toBeNull();
});

it('lists notifiable member ids, excluding the sender and opted-out / departed members', function (): void {
    $channel = repoChannel();

    repoMember($channel, 'sender');
    repoMember($channel, 'recipient-on', ['notifications' => true]);
    repoMember($channel, 'recipient-off', ['notifications' => false]);
    repoMember($channel, 'recipient-left', ['notifications' => true, 'left_at' => now()]);

    $ids = channelRepo()->notifiableMemberIds((string) $channel->getKey(), 'sender')
        ->map(fn ($id): string => (string) $id)
        ->all();

    expect($ids)->toContain('recipient-on')
        ->and($ids)->not->toContain('sender')
        ->and($ids)->not->toContain('recipient-off')
        ->and($ids)->not->toContain('recipient-left');
});
