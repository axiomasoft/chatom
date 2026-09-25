<?php

declare(strict_types=1);

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Support\Database\TestDatabaseGuard;
use Chatom\Tests\Support\Performance\QueryProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->dataset = new PerformanceDataset;
    $this->dataset->seed();
});

it('records a PostgreSQL plan for each critical QRY-* owner', function (): void {
    $owners = [];

    $channelList = QueryProbe::capture(fn () => app(ChannelRepository::class)->paginateForUser(
        userId: PerformanceDataset::ACTOR,
        limit: PerformanceDataset::PAGE,
    ));
    $history = QueryProbe::capture(fn () => app(MessageRepository::class)->getHistory(
        channelId: (string) $this->dataset->hotChannel->getKey(),
        limit: PerformanceDataset::PAGE,
    ));
    $unread = QueryProbe::capture(fn () => app(ChannelRepository::class)->totalUnreadForUser(
        userId: PerformanceDataset::ACTOR,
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
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::SQLITE_SKIP_REASON);
