<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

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
});
