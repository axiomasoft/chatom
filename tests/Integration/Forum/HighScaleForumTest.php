<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function hfActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : hfActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return hfActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('rejects oversized search facet and sort parameters and bounds visibility refill rounds', function (): void {
    $authorId = '35f2b827-1f7f-fa7e-5a33-96421f541501';
    $viewerId = '35f2b827-1f7f-fa7e-5a33-96421f541502';
    $created = test()->postJson(route('chatom.forum.topics.store'), [
        'title' => 'High-scale search topic',
        'body' => 'refillseed initial post',
    ], ['X-Chatom-Actor' => $authorId])->assertCreated();
    $channelId = (string) $created->json('data.channel_id');

    // Create 12 matching replies and mark all of them deleted/hidden in the live messages table
    // while keeping search documents, forcing visibility filtering to discard batches.
    for ($i = 0; $i < 12; $i++) {
        Carbon::setTestNow(now()->addSeconds(10));
        $msg = app(Messages::class)->send(SendMessage::text(
            ChannelId::from($channelId),
            ActorRef::of('user', $authorId),
            'refillseed hidden reply '.$i,
            SpaceId::from('forum'),
        ))->message;
        ForumMessage::query()->whereKey($msg->id->value)->update(['deleted_at' => now()]);
    }

    test()->getJson(route('chatom.forum.search', ['category' => str_repeat('a', 129)]), ['X-Chatom-Actor' => $viewerId])
        ->assertUnprocessable();
    test()->getJson(route('chatom.forum.search', ['sort' => str_repeat('s', 33)]), ['X-Chatom-Actor' => $viewerId])
        ->assertUnprocessable();

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        test()->getJson(route('chatom.forum.search', ['q' => 'refillseed', 'limit' => 2]), ['X-Chatom-Actor' => $viewerId])
            ->assertOk();
        $searchDocSelects = collect(DB::getQueryLog())
            ->filter(static fn (array $q): bool => str_contains(strtolower($q['query']), 'forum_search_documents'))
            ->count();
    } finally {
        DB::disableQueryLog();
    }

    // Limit 2 with 12 skipped rows would exceed 5 rounds if unbounded. Bounded at MAX_REFILL_ROUNDS = 5.
    expect($searchDocSelects)->toBeLessThanOrEqual(5);
});

it('skips redundant dirty writes and batches topic lock and deleted settle queries', function (): void {
    $authorId = '35f2b827-1f7f-fa7e-5a33-96421f541503';
    $channelIds = [];

    for ($i = 0; $i < 4; $i++) {
        $created = test()->postJson(route('chatom.forum.topics.store'), [
            'title' => 'Ranking batch topic '.$i,
            'body' => 'Ranking batch body '.$i,
        ], ['X-Chatom-Actor' => $authorId])->assertCreated();
        $channelIds[] = (string) $created->json('data.channel_id');
    }

    $store = app(ForumRankingStoreRepository::class);
    $reads = app(ForumRankingReadRepository::class);
    $scorer = app(RecomputeTopicScoresService::class);
    $locks = app(MessageReadLocks::class);

    // Already marked dirty on topic creation -> markDirtyByChannel executes an UPDATE matching 0 dirty=false rows cleanly.
    $store->markDirtyByChannel($channelIds[0]);

    // Soft-delete two channels so RecomputeTopicScoresService routes them through settleDeletedTopics().
    DB::connection(ForumTopic::query()->getConnection()->getName())
        ->table('chatom_forum_channels')
        ->whereIn('id', [$channelIds[1], $channelIds[2]])
        ->update(['deleted_at' => now()]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $scope = $locks->forMaintenanceTransaction(
            SpaceId::from('forum'),
            array_map(ChannelId::from(...), $channelIds),
        );
        $batch = $reads->lockDirtyChunk($scope);
        $lockQueries = collect(DB::getQueryLog())
            ->map(static fn (array $q): string => strtolower($q['query']));
        expect($batch)->toHaveCount(4);

        $scorer->recompute($batch, $scope);
        $queries = collect(DB::getQueryLog())
            ->map(static fn (array $q): string => strtolower($q['query']));
    } finally {
        DB::disableQueryLog();
    }

    $topicSelects = $lockQueries->filter(static fn (string $sql): bool => str_starts_with(trim($sql), 'select') && str_contains($sql, 'chatom_forum_topics'))->count();
    $dirtySettles = $queries->filter(static fn (string $sql): bool => str_contains($sql, 'update') && str_contains($sql, 'chatom_forum_topics') && str_contains($sql, 'needs_rerank'))->count();
    // Single batched SELECT for lockDirtyChunk (1) + 1 batched UPDATE for deleted settle + 2 live score updates.
    expect($topicSelects)->toBe(1)
        ->and($dirtySettles)->toBeLessThanOrEqual(3);
    expect(ForumTopic::query()->where('needs_rerank', true)->count())->toBe(0);
});

it('skips backward unread recomputation queries on forward forum mark-read', function (): void {
    $authorId = '35f2b827-1f7f-fa7e-5a33-96421f541504';
    $readerId = '35f2b827-1f7f-fa7e-5a33-96421f541505';
    $created = test()->postJson(route('chatom.forum.topics.store'), [
        'title' => 'Forward read topic',
        'body' => 'post 1',
    ], ['X-Chatom-Actor' => $authorId])->assertCreated();
    $channelId = ChannelId::from((string) $created->json('data.channel_id'));
    $actor = ActorRef::of('user', $readerId);
    $space = SpaceId::from('forum');

    Carbon::setTestNow(now()->addSeconds(10));
    $m2 = app(Messages::class)->send(SendMessage::text($channelId, ActorRef::of('user', $authorId), 'post 2', $space))->message;
    Carbon::setTestNow(now()->addSeconds(10));
    $m3 = app(Messages::class)->send(SendMessage::text($channelId, ActorRef::of('user', $authorId), 'post 3', $space))->message;

    $readState = app(ReadState::class);
    // Initial read up to message 2.
    $readState->markRead(new MarkRead($channelId, $actor, $m2->id, $space));

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        // Forward read to message 3 must not run before/after unread COUNT queries.
        $readState->markRead(new MarkRead($channelId, $actor, $m3->id, $space));
        $queries = collect(DB::getQueryLog())
            ->map(static fn (array $q): string => strtolower($q['query']));
    } finally {
        DB::disableQueryLog();
    }

    $unreadCountQueries = $queries->filter(static fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'chatom_forum_messages'))->count();
    expect($unreadCountQueries)->toBe(0);
});
