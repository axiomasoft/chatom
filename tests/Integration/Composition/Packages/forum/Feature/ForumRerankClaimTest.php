<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Ranking\Internal\Services\HotScore;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// No RefreshDatabase transaction: both server sessions must see the committed fixtures.
pest()->group('committed-schema');

/** Empty only the guarded, isolated test database, as the other committed forum race tests do. */
function rerankClaimClean(Connection $db): void
{
    TestDatabaseGuard::assertSafeForDestructiveWork($db->getConfig());
    expect($db->transactionLevel())->toBe(0)
        ->and($db->getPdo()->inTransaction())->toBeFalse();

    $schema = $db->getDriverName() === 'mysql' ? $db->getDatabaseName() : null;
    $tables = array_values(array_diff($db->getSchemaBuilder()->getTableListing($schema, schemaQualified: false), ['migrations']));

    if ($tables === []) {
        return;
    }

    if ($db->getDriverName() === 'pgsql') {
        $db->statement('TRUNCATE TABLE '.implode(', ', array_map(static fn (string $table): string => '"'.$table.'"', $tables)).' CASCADE');

        return;
    }

    $db->getSchemaBuilder()->withoutForeignKeyConstraints(static function () use ($db, $tables): void {
        foreach ($tables as $table) {
            $db->table($table)->delete();
        }
    });
}

it('claims disjoint rerank chunks on two sessions and processes held topics only after release', function (): void {
    $host = (new ForumTopic)->getConnection();

    if ($host->getDriverName() === 'sqlite') {
        $this->markTestSkipped('SKIP LOCKED requires two independent PostgreSQL or MySQL sessions; SQLite has a single writer.');
    }

    expect($host->getDriverName())->toBeIn(['pgsql', 'mysql']);
    $originalForumConnection = config('chatom-forum.connection');
    $originalCompetitorConfig = config('database.connections.forum_rerank_competitor');
    $competitor = null;

    try {
        rerankClaimClean($host);
        Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00', 'UTC'));
        $createdAt = now();
        $scoredAt = $createdAt->copy()->addMinute();
        $authorId = '88888888-8888-4888-8888-888888888888';

        foreach (range(1, 4) as $index) {
            $channel = ForumChannel::query()->create([
                'type' => 'forum_topic',
                'created_by_type' => 'user', 'created_by_id' => $authorId,
                'last_message_at' => $createdAt,
            ]);
            $message = ForumMessage::query()->create([
                'channel_id' => $channel->getKey(),
                'sender_type' => 'user', 'sender_id' => $authorId,
                'type' => 'regular', 'status' => 'sent', 'body' => 'claim fixture',
            ]);
            ForumTopic::query()->create([
                'channel_id' => $channel->getKey(),
                'slug' => 'rerank-claim-'.$index,
                'first_message_id' => $message->getKey(),
                'forum_mode' => 'flat',
                'hot_score' => -10.0, 'top_score' => -20.0,
                'hot_rank_key' => ForumRankKey::fromFloat(-10.0),
                'top_rank_key' => ForumRankKey::fromFloat(-20.0),
                'needs_rerank' => true, 'score_updated_at' => null,
            ]);
        }

        Carbon::setTestNow($scoredAt);
        $eligibleIds = ForumTopic::query()->orderBy('channel_id')->pluck('channel_id')->all();
        $topicsTable = (new ForumTopic)->getTable();
        $competitorConfig = $host->getConfig();
        unset($competitorConfig['name']);
        config()->set('database.connections.forum_rerank_competitor', $competitorConfig);
        $competitor = DB::connection('forum_rerank_competitor');
        $identitySql = $host->getDriverName() === 'pgsql'
            ? 'SELECT current_database() AS database_name, pg_backend_pid() AS session_id'
            : 'SELECT database() AS database_name, connection_id() AS session_id';
        $hostIdentity = $host->selectOne($identitySql) ?? throw new LogicException('The host session has no database identity.');
        $competitorIdentity = $competitor->selectOne($identitySql) ?? throw new LogicException('The competitor session has no database identity.');

        expect($competitor->getPdo())->not->toBe($host->getPdo())
            ->and($competitor->getName())->toBe('forum_rerank_competitor')
            ->and($competitor->transactionLevel())->toBe(0)
            ->and($competitor->getPdo()->inTransaction())->toBeFalse()
            ->and($hostIdentity->database_name)->toBe($host->getDatabaseName())
            ->and($competitorIdentity->database_name)->toBe($hostIdentity->database_name)
            ->and((int) $competitorIdentity->session_id)->not->toBe((int) $hostIdentity->session_id)
            ->and($competitor->table($topicsTable)->count())->toBe(4);

        $competitor->getDriverName() === 'pgsql'
            ? $competitor->statement("SET lock_timeout TO '1000ms'")
            : $competitor->statement('SET SESSION innodb_lock_wait_timeout = 1');

        $host->beginTransaction();
        $first = app(ForumRankingReadRepository::class)->lockDirtyChunk(limit: 2);
        $firstIds = $first->modelKeys();
        expect($firstIds)->toBe(array_slice($eligibleIds, 0, 2));

        // Resolve the real repository and score writer on the other session, keeping the host's claim open.
        ChatomConfig::set('chatom-forum.connection', 'forum_rerank_competitor');
        expect((new ForumTopic)->getConnection())->toBe($competitor);
        $reads = app(ForumRankingReadRepository::class);
        $recompute = app(RecomputeTopicScoresService::class);

        $competitor->transaction(function () use ($reads, $recompute, $firstIds, $eligibleIds, $scoredAt): void {
            $second = $reads->lockDirtyChunk(limit: 2);
            $secondIds = $second->modelKeys();

            // A blocking FOR UPDATE times out while the host holds its rows; an unlocked read overlaps this claim.
            expect($secondIds)->toBe(array_slice($eligibleIds, 2, 2))
                ->and(array_values(array_intersect($firstIds, $secondIds)))->toBe([])
                ->and($recompute->recompute(topics: $second, scoredAt: $scoredAt))->toBe(2);
        });

        expect($host->transactionLevel())->toBe(1)
            ->and($host->getPdo()->inTransaction())->toBeTrue();
        $whileHeld = $competitor->transaction(static fn (): Collection => $reads->lockDirtyChunk(limit: 2));
        expect($whileHeld)->toBeEmpty()
            ->and(ForumTopic::query()->whereNotIn('channel_id', $firstIds)->where('needs_rerank', false)->where('score_updated_at', $scoredAt)->count())->toBe(2);

        foreach (ForumTopic::query()->whereIn('channel_id', $firstIds)->get() as $held) {
            expect($held->needs_rerank)->toBeTrue()
                ->and($held->score_updated_at)->toBeNull()
                ->and($held->hot_score)->toBe(-10.0)
                ->and($held->top_score)->toBe(-20.0)
                ->and($held->hot_rank_key)->toBe(ForumRankKey::fromFloat(-10.0))
                ->and($held->top_rank_key)->toBe(ForumRankKey::fromFloat(-20.0));
        }

        // Releasing a claim without processing must leave its topics available for the next worker.
        $host->rollBack();
        $competitor->transaction(function () use ($reads, $recompute, $firstIds, $scoredAt): void {
            $released = $reads->lockDirtyChunk(limit: 2);
            expect($released->modelKeys())->toBe($firstIds)
                ->and($recompute->recompute(topics: $released, scoredAt: $scoredAt))->toBe(2);
        });

        $expectedHot = (new HotScore)->hot(quality: 0.0, createdAt: $createdAt);
        $scored = ForumTopic::query()->orderBy('channel_id')->get();
        expect($scored->modelKeys())->toBe($eligibleIds);

        foreach ($scored as $topic) {
            expect($topic->needs_rerank)->toBeFalse()
                ->and($topic->score_updated_at->equalTo($scoredAt))->toBeTrue()
                ->and($topic->hot_score)->toEqualWithDelta($expectedHot, 1e-6)
                ->and($topic->top_score)->toBe(0.0)
                ->and($topic->hot_rank_key)->toBe(ForumRankKey::fromFloat($expectedHot))
                ->and($topic->top_rank_key)->toBe(ForumRankKey::fromFloat(0.0));
        }

        $competitor->transaction(function () use ($reads, $recompute, $scoredAt): void {
            $empty = $reads->lockDirtyChunk(limit: 2);
            expect($empty)->toBeEmpty()
                ->and($recompute->recompute(topics: $empty, scoredAt: $scoredAt->copy()->addMinute()))->toBe(0);
        });

        expect(ForumTopic::query()->orderBy('channel_id')->get()->toArray())->toBe($scored->toArray());
    } finally {
        try {
            if ($competitor !== null && $competitor->transactionLevel() > 0) {
                $competitor->rollBack(toLevel: 0);
            }
        } finally {
            try {
                if ($host->transactionLevel() > 0) {
                    $host->rollBack(toLevel: 0);
                }
            } finally {
                try {
                    ChatomConfig::set('chatom-forum.connection', $originalForumConnection);
                    rerankClaimClean($host);
                } finally {
                    try {
                        DB::purge('forum_rerank_competitor');
                    } finally {
                        config()->set('database.connections.forum_rerank_competitor', $originalCompetitorConfig);
                        Carbon::setTestNow();
                    }
                }
            }
        }
    }
});
