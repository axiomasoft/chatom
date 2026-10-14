<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

/**
 * Drives the space-aware Eloquent repositories directly against the default-space
 * SQLite schema: create/find/idempotency-lookup/update/softDelete/getHistory on
 * messages, and the membership lookups the send pipeline relies on (memberOf /
 * isMember / roleOf / notifiableMembers) on channels.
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
        'created_by_type' => 'user', 'created_by_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ], $attributes));
}

function repoMember(Channel $channel, string|int $userId, array $attributes = []): ChannelMember
{
    return ChannelMember::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user',
        'actor_id' => $userId,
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
        'sender_type' => 'user', 'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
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
    expect(messageRepo()->find('b6957d04-6266-83da-3854-974e02e35fdd'))->toBeNull();
});

it('looks up a message by client_message_id for idempotency, scoped to the channel', function (): void {
    $channelA = repoChannel();
    $channelB = repoChannel();

    $message = messageRepo()->create([
        'channel_id' => $channelA->getKey(),
        'sender_type' => 'user', 'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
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
        'sender_type' => 'user', 'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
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
        'sender_type' => 'user', 'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
        'type' => MessageType::Regular,
        'body' => 'gone',
        'status' => MessageStatus::Sent,
    ]);

    messageRepo()->softDelete($message);

    expect($message->trashed())->toBeTrue()
        ->and(messageRepo()->find((string) $message->getKey()))->toBeNull();
});

it('returns a cursor-paginated history newest-first, clamped to the configured max', function (): void {
    ChatomConfig::override(['chatom.pagination.default_limit' => 3, 'chatom.pagination.max_limit' => 3]);

    $channel = repoChannel();

    $keys = [];

    foreach (range(1, 4) as $i) {
        Carbon::setTestNow(now()->addSeconds($i));

        $keys[] = messageRepo()->create([
            'channel_id' => $channel->getKey(),
            'sender_type' => 'user', 'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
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
    $created = channelRepo()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => '298a664f-356e-310d-baf9-117a0d108b1e']);

    expect($created->exists)->toBeTrue()
        ->and(channelRepo()->find((string) $created->getKey())?->getKey())->toBe($created->getKey())
        ->and(channelRepo()->find('ea21841d-a70e-6405-af19-fabc4ff8bdd9'))->toBeNull();
});

it('resolves an active membership and ignores a member who has left', function (): void {
    $channel = repoChannel();
    repoMember($channel, '770c47fc-138c-ad58-5ce8-c5fbff62cd73');
    repoMember($channel, '78d156b0-4761-3f10-a7e5-7b41e3455cc6', ['left_at' => now()]);

    expect(channelRepo()->memberOf((string) $channel->getKey(), ActorRef::of('user', '770c47fc-138c-ad58-5ce8-c5fbff62cd73')))
        ->toBeInstanceOf(ChannelMember::class)
        ->and(channelRepo()->isMember((string) $channel->getKey(), ActorRef::of('user', '770c47fc-138c-ad58-5ce8-c5fbff62cd73')))->toBeTrue()
        // left_at set => no longer an active member
        ->and(channelRepo()->memberOf((string) $channel->getKey(), ActorRef::of('user', '78d156b0-4761-3f10-a7e5-7b41e3455cc6')))->toBeNull()
        ->and(channelRepo()->isMember((string) $channel->getKey(), ActorRef::of('user', '78d156b0-4761-3f10-a7e5-7b41e3455cc6')))->toBeFalse()
        ->and(channelRepo()->isMember((string) $channel->getKey(), ActorRef::of('user', 'a8d50c72-9ed7-f70d-5c96-639293181312')))->toBeFalse();
});

it('reports a member role, or null for a non-member', function (): void {
    $channel = repoChannel();
    repoMember($channel, '1740aa90-649d-a01d-9e3d-84337f6a36dc', ['channel_role' => MemberRole::Owner]);

    expect(channelRepo()->roleOf((string) $channel->getKey(), ActorRef::of('user', '1740aa90-649d-a01d-9e3d-84337f6a36dc')))->toBe(MemberRole::Owner)
        ->and(channelRepo()->roleOf((string) $channel->getKey(), ActorRef::of('user', '7fbf8a8b-90bc-bb2b-a650-cc8b0714b739')))->toBeNull();
});

it('lists notifiable members, excluding the sender and opted-out / departed members', function (): void {
    $channel = repoChannel();

    repoMember($channel, '86c61d25-9785-7a96-ae3a-6048b5e7c5a7');
    repoMember($channel, 'c3250d74-2f86-cf74-fee6-46470067ed55', ['notifications' => true]);
    repoMember($channel, '0c48a983-bbd1-9002-e483-259d526568a5', ['notifications' => false]);
    repoMember($channel, '0347e2f0-98ba-9749-38b5-f395fc032a12', ['notifications' => true, 'left_at' => now()]);

    $ids = channelRepo()->notifiableMembers((string) $channel->getKey(), ActorRef::of('user', '86c61d25-9785-7a96-ae3a-6048b5e7c5a7'))
        ->map(fn (ActorRef $member): string => $member->id)
        ->all();

    expect($ids)->toContain('c3250d74-2f86-cf74-fee6-46470067ed55')
        ->and($ids)->not->toContain('86c61d25-9785-7a96-ae3a-6048b5e7c5a7')
        ->and($ids)->not->toContain('0c48a983-bbd1-9002-e483-259d526568a5')
        ->and($ids)->not->toContain('0347e2f0-98ba-9749-38b5-f395fc032a12');
});
