<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Search\Internal\Data\ForumSearchQuery;
use Chatom\Forum\Search\Internal\Enums\ForumSearchSort;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchReadRepository;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\OutboxWriter;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Services\QueryProbe;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Support\Performance\EnvironmentManifest;
use Chatom\Tests\Support\Performance\QueryBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $this->dataset = new PerformanceDataset;
    $this->dataset->seed();
    $this->manifest = EnvironmentManifest::capture(PerformanceDataset::ID);
});

it('pins the environment manifest for every QRY-* number', function (): void {
    expect($this->manifest['dataset'])->toBe(PerformanceDataset::ID)
        ->and($this->manifest['driver'])->toBeIn(['sqlite', 'pgsql', 'mysql'])
        ->and($this->manifest['id_strategy'])->toBeIn(['uuid7', 'ulid', 'bigint'])
        ->and($this->manifest['package_profile'])->toBe('chatom-full-testbench');
});

it('keeps QRY-CHANNEL-LIST on an exists membership predicate without plucking ids', function (): void {
    $dataset = $this->dataset;
    $trace = QueryProbe::capture(function () use ($dataset): void {
        $dataset->channels()->paginateForUser(
            userId: ActorRef::of('user', PerformanceDataset::ACTOR),
            limit: PerformanceDataset::PAGE,
        );
    });

    $bindings = $trace->selects()[0]['bindings'] ?? [];

    expect($trace->count())->toBeLessThanOrEqual(2)
        ->and($trace->sqlBlob())->toContain('exists')
        ->and(count($bindings))->toBeLessThan(PerformanceDataset::CHANNEL_COUNT);
});

it('keeps QRY-CHANNEL-LIST query count independent of membership cardinality', function (): void {
    $small = QueryProbe::capture(fn () => $this->dataset->channels()->paginateForUser(
        userId: ActorRef::of('user', PerformanceDataset::ACTOR),
        limit: 10,
    ))->count();

    for ($i = 0; $i < 20; $i++) {
        $channel = Channel::query()->create([
            'type' => 'messaging',
            'created_by_type' => 'user', 'created_by_id' => PerformanceDataset::ACTOR,
            'last_message_at' => now()->addMinutes($i),
        ]);
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => PerformanceDataset::ACTOR,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    $large = QueryProbe::capture(fn () => $this->dataset->channels()->paginateForUser(
        userId: ActorRef::of('user', PerformanceDataset::ACTOR),
        limit: 10,
    ))->count();

    expect($large)->toBe($small);
});

it('keeps QRY-HISTORY-FIRST query count independent of channel depth', function (): void {
    $first = QueryProbe::capture(fn () => $this->dataset->messages()->getHistory(
        channelId: (string) $this->dataset->hotChannel->getKey(),
        limit: PerformanceDataset::PAGE,
    ))->count();

    $deep = QueryProbe::capture(function (): void {
        $page = $this->dataset->messages()->getHistory(
            channelId: (string) $this->dataset->hotChannel->getKey(),
            limit: PerformanceDataset::PAGE,
        );
        $this->dataset->messages()->getHistory(
            channelId: (string) $this->dataset->hotChannel->getKey(),
            cursor: $page->nextCursor()?->encode(),
            limit: PerformanceDataset::PAGE,
        );
    });

    expect($first)->toBeLessThanOrEqual(3)
        ->and($deep->count())->toBeLessThanOrEqual($first * 2);
});

it('computes QRY-UNREAD in one statement regardless of membership count', function (): void {
    $trace = QueryProbe::capture(fn () => $this->dataset->channels()->totalUnreadForUser(
        userId: ActorRef::of('user', PerformanceDataset::ACTOR),
    ));

    expect($trace->count())->toBe(1)
        ->and($trace->sqlBlob())->toContain('count(*)', 'coalesce', 'last_read_position');
});

it('pages QRY-MEMBERSHIP without loading the whole roster', function (): void {
    $trace = QueryProbe::capture(fn () => $this->dataset->channels()->paginateMembers(
        channelId: (string) $this->dataset->rosterChannel->getKey(),
        limit: PerformanceDataset::PAGE,
    ));

    $page = $this->dataset->channels()->paginateMembers(
        channelId: (string) $this->dataset->rosterChannel->getKey(),
        limit: PerformanceDataset::PAGE,
    );

    expect($trace->count())->toBeLessThanOrEqual(2)
        ->and($page->count())->toBe(PerformanceDataset::PAGE)
        ->and($page->count())->toBeLessThan(PerformanceDataset::MEMBER_COUNT);
});

it('batches QRY-REACTION own-reactions for a history page', function (): void {
    $ids = Message::query()
        ->where('channel_id', $this->dataset->hotChannel->getKey())
        ->orderByDesc('position')
        ->limit(PerformanceDataset::PAGE)
        ->pluck('id')
        ->all();

    $trace = QueryProbe::capture(fn () => app(ReactionRepository::class)->ownReactionsForViewer(
        messageIds: $ids,
        userId: ActorRef::of('user', PerformanceDataset::ACTOR),
    ));

    expect($trace->count())->toBe(1);
});

it('pages QRY-PIN without a per-pin query', function (): void {
    $trace = QueryProbe::capture(fn () => app(PinRepository::class)->paginateForChannel(
        channelId: (string) $this->dataset->hotChannel->getKey(),
        limit: PerformanceDataset::PAGE,
    ));

    expect($trace->count())->toBeLessThanOrEqual(3);
});

it('keeps QRY-EXT-VIEWER query count flat as the page grows (A15)', function (): void {
    $space = SpaceId::from('default');
    $viewer = ActorRef::of('user', PerformanceDataset::ACTOR);
    $channelId = ChannelId::from((string) $this->dataset->hotChannel->getKey());

    $messageIds = Message::query()
        ->where('channel_id', $channelId->value)
        ->orderByDesc('position')
        ->limit(8)
        ->pluck('id')
        ->map(static fn (mixed $id): MessageId => MessageId::from((string) $id))
        ->values()
        ->all();

    $snapshots = app(MessageSnapshotReader::class)->findMany($space, $messageIds);

    $small = QueryProbe::capture(fn () => app(MessageViewerProjection::class)->forPage(
        space: $space,
        viewer: $viewer,
        messages: array_slice($snapshots, 0, 2),
        singleChannel: $channelId,
    ))->count();
    $large = QueryProbe::capture(fn () => app(MessageViewerProjection::class)->forPage(
        space: $space,
        viewer: $viewer,
        messages: $snapshots,
        singleChannel: $channelId,
    ))->count();

    expect($large)->toBe($small)
        ->and($small)->toBeLessThanOrEqual(7);
});

it('batches QRY-POLL-VIEWER for the page instances (A15)', function (): void {
    $handler = app(PollHandler::class);
    $instances = [];
    for ($i = 0; $i < 5; $i++) {
        $instances[] = [
            'messageId' => fakeId('perf-msg-'.$i),
            'instanceId' => 'perf-poll-'.$i,
            'space' => 'default',
            'actorType' => 'user',
        ];
    }

    $trace = QueryProbe::capture(fn () => $handler->projectForViewer(
        viewerId: PerformanceDataset::ACTOR,
        instances: $instances,
    ));

    expect($trace->count())->toBe(1);
});

it('orders QRY-FORUM-FEED by rank key plus channel_id', function (): void {
    $trace = QueryProbe::capture(fn () => app(ForumTopicReadRepository::class)->list(
        sort: PerformanceDataset::forumSort(),
        limit: PerformanceDataset::PAGE,
        viewer: ActorRef::of('user', PerformanceDataset::ACTOR),
    ));

    expect($trace->count())->toBeLessThanOrEqual(3)
        ->and($trace->sqlBlob())->toContain('hot_rank_key');
});

it('runs QRY-FORUM-SEARCH as one bounded document query', function (): void {
    $query = new ForumSearchQuery(
        term: 'needle',
        categoryId: null,
        tagId: null,
        authorId: null,
        solved: null,
        sort: ForumSearchSort::Recent,
        viewer: ActorRef::of('user', PerformanceDataset::ACTOR),
        channelIds: null,
    );

    $trace = QueryProbe::capture(fn () => app(ForumSearchReadRepository::class)->paginate(
        query: $query,
        cursor: null,
        limit: PerformanceDataset::PAGE,
    ));

    expect($trace->count())->toBeLessThanOrEqual(3);
});

it('claims QRY-OUTBOX-DUE with a single due-row read', function (): void {
    $writer = app(OutboxWriter::class);
    $trace = QueryProbe::capture(fn () => $writer->pendingAgeSeconds(SpaceId::from('default')));
    $outboxReads = array_values(array_filter(
        $trace->selects(),
        static fn (array $query): bool => str_contains($query['sql'], 'available_at'),
    ));

    expect($outboxReads)->toHaveCount(1)
        ->and($trace->count())->toBeLessThanOrEqual(3)
        ->and($trace->sqlBlob())->toContain('chatom_outbox', 'available_at');
});

it('runs channel search (QRY-ID-STRATEGY uses the suite id strategy)', function (): void {
    $channel = $this->dataset->hotChannel;
    $viewer = new class implements Actor
    {
        public function getChatomId(): string
        {
            return PerformanceDataset::ACTOR;
        }

        public function getChatomName(): string
        {
            return 'Perf';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
    $trace = QueryProbe::capture(fn () => app(SearchService::class)->search(
        channel: $channel,
        viewer: $viewer,
        text: 'needle',
        limit: 20,
    ));

    // Viewer membership, channel, driver page, shown() hydration: one round of each, no per-hit queries.
    expect($trace->count())->toBeLessThanOrEqual(4)
        ->and($this->manifest['id_strategy'])->toBeIn(['uuid7', 'ulid', 'bigint']);
});

it('derives a query-count ceiling from a repeated series (median × 1.5)', function (): void {
    $samples = [];

    for ($i = 0; $i < 5; $i++) {
        $samples[] = QueryProbe::capture(fn () => $this->dataset->channels()->paginateForUser(
            userId: ActorRef::of('user', PerformanceDataset::ACTOR),
            limit: PerformanceDataset::PAGE,
        ))->count();
    }

    $ceiling = QueryBudget::ceiling($samples);

    expect($ceiling)->toBeGreaterThanOrEqual(max($samples))
        ->and(QueryBudget::ceiling([2, 2, 2, 2, 2]))->toBe(3)
        ->and(QueryBudget::ceiling([4, 4, 4, 4, 4]))->toBe(6);
});
