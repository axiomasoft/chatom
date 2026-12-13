<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

it('counts the stream with zeros and uses bounded locked row chunks instead of aggregate locks', function (): void {
    $channel = PortRows::channel();
    $empty = PortRows::channel();
    $message = PortRows::message($channel);
    $template = $message->getAttributes();
    $table = $message->getTable();
    $rows = [];
    for ($n = 0; $n < 1001; $n++) {
        $rows[] = [...$template, 'id' => (string) Str::uuid(), 'position' => $n + 2];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table($table)->insert($chunk);
    }
    PortRows::message($channel, 'hidden');
    PortRows::message($channel)->delete();
    $channels = [ChannelId::from($channel->getKey()), ChannelId::from($empty->getKey())];
    $space = SpaceId::from('default');
    $aggregates = app(MessageStreamAggregates::class);
    expect($aggregates->counts($space, $channels))->toBe([$channel->getKey() => 1002, $empty->getKey() => 0])
        ->and(fn () => $aggregates->counts($space, $channels, MessageReadConsistency::CurrentLocked))->toThrow(LogicException::class);
    DB::transaction(function () use ($space, $channels, $aggregates, $channel): void {
        $locks = app(MessageReadLocks::class)->forTransaction($space, $channels);
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect($aggregates->counts($space, $channels, MessageReadConsistency::CurrentLocked, $locks)[$channel->getKey()])->toBe(1002);
        $queries = DB::getQueryLog();
        expect($queries)->toHaveCount(3);
        foreach ($queries as $query) {
            expect(strtolower($query['query']))->not->toContain('group by')->not->toContain('count(*)')
                ->toContain('limit 500');
        }
    });
});

it('groups repeated stream references without crossing channel boundaries or changing caller order', function (): void {
    $left = PortRows::channel();
    $right = PortRows::channel();
    $a = ChannelId::from($left->getKey());
    $b = ChannelId::from($right->getKey());
    $first = new MessageReferenceId($a, MessageId::from(PortRows::message($left)->getKey()));
    $second = new MessageReferenceId($b, MessageId::from(PortRows::message($right)->getKey()));
    $foreign = new MessageReferenceId($b, MessageId::from(PortRows::message($left)->getKey()));
    $hidden = new MessageReferenceId($a, MessageId::from(PortRows::message($left, 'hidden')->getKey()));
    $refs = [$second, $foreign, $hidden, $first, $second];
    $space = SpaceId::from('default');
    $stream = app(MessageStreamAggregates::class);
    $expected = [$second->message, $first->message];

    expect($stream->visibleIds($space, $refs))->toBe($expected);
    DB::transaction(function () use ($stream, $space, $refs, $expected, $a, $b): void {
        $scope = app(MessageReadLocks::class)->forTransaction($space, [$a, $b]);
        expect($stream->visibleIds($space, $refs, MessageReadConsistency::CurrentLocked, $scope))->toBe($expected);
    });
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $stream->visibleIds($space, [$first]);
        $stream->visibleIds($space, array_fill(0, 500, $first));
        $queries = DB::getQueryLog();
        expect($queries)->toHaveCount(2)
            ->and($queries[1]['bindings'])->toBe($queries[0]['bindings']);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('does not revive a rolled-back frame at the same depth and invalidates outer commit and forged scopes', function (): void {
    $channel = PortRows::channel();
    $space = SpaceId::from('default');
    $ids = [ChannelId::from($channel->getKey())];
    $locks = app(MessageReadLocks::class);
    DB::beginTransaction();
    $outer = $locks->forTransaction($space, $ids);
    DB::beginTransaction();
    $inner = $locks->forTransaction($space, $ids);
    DB::rollBack();
    DB::beginTransaction();
    expect(fn () => $locks->assertValid($inner, $space, $ids))->toThrow(LogicException::class, 'Stale');
    $locks->assertValid($outer, $space, $ids);
    DB::rollBack();
    DB::commit();
    DB::beginTransaction();
    expect(fn () => $locks->assertValid($outer, $space, $ids))->toThrow(LogicException::class)
        ->and(fn () => $locks->assertValid((new ReflectionClass(MessageReadLockScope::class))->newInstanceWithoutConstructor(), $space, $ids))->toThrow(LogicException::class);
    DB::rollBack();
});

it('captures canonical channel snapshots without further SQL and rejects serialization and missing coverage', function (): void {
    $a = PortRows::channel();
    $b = PortRows::channel();
    $space = SpaceId::from('default');
    $ids = [ChannelId::from($b->getKey()), ChannelId::from($a->getKey()), ChannelId::from($b->getKey())];
    $locks = app(MessageReadLocks::class);
    expect(fn () => $locks->forTransaction($space, $ids))->toThrow(LogicException::class);
    DB::transaction(function () use ($space, $ids, $locks): void {
        $scope = $locks->forTransaction($space, $ids);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $snapshots = $locks->channelSnapshots($scope);
        $expected = array_values(array_unique(array_map(fn ($id) => $id->value, $ids)));
        sort($expected, SORT_STRING);
        expect(array_map(fn ($snapshot) => $snapshot->id->value, $snapshots))->toBe($expected)
            ->and(DB::getQueryLog())->toBe([])
            ->and(fn () => serialize($scope))->toThrow(LogicException::class)
            ->and(fn () => $locks->assertValid($scope, $space, [ChannelId::from('uncovered')]))->toThrow(LogicException::class)
            ->and(fn () => $locks->assertValid($scope, SpaceId::from('forum'), [$ids[0]]))->toThrow(LogicException::class);
    });
});

it('rejects a scope after the native transaction ends even if the framework counter has not caught up', function (): void {
    $channel = PortRows::channel();
    $space = SpaceId::from('default');
    $ids = [ChannelId::from($channel->getKey())];
    $locks = app(MessageReadLocks::class);
    DB::beginTransaction();
    $scope = $locks->forTransaction($space, $ids);
    DB::connection()->getPdo()->commit();
    expect(fn () => $locks->assertValid($scope, $space, $ids))->toThrow(LogicException::class, 'Stale');
    DB::rollBack();
});

it('observes a committed post after an old server snapshot before acquiring the channel scope', function (): void {
    $channel = PortRows::channel();
    $message = PortRows::message($channel);
    $space = SpaceId::from('default');
    $ids = [ChannelId::from($channel->getKey())];
    $aggregates = app(MessageStreamAggregates::class);
    DB::beginTransaction();
    expect($aggregates->counts($space, $ids)[$channel->getKey()])->toBe(1);

    if (DB::getDriverName() === 'sqlite') {
        PortRows::message($channel, position: 2);
    } else {
        config(['database.connections.p2_concurrent' => config('database.connections.'.DB::getDefaultConnection())]);
        $other = DB::connection('p2_concurrent');
        $other->table($message->getTable())->insert([...$message->getAttributes(), 'id' => (string) Str::uuid(), 'position' => 2]);
        DB::disconnect('p2_concurrent');
    }
    $scope = app(MessageReadLocks::class)->forTransaction($space, $ids);
    expect($aggregates->counts($space, $ids, MessageReadConsistency::CurrentLocked, $scope)[$channel->getKey()])->toBe(2);
    DB::rollBack();
});
