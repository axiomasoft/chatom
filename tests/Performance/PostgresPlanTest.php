<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Testkit\Internal\Services\QueryProbe;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->dataset = new PerformanceDataset;
    $this->dataset->seed();
});

it('records a PostgreSQL plan for each critical QRY-* owner', function (): void {
    $owners = [];

    $channelList = QueryProbe::capture(fn () => app(ChannelRepository::class)->paginateForUser(
        userId: ActorRef::of('user', PerformanceDataset::ACTOR),
        limit: PerformanceDataset::PAGE,
    ));
    $history = QueryProbe::capture(fn () => app(MessageRepository::class)->getHistory(
        channelId: (string) $this->dataset->hotChannel->getKey(),
        limit: PerformanceDataset::PAGE,
    ));
    $unread = QueryProbe::capture(fn () => app(ChannelRepository::class)->totalUnreadForUser(
        userId: ActorRef::of('user', PerformanceDataset::ACTOR),
    ));
    $members = QueryProbe::capture(fn () => app(ChannelRepository::class)->paginateMembers(
        channelId: (string) $this->dataset->rosterChannel->getKey(),
        limit: PerformanceDataset::PAGE,
    ));

    foreach ([
        'QRY-CHANNEL-LIST' => $channelList,
        'QRY-HISTORY-FIRST' => $history,
        'QRY-UNREAD' => $unread,
        'QRY-MEMBERSHIP' => $members,
    ] as $id => $trace) {
        $select = $trace->selects()[0] ?? null;
        expect($select)->not->toBeNull();
        $plan = QueryProbe::explainSelect($select['sql'], $select['bindings']);
        expect($plan)->toBeArray();
        $types = QueryProbe::nodeTypes($plan);
        expect($types)->not->toBeEmpty();
        $owners[$id] = $types;
        expect(collect($types)->contains(
            fn (string $type): bool => str_contains($type, 'Index'),
        ))->toBeTrue();
    }

    expect($owners)->toHaveKeys(['QRY-CHANNEL-LIST', 'QRY-HISTORY-FIRST', 'QRY-UNREAD', 'QRY-MEMBERSHIP']);
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);
