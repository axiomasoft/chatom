<?php

declare(strict_types=1);

use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Data\OwnedTimestampReference;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\OwnedMessageMetric;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

it('adds an activity hint for unscored and newer channels without changing the owner query layout', function (): void {
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $topics = app(CompiledSchema::class)->space('forum')->table('topics');
    $expected = [];
    foreach ([null, '2026-01-01 00:00:00', '2026-01-03 00:00:00'] as $n => $scoredAt) {
        $channel = ForumChannel::query()->create([
            'id' => (string) Str::uuid(), 'type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => 'owner',
            'last_message_at' => '2026-01-02 00:00:00',
        ]);
        $connection->table($topics)->insert(['channel_id' => $channel->getKey(), 'slug' => 'activity-'.$n, 'score_updated_at' => $scoredAt, 'created_at' => now(), 'updated_at' => now()]);

        if ($n < 2) {
            $expected[] = $channel->getKey();
        }
    }
    $query = $connection->table($topics.' as owned')->select('owned.channel_id')->orderBy('owned.channel_id')->limit(20);
    $before = [$query->columns, $query->from, $query->joins, $query->orders, $query->limit, $query->lock];
    app(ChannelListingScope::class)->whereActivityAfter($query, $space,
        new ChannelReference('owned'), new OwnedTimestampReference('owned', 'score_updated_at'));
    sort($expected, SORT_STRING);
    expect($query->pluck('owned.channel_id')->all())->toBe($expected)
        ->and([$query->columns, $query->from, $query->joins, $query->orders, $query->limit, $query->lock])->toBe($before);
});

it('reduces only owned scores of stream messages in snapshot and current row-locked modes without mutating the owner query', function (): void {
    $channel = ForumChannel::query()->create(['id' => (string) Str::uuid(), 'type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => 'owner']);
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $table = app(CompiledSchema::class)->space('forum')->table('message_vote_stats');
    $sentId = null;
    foreach (['sent' => 3, 'hidden' => 50, 'pending' => 100] as $status => $score) {
        $message = ForumMessage::query()->create([
            'id' => (string) Str::uuid(), 'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => 'owner',
            'type' => 'regular', 'status' => $status, 'body' => $status,
        ]);
        $connection->table($table)->insert(['message_id' => $message->getKey(), 'score' => $score, 'created_at' => now(), 'updated_at' => now()]);

        if ($status === 'sent') {
            $sentId = $message->getKey();
        }
    }
    $source = $connection->table($table.' as owned');
    $before = [$source->toSql(), $source->getBindings()];
    $metric = new OwnedMessageMetric('owned', 'message_id', 'score');
    $ids = [ChannelId::from($channel->getKey())];
    $aggregate = app(MessageStreamAggregates::class);
    expect($aggregate->sumOwnedMetric($source, $space, $ids, $metric))->toBe([$channel->getKey() => 3]);
    expect($aggregate->sumOwnedMetric($connection->table($table), $space, $ids, new OwnedMessageMetric($table, 'message_id', 'score')))
        ->toBe([$channel->getKey() => 3]);
    $connection->transaction(function () use ($connection, $source, $space, $ids, $metric, $aggregate, $channel, $table, $sentId): void {
        expect($aggregate->sumOwnedMetric($source, $space, $ids, $metric))->toBe([$channel->getKey() => 3]);

        if ($connection->getDriverName() === 'sqlite') {
            $connection->table($table)->where('message_id', $sentId)->update(['score' => 7]);
        } else {
            config(['database.connections.p2_metric_concurrent' => config('database.connections.'.$connection->getName())]);
            DB::connection('p2_metric_concurrent')->table($table)->where('message_id', $sentId)->update(['score' => 7]);
            DB::disconnect('p2_metric_concurrent');
        }
        $scope = app(MessageReadLocks::class)->forTransaction($space, $ids);
        expect($aggregate->sumOwnedMetric($source, $space, $ids, $metric, MessageReadConsistency::CurrentLocked, $scope))->toBe([$channel->getKey() => 7]);
    });
    expect([$source->toSql(), $source->getBindings()])->toBe($before)
        ->and(fn () => $aggregate->sumOwnedMetric((clone $source)->limit(1), $space, $ids, $metric))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $aggregate->sumOwnedMetric((clone $source)->selectRaw('score + 1'), $space, $ids, $metric))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $aggregate->sumOwnedMetric((clone $source)->groupLimit(1, 'message_id'), $space, $ids, $metric))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $aggregate->sumOwnedMetric((clone $source)->afterQuery(static fn ($rows) => $rows), $space, $ids, $metric))->toThrow(InvalidArgumentException::class);
});
