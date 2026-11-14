<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateStoreRepository;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageStreamCursor;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('reloads a persisted forum unread frontier independently of the PHP timezone', function (string $timezone): void {
    $channel = ForumChannel::query()->create(['type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => 'owner']);
    foreach ([1, 2, 3] as $position) {
        ForumMessage::query()->create([
            'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => 'owner', 'type' => 'regular',
            'status' => 'sent', 'position' => $position, 'position_source' => 'commit', 'body' => 'post '.$position,
            'created_at' => sprintf('2026-11-14 %02d:00:00', 9 + $position),
        ]);
    }
    $id = (string) $channel->getKey();
    $actor = ActorRef::of('user', 'reader');
    $reads = app(ForumReadStateReadRepository::class);
    $cursor = $reads->cursorAtPostNumber($id, 2);
    $originalTimezone = date_default_timezone_get();

    try {
        date_default_timezone_set($timezone);
        app(ForumReadStateStoreRepository::class)->advanceWatermark($actor, $id, 2, Carbon::now('UTC'), $cursor);

        expect($reads->unreadCountsFor($actor, [$id]))->toBe([$id => 1]);
    } finally {
        date_default_timezone_set($originalTimezone);
    }
})->with(['UTC', 'Europe/Astrakhan', 'America/New_York']);

it('derives Forum ordinals from stream created-at keys and omits deleted hidden missing and wrong-channel references', function (): void {
    $channel = ForumChannel::query()->create(['type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => 'owner']);
    $other = ForumChannel::query()->create(['type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => 'owner']);
    $message = static fn (string $status, int $position, string $createdAt): ForumMessage => ForumMessage::query()->create([
        'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => 'owner', 'type' => 'regular',
        'status' => $status, 'position' => $position, 'position_source' => 'commit', 'body' => $status, 'created_at' => $createdAt,
    ]);
    $first = $message('sent', 8, '2026-01-01 00:00:01');
    $hidden = $message('hidden', 9, '2026-01-01 00:00:02');
    $last = $message('sent', 2, '2026-01-01 00:00:03');
    $deleted = $message('sent', 10, '2026-01-01 00:00:04');
    $message('pending', 11, '2026-01-01 00:00:05');
    $deleted->delete();
    $reads = app(ForumReadStateReadRepository::class);
    expect($reads->postNumberOf((string) $channel->getKey(), (string) $last->getKey()))->toBe(2)
        ->and($reads->postNumberOf((string) $channel->getKey(), (string) $hidden->getKey()))->toBeNull()
        ->and($reads->postNumberOf((string) $channel->getKey(), (string) $deleted->getKey()))->toBeNull()
        ->and($reads->postNumberOf((string) $other->getKey(), (string) $first->getKey()))->toBeNull()
        ->and($reads->latestPostNumbersFor([(string) $channel->getKey(), (string) $other->getKey()]))
        ->toBe([(string) $channel->getKey() => 2, (string) $other->getKey() => 0]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect($reads->postNumberOf((string) $channel->getKey(), ' '.$last->getKey()))->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
    $stream = app(MessageStreamAggregates::class);
    $cursor = $stream->cursorAtOrdinal(SpaceId::from('forum'), ChannelId::from((string) $channel->getKey()), 1);
    $first->delete();
    expect($cursor->message->value)->toBe((string) $first->getKey())
        ->and($stream->countsAfterCursors(SpaceId::from('forum'), [(string) $channel->getKey() => $cursor]))
        ->toBe([(string) $channel->getKey() => 1]);
    $offsetCursor = new MessageStreamCursor($cursor->message, $cursor->createdAt->setTimezone(new DateTimeZone('+04:00')));
    expect($stream->countsAfterCursors(SpaceId::from('forum'), [(string) $channel->getKey() => $offsetCursor]))
        ->toBe([(string) $channel->getKey() => 1]);
});

it('keeps unread cursors and personal hides scoped to the selected space and actor type', function (): void {
    $id = '11111111-1111-4111-8111-111111111111';
    $messageId = '22222222-2222-4222-8222-222222222222';
    foreach ([Channel::class => Message::class, ForumChannel::class => ForumMessage::class] as $channelClass => $messageClass) {
        $channelClass::query()->create(['id' => $id, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 'shared']);
        $messageClass::query()->create([
            'id' => $messageId, 'channel_id' => $id, 'sender_type' => 'user', 'sender_id' => 'shared',
            'type' => 'regular', 'status' => 'sent', 'body' => 'still visible in the other space',
            'position' => 1, 'position_source' => 'commit',
        ]);
    }
    $default = app(SpaceDefinitions::class)->default();
    app(SpaceTransactions::class)->connection($default->spaceId())->table($default->table('message_hides'))->insert([
        'message_id' => $messageId, 'actor_type' => 'user', 'actor_id' => 'shared', 'created_at' => now(),
    ]);
    $stream = app(MessageStreamAggregates::class);
    expect($stream->countsAfterCursors(SpaceId::from('default'), [$id => null], ActorRef::of('user', 'shared')))->toBe([$id => 0])
        ->and($stream->countsAfterCursors(SpaceId::from('forum'), [$id => null], ActorRef::of('user', 'shared')))->toBe([$id => 1])
        ->and($stream->countsAfterCursors(SpaceId::from('default'), [$id => null], ActorRef::of('agent', 'shared')))->toBe([$id => 1]);
});
