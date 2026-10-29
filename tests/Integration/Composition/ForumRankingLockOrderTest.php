<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Repair\ForumRankRebuilder;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Ranking\Internal\Services\HotScore;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Tests\Support\PortInputs;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

beforeEach(fn () => ForumPortFixture::configure());

it('persists dirty marks before commit while deferring expensive send reranking to recovery', function (): void {
    $topic = ForumPortFixture::topic('Durable ranking marker');
    $topic->refresh()->forceFill(['needs_rerank' => false, 'hot_score' => 42, 'top_score' => 43])->save();
    $connection = $topic->getConnection();
    $connection->beginTransaction();
    $post = ForumPortFixture::post($topic, 'uncommitted reply');
    $inTransaction = ['needs_rerank' => $topic->fresh()->needs_rerank, 'hot_score' => number_format((float) $topic->fresh()->hot_score, 6, '.', '')];
    expect($topic->fresh()->needs_rerank)->toBeTrue()->and((float) $topic->fresh()->hot_score)->toBe(42.0);
    $connection->rollBack();
    $afterRollback = ['needs_rerank' => $topic->fresh()->needs_rerank, 'reply_exists' => ForumMessage::query()->whereKey($post->getKey())->exists()];
    expect($topic->fresh()->needs_rerank)->toBeFalse()->and(ForumMessage::query()->whereKey($post->getKey())->exists())->toBeFalse();
    $post = ForumPortFixture::post($topic, 'committed reply');
    $afterCommit = ['needs_rerank' => $topic->fresh()->needs_rerank, 'hot_score' => number_format((float) $topic->fresh()->hot_score, 6, '.', '')];
    expect($topic->fresh()->needs_rerank)->toBeTrue()->and((float) $topic->fresh()->hot_score)->toBe(42.0);
    $exit = Artisan::call('chatom:forum:rerank');
    $afterRecovery = ['exit_code' => $exit, 'needs_rerank' => $topic->fresh()->needs_rerank];
    expect($exit)->toBe(0)->and($topic->fresh()->needs_rerank)->toBeFalse();
    ConformanceProofControl::verify('tests/Integration/Composition/ForumRankingLockOrderTest.php::persists dirty marks before commit while deferring expensive send reranking to recovery', 'forum-ranking-dirty-marks/v1', [
        'in_transaction' => $inTransaction, 'after_rollback' => $afterRollback, 'after_commit' => $afterCommit, 'after_recovery' => $afterRecovery,
        'outcome' => $afterCommit['needs_rerank'] && ! $afterRecovery['needs_rerank'] ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('keeps the committed dirty marker recoverable when the rerank score write fails', function (): void {
    $proofObservations = [];
    $topic = ForumPortFixture::topic('Failed asynchronous rerank');
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'hot_score')) {
            $fail = false;

            throw new RuntimeException('failed asynchronous score write');
        }
    });
    expect(ConformanceProofControl::observeException(fn () => Artisan::call('chatom:forum:rerank'), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class, 'failed asynchronous score write')
        ->and($topic->fresh()->needs_rerank)->toBeTrue();
    expect(Artisan::call('chatom:forum:rerank'))->toBe(0)->and($topic->fresh()->needs_rerank)->toBeFalse();
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/ForumRankingLockOrderTest.php::keeps the committed dirty marker recoverable when the rerank score write fails', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

/** @return array{Process, InputStream, string} */
function forumRankWorker(string $action, ForumTopic $topic, ForumMessage $message, ?string $pause = null, bool $oldSnapshot = false): array
{
    $directory = getcwd().'/var/quality/P2.3';

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    $path = tempnam($directory, 'rank-worker-');
    file_put_contents($path, json_encode([
        'connection' => (new ForumTopic)->getConnection()->getConfig(),
        'tables' => ['channel' => (new ForumChannel)->getTable(), 'topic' => (new ForumTopic)->getTable(),
            'score' => (new ForumMessageVoteStat)->getTable(), 'message' => (new ForumMessage)->getTable()],
        'channel' => (string) $topic->channel_id, 'message' => (string) $message->getKey(),
        'action' => $action, 'pause' => $pause, 'old_snapshot' => $oldSnapshot,
    ], JSON_THROW_ON_ERROR));
    $input = new InputStream;
    $process = new Process([PHP_BINARY, 'tests/Support/Composition/bin/forum-ranking-actor.php', $path], getcwd());
    $process->setInput($input)->setTimeout(30)->start();

    return [$process, $input, $path];
}

function forumRankWait(Process $process, string $event): void
{
    expect($process->waitUntil(static fn () => str_contains($process->getOutput(), $event)))
        ->toBeTrue($process->getErrorOutput().$process->getOutput());
}

/** @return list<array<string, mixed>> */
function forumRankEvents(Process $process): array
{
    return array_values(array_filter(array_map(static fn (string $line) => json_decode($line, true), explode("\n", $process->getOutput())), 'is_array'));
}

function forumRankFinish(array $worker, string $evidence): void
{
    [$process, $input, $path] = $worker;
    $input->close();

    try {
        $code = $process->wait();
        file_put_contents(getcwd().'/var/quality/P2.3/'.DB::connection()->getDriverName().'-'.$evidence.'.jsonl', $process->getOutput().$process->getErrorOutput());
        expect($code)->toBe(0, $process->getErrorOutput().$process->getOutput());
        $locks = array_column(forumRankEvents($process), 'locked');
        expect($locks[0] ?? null)->toBe('channel');

        if (($topic = array_search('topic', $locks, true)) !== false) {
            expect($topic)->toBeGreaterThan(0);
        }
    } finally {
        if ($process->isRunning()) {
            $process->stop();
        }
        unlink($path);
    }
}

it('serializes the production reranker before competing send vote hide and restore without a reversed wait cycle', function (string $action): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Real two-session row-lock contention requires PostgreSQL or MySQL.');
    }
    $topic = ForumPortFixture::topic();
    $reply = ForumPortFixture::post($topic, 'competing reply');

    if ($action === 'restore') {
        $actor = new TestActor(ForumPortFixture::OWNER);
        app(ForumOperations::class)->run(ForumPlugin::HIDE_POST, $actor, new HidePostCommand(PortInputs::message($reply), PortInputs::channel(ForumChannel::query()->findOrFail($topic->channel_id)), $actor, (int) $reply->revision));
    }
    $topic->forceFill(['needs_rerank' => true])->save();
    $rerank = forumRankWorker('rerank', $topic, $reply, 'channel');
    $domain = null;

    try {
        forumRankWait($rerank[0], '"locked":"channel"');
        // While paused after the channel lock, the production reranker has no subordinate lock.
        expect(array_column(forumRankEvents($rerank[0]), 'locked'))->toBe(['channel']);
        $domain = forumRankWorker($action, $topic, $reply);
        forumRankWait($domain[0], '"want":"channel"');
        expect(array_column(forumRankEvents($domain[0]), 'locked'))->toBe([]);
        $rerank[1]->write("continue\n");
        forumRankFinish($rerank, 'rerank-before-'.$action);
        forumRankFinish($domain, 'domain-'.$action);
        $fresh = $topic->fresh();

        if (in_array($action, ['send', 'vote'], true)) {
            expect($fresh->needs_rerank)->toBeTrue();
            expect(Artisan::call('chatom:forum:rerank'))->toBe(0);
        }
        $signal = app(ForumRankingReadRepository::class)->signalsFor([(string) $topic->channel_id])[(string) $topic->channel_id];
        expect((float) $topic->fresh()->top_score)->toEqualWithDelta((new HotScore)->quality($signal->voteScore, $signal->replyCount, false), 0.000001);
        ConformanceProofControl::verify('tests/Integration/Composition/ForumRankingLockOrderTest.php::serializes the production reranker before competing send vote hide and restore without a reversed wait cycle', 'forum-concurrent-ranking/v1', ['action' => $action, 'rerank_locks' => array_column(forumRankEvents($rerank[0]), 'locked'), 'domain_locks' => array_column(forumRankEvents($domain[0]), 'locked'), 'score_matches_signal' => abs((float) $topic->fresh()->top_score - (new HotScore)->quality($signal->voteScore, $signal->replyCount, false)) <= 0.000001, 'outcome' => 'accepted', 'diagnostic' => ''], $this->dataName());
    } finally {
        foreach (array_filter([$rerank, $domain]) as [$process, $input, $path]) {
            $input->close();

            if ($process->isRunning()) {
                $process->stop();
            }

            if (is_file($path)) {
                unlink($path);
            }
        }
    }
})->with(['send', 'vote', 'hide', 'restore']);

it('rechecks duplicate candidates under channel locks instead of clearing another rerankers work', function (): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Two rerankers need independent PostgreSQL or MySQL sessions.');
    }
    $topic = ForumPortFixture::topic();
    $reply = ForumPortFixture::post($topic, 'reply');
    $first = forumRankWorker('rerank', $topic, $reply, 'channel');
    $second = null;

    try {
        forumRankWait($first[0], '"locked":"channel"');
        $second = forumRankWorker('rerank', $topic, $reply);
        forumRankWait($second[0], '"want":"channel"');
        expect(array_column(forumRankEvents($second[0]), 'locked'))->toBe([]);
        $first[1]->write("continue\n");
        forumRankFinish($first, 'reranker-first');
        forumRankFinish($second, 'reranker-second');
        expect($second[0]->getOutput())->toContain('Reranked 0 forum topic(s)')
            ->and($topic->fresh()->needs_rerank)->toBeFalse();
    } finally {
        foreach (array_filter([$first, $second]) as [$process, $input, $path]) {
            $input->close();

            if ($process->isRunning()) {
                $process->stop();
            }

            if (is_file($path)) {
                unlink($path);
            }
        }
    }
});

it('includes a committed post or vote after an old outer snapshot before clearing dirty', function (string $action): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Old snapshot/current-lock semantics require PostgreSQL or MySQL.');
    }
    $topic = ForumPortFixture::topic();
    $reply = ForumPortFixture::post($topic, 'reply');
    $rerank = forumRankWorker('rerank', $topic, $reply, oldSnapshot: true);
    $domain = null;

    try {
        forumRankWait($rerank[0], '"snapshot":true');
        $domain = forumRankWorker($action, $topic, $reply);
        forumRankFinish($domain, 'after-snapshot-'.$action);
        $rerank[1]->write("continue\n");
        forumRankFinish($rerank, 'current-after-'.$action);
        $signal = app(ForumRankingReadRepository::class)->signalsFor([(string) $topic->channel_id])[(string) $topic->channel_id];
        expect($signal->voteScore)->toBe($action === 'vote' ? 1 : 0)
            ->and($signal->replyCount)->toBe($action === 'send' ? 2 : 1)
            ->and((float) $topic->fresh()->top_score)->toEqualWithDelta((new HotScore)->quality($signal->voteScore, $signal->replyCount, false), 0.000001)
            ->and($topic->fresh()->needs_rerank)->toBeFalse();
    } finally {
        foreach (array_filter([$rerank, $domain]) as [$process, $input, $path]) {
            $input->close();

            if ($process->isRunning()) {
                $process->stop();
            }

            if (is_file($path)) {
                unlink($path);
            }
        }
    }
})->with(['send', 'vote']);

it('locks channels before rank-key repair and preserves stored scores and idempotence', function (): void {
    $topic = ForumPortFixture::topic();
    $topic->forceFill(['hot_score' => 42.25, 'top_score' => -3.5, 'hot_rank_key' => ForumRankKey::fromFloat(0), 'top_rank_key' => ForumRankKey::fromFloat(0)])->save();
    $events = [];
    $channelTable = preg_quote((new ForumChannel)->getTable(), '/');
    $topicTable = preg_quote((new ForumTopic)->getTable(), '/');
    DB::listen(static function (QueryExecuted $query) use (&$events, $channelTable, $topicTable): void {
        if (preg_match('/^select \* from ["`]'.$channelTable.'["`]/i', $query->sql)) {
            $events[] = 'channel';
        } elseif (preg_match('/^select \* from ["`]'.$topicTable.'["`]/i', $query->sql)) {
            $events[] = 'topic';
        }
    });
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
    $repair = app(ForumRankRebuilder::class);
    $topic->getConnection()->transaction(fn () => $repair->applyOne($space, (string) $topic->channel_id));
    expect(array_slice($events, 0, 2))->toBe(['channel', 'topic']);
    $stored = $topic->fresh()->getAttributes();
    $topic->getConnection()->transaction(fn () => $repair->applyOne($space, (string) $topic->channel_id));
    expect($topic->fresh()->hot_score)->toBe(42.25)->and($topic->fresh()->top_score)->toBe(-3.5)
        ->and($topic->fresh()->hot_rank_key)->toBe(ForumRankKey::fromFloat(42.25))
        ->and($topic->fresh()->top_rank_key)->toBe(ForumRankKey::fromFloat(-3.5))
        ->and($topic->fresh()->getAttributes())->toBe($stored);
});

it('rolls a serial-writer rescore back and refuses its expired scope without clearing dirty', function (): void {
    $proofObservations = [];
    $topic = ForumPortFixture::topic();
    ForumPortFixture::post($topic, 'reply');
    $scope = null;

    try {
        $topic->getConnection()->transaction(function () use ($topic, &$scope): void {
            $reads = app(ForumRankingReadRepository::class);
            $scope = app(MessageReadLocks::class)->forTransaction(SpaceId::from('forum'), [ChannelId::from((string) $topic->channel_id)]);
            expect(app(RecomputeTopicScoresService::class)->recompute($reads->lockDirtyChunk($scope), $scope))->toBe(1);

            throw new RuntimeException('rollback proof');
        });
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('rollback proof');
    }
    expect($topic->fresh()->needs_rerank)->toBeTrue()
        ->and(ConformanceProofControl::observeException(fn () => app(ForumRankingReadRepository::class)->lockDirtyChunk($scope), $proofObservations, 'attempt-1'))->toThrow(LogicException::class);
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/ForumRankingLockOrderTest.php::rolls a serial-writer rescore back and refuses its expired scope without clearing dirty', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('settles deleted dirty topics through the production command without blocking live chunk traversal', function (string $disposition): void {
    $topics = collect();
    foreach (range(1, $disposition === 'alone' ? 1 : 3) as $n) {
        $topic = ForumPortFixture::topic('Deleted channel settlement '.$n);
        ForumPortFixture::post($topic, 'ranked reply');
        ForumMessageVoteStat::query()->updateOrCreate(['message_id' => $topic->first_message_id], ['score' => 7]);
        $topic->forceFill([
            'needs_rerank' => true, 'hot_score' => 123.0, 'top_score' => 456.0,
            'hot_rank_key' => ForumRankKey::fromFloat(123), 'top_rank_key' => ForumRankKey::fromFloat(456),
            'score_updated_at' => '2026-01-01 00:00:00',
        ])->save();
        $topics->push($topic);
    }
    $topics = $topics->sortBy('channel_id')->values();
    $deleted = $topics->get(match ($disposition) {
        'first', 'alone' => 0,
        'middle' => 1,
        'last' => 2,
    });
    ForumChannel::query()->findOrFail($deleted->channel_id)->delete();
    $deletedAttributes = $deleted->fresh()->getAttributes();
    $reads = app(ForumRankingReadRepository::class);
    expect(array_map(static fn (ChannelId $id): string => $id->value, $reads->candidateChannels(500)))
        ->toBe($topics->pluck('channel_id')->all());

    $events = [];
    $aggregates = [];
    $channelTable = preg_quote((new ForumChannel)->getTable(), '/');
    $topicTable = preg_quote((new ForumTopic)->getTable(), '/');
    $messageTable = preg_quote((new ForumMessage)->getTable(), '/');
    $scoreTable = preg_quote((new ForumMessageVoteStat)->getTable(), '/');
    DB::listen(static function (QueryExecuted $query) use (&$events, &$aggregates, $channelTable, $topicTable, $messageTable, $scoreTable): void {
        if (preg_match('/^select \* from ["`]'.$channelTable.'["`]/i', $query->sql)) {
            $events[] = ['channel', $query->bindings[0]];
        } elseif (preg_match('/^select \* from ["`]'.$topicTable.'["`]/i', $query->sql)) {
            $events[] = ['topic', $query->bindings[0]];
        } elseif (preg_match('/^select .*\bfrom ["`](?:'.$messageTable.'|'.$scoreTable.')["`]/i', $query->sql)) {
            $aggregates[] = $query;
        }
    });

    $exit = Artisan::call('chatom:forum:rerank', ['--chunk' => 1]);
    $output = Artisan::output();
    expect($exit)->toBe(0)
        ->and($output)->toContain('Reranked '.($topics->count() - 1).' forum topic(s)');
    $runEvents = $events;
    $runAggregates = $aggregates;
    expect($events)->toBe($topics->flatMap(static fn (ForumTopic $topic): array => [
        ['channel', (string) $topic->channel_id], ['topic', (string) $topic->channel_id],
    ])->all());
    expect($aggregates === [])->toBe($disposition === 'alone');
    foreach ($aggregates as $query) {
        expect($query->bindings)->not->toContain((string) $deleted->channel_id);

        if (DB::connection()->getDriverName() !== 'sqlite') {
            expect(strtolower($query->sql))->toMatch('/for share|lock in share mode/');
        }
    }

    $hotScore = new HotScore;
    $settledTopics = [];
    foreach ($topics as $position => $topic) {
        $fresh = $topic->fresh();
        expect($fresh->needs_rerank)->toBeFalse();

        if ($topic->is($deleted)) {
            $changed = array_keys(array_diff_assoc(collect($fresh->getAttributes())->except(['needs_rerank', 'updated_at'])->all(), collect($deletedAttributes)->except(['needs_rerank', 'updated_at'])->all()));
            expect(collect($fresh->getAttributes())->except(['needs_rerank', 'updated_at'])->all())
                ->toBe(collect($deletedAttributes)->except(['needs_rerank', 'updated_at'])->all());
            $settledTopics[$position] = ['deleted' => true, 'needs_rerank' => $fresh->needs_rerank, 'changed_attributes' => $changed];
        } else {
            $quality = $hotScore->quality(7, 1, false);
            expect($fresh->top_score)->toEqualWithDelta($quality, 0.000001)
                ->and($fresh->top_rank_key)->toBe(ForumRankKey::fromFloat($quality))
                ->and($fresh->hot_score)->toEqualWithDelta($hotScore->hot($quality, $fresh->created_at), 0.000001);
            $settledTopics[$position] = ['deleted' => false, 'needs_rerank' => $fresh->needs_rerank, 'top_score' => number_format((float) $fresh->top_score, 6, '.', ''),
                'top_rank_key' => $fresh->top_rank_key, 'hot_score_matches_formula' => abs((float) $fresh->hot_score - $hotScore->hot($quality, $fresh->created_at)) <= 0.000001];
        }
    }
    $settled = $topics->map(static fn (ForumTopic $topic): array => $topic->fresh()->getAttributes())->all();
    $secondExit = Artisan::call('chatom:forum:rerank', ['--chunk' => 1]);
    $secondOutput = Artisan::output();
    expect($secondExit)->toBe(0)
        ->and($secondOutput)->toContain('Reranked 0 forum topic(s)')
        ->and($topics->map(static fn (ForumTopic $topic): array => $topic->fresh()->getAttributes())->all())->toBe($settled);
    $position = $topics->pluck('channel_id')->map(static fn ($id): string => (string) $id)->flip()->all();
    ConformanceProofControl::verify('tests/Integration/Composition/ForumRankingLockOrderTest.php::settles deleted dirty topics through the production command without blocking live chunk traversal', 'forum-ranking-deleted-settlement/v1', [
        'topics' => $topics->count(), 'exit_code' => $exit, 'output' => trim($output),
        'lock_events' => array_map(static fn (array $event): array => [$event[0], $position[$event[1]]], $runEvents),
        'aggregate_queries' => count($runAggregates),
        'aggregate_bindings_include_deleted' => collect($runAggregates)->contains(static fn (QueryExecuted $query): bool => in_array((string) $deleted->channel_id, $query->bindings, true)),
        'settled' => $settledTopics, 'second_exit_code' => $secondExit, 'second_output' => trim($secondOutput),
        'outcome' => $exit === 0 && $secondExit === 0 ? 'accepted' : 'rejected', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
})->with(['alone', 'first', 'middle', 'last']);

it('keeps maintenance tombstones outside read authority and invalidates their disposition with the transaction frame', function (): void {
    $proofObservations = [];
    $topic = ForumPortFixture::topic();
    $id = ChannelId::from((string) $topic->channel_id);
    ForumChannel::query()->findOrFail($id->value)->delete();
    $locks = app(MessageReadLocks::class);
    $space = SpaceId::from('forum');
    $connection = $topic->getConnection();
    expect(ConformanceProofControl::observeException(fn () => $locks->forMaintenanceTransaction($space, [$id]), $proofObservations, 'attempt-1'))->toThrow(LogicException::class);

    $connection->beginTransaction();

    try {
        expect(ConformanceProofControl::observeException(fn () => $locks->forTransaction($space, [$id]), $proofObservations, 'attempt-2'))->toThrow(ChannelNotFoundException::class);
        $connection->beginTransaction();
        $expired = $locks->forMaintenanceTransaction($space, [$id, $id]);
        expect($locks->deletedChannels($expired, $space))->toEqual([$id])
            ->and(ConformanceProofControl::observeException(fn () => $locks->deletedChannels($expired, SpaceId::from('other')), $proofObservations, 'attempt-3'))->toThrow(LogicException::class)
            ->and($locks->channelSnapshots($expired))->toBe([])
            ->and(ConformanceProofControl::observeException(fn () => $locks->assertValid($expired, $space, [$id]), $proofObservations, 'attempt-4'))->toThrow(LogicException::class)
            ->and(ConformanceProofControl::observeException(fn () => app(MessageStreamAggregates::class)->counts($space, [$id], MessageReadConsistency::CurrentLocked, $expired), $proofObservations, 'attempt-5'))->toThrow(LogicException::class);
        $connection->rollBack();
        $connection->beginTransaction();
        expect(ConformanceProofControl::observeException(fn () => $locks->deletedChannels($expired, $space), $proofObservations, 'attempt-6'))->toThrow(LogicException::class);
        $scope = $locks->forMaintenanceTransaction($space, [$id]);
        expect($locks->deletedChannels($scope, $space))->toEqual([$id]);
        $connection->commit();
        $connection->commit();
        expect(ConformanceProofControl::observeException(fn () => $locks->deletedChannels($scope, $space), $proofObservations, 'attempt-7'))->toThrow(LogicException::class)
            ->and(ConformanceProofControl::observeException(fn () => $locks->channelSnapshots($scope), $proofObservations, 'attempt-8'))->toThrow(LogicException::class);
    } finally {
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
    $connection->transaction(function () use ($locks, $space, $id, &$proofObservations): void {
        expect(ConformanceProofControl::observeException(fn () => $locks->forMaintenanceTransaction($space, [ChannelId::from('ffffffff-ffff-4fff-8fff-ffffffffffff')]), $proofObservations, 'attempt-9'))
            ->toThrow(ChannelNotFoundException::class);
        app(TransactionEpochs::class)->dispatch(function () use ($locks, $space, $id, &$proofObservations): void {
            expect(ConformanceProofControl::observeException(fn () => $locks->forMaintenanceTransaction($space, [$id]), $proofObservations, 'attempt-10'))->toThrow(LogicException::class);
        });
    });
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/ForumRankingLockOrderTest.php::keeps maintenance tombstones outside read authority and invalidates their disposition with the transaction frame', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rolls deleted-topic settlement and live scores back if the bounded command transaction fails', function (): void {
    $proofObservations = [];
    $deleted = ForumPortFixture::topic('Deleted rollback');
    $live = ForumPortFixture::topic('Live rollback');
    ForumChannel::query()->findOrFail($deleted->channel_id)->delete();
    $before = [$deleted->fresh()->getAttributes(), $live->fresh()->getAttributes()];
    $fail = true;
    $table = preg_quote((new ForumTopic)->getTable(), '/');
    DB::listen(static function (QueryExecuted $query) use (&$fail, $table, $deleted): void {
        if ($fail && preg_match('/^update ["`]'.$table.'["`]/i', $query->sql)
            && in_array((string) $deleted->channel_id, $query->bindings, true)) {
            $fail = false;

            throw new RuntimeException('settlement rollback proof');
        }
    });
    expect(ConformanceProofControl::observeException(fn () => Artisan::call('chatom:forum:rerank', ['--chunk' => 2]), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class, 'settlement rollback proof')
        ->and([$deleted->fresh()->getAttributes(), $live->fresh()->getAttributes()])->toBe($before);
    expect(Artisan::call('chatom:forum:rerank', ['--chunk' => 2]))->toBe(0)
        ->and($deleted->fresh()->needs_rerank)->toBeFalse()
        ->and($live->fresh()->needs_rerank)->toBeFalse();
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/ForumRankingLockOrderTest.php::rolls deleted-topic settlement and live scores back if the bounded command transaction fails', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});
