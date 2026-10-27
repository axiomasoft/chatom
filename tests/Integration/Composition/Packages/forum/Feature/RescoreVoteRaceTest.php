<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Tests\Support\PortInputs;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Actors\TestActor;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->group('committed-schema');

/**
 * R8: hide and restore rescore the topic in their own transaction (F7). Inside a transaction the host opened before a
 * vote committed (MySQL REPEATABLE READ), a plain read of the vote stats answers from the host's snapshot, and the
 * stored score would leave the vote out until the next rerank. The rescore reads the stats with a lock — as committed
 * now — so the stored score equals a fresh recompute. Two sessions on PostgreSQL or MySQL; SQLite skips.
 */
beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        $this->markTestSkipped('An enclosing snapshot needs two independent sessions on PostgreSQL or MySQL; SQLite has a single writer.');
    }

    if (! Schema::hasTable((new ForumTopic)->getTable())) {
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);
    }

    rescoreRaceClean();
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    config()->set('database.connections.rescore_competitor', config('database.connections.'.rescoreRaceDb()->getName()));
});

afterEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        while (rescoreRaceDb()->transactionLevel() > 0) {
            rescoreRaceDb()->rollBack();
        }

        DB::purge('rescore_competitor');
        rescoreRaceClean();
    }
});

function rescoreRaceDb(): Connection
{
    return DB::connection(app(SpaceRegistry::class)->get('forum')->connectionName());
}

/** The committed fixtures of this file: no RefreshDatabase transaction, so a second session sees them. */
function rescoreRaceClean(): void
{
    $db = rescoreRaceDb();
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

it('rescores a topic on hide with a vote committed after the host transaction read the stats', function (): void {
    $owner = new TestActor('88888888-8888-4888-8888-888888888888');
    $member = new TestActor('99999999-9999-4999-8999-999999999999');
    $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(title: 'Rescored', author: $owner, body: 'first post'));
    ForumMember::query()->where('channel_id', $topic->channel_id)->where('actor_id', $owner->getChatomId())->update(['channel_role' => MemberRole::Owner]);
    ForumMember::query()->create([
        'channel_id' => $topic->channel_id, 'actor_type' => 'user', 'actor_id' => $member->getChatomId(),
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);
    $reply = app(Messages::class)->send(new SendMessage(
        ChannelId::from((string) $topic->channel_id), ActorRef::of('user', $member->getChatomId()), MessageDocument::fromPlainText('a reply'), space: SpaceId::from('forum'),
    ))->message;
    $channel = app(ChannelLookup::class)->find((string) $topic->channel_id, 'forum') ?? throw new LogicException('The topic has no channel.');
    $replyRow = app(MessageLookup::class)->find($reply->id->value, 'forum') ?? throw new LogicException('The reply is gone.');
    $stats = (new ForumMessageVoteStat)->getTable();
    $db = rescoreRaceDb();
    $db->beginTransaction();

    try {
        // The host's first plain read of the stats: under MySQL REPEATABLE READ it fixes the snapshot here.
        expect($db->table($stats)->count())->toBe(0);
        // A vote on the first post commits on the other session, as forum.cast-vote leaves it.
        DB::connection('rescore_competitor')->table($stats)->insert([
            'message_id' => (string) $topic->first_message_id, 'up_count' => 3, 'down_count' => 0, 'score' => 3,
            'wilson' => 0.4, 'last_vote_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ForumOperations::class)->run(ForumPlugin::HIDE_POST, $owner, new HidePostCommand(PortInputs::message($replyRow), PortInputs::channel($channel), $owner, (int) $replyRow->getAttribute('revision')));
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollBack();

        throw $exception;
    }

    $stored = ForumTopic::query()->findOrFail($topic->getKey())->top_score;
    $db->transaction(function () use ($topic): void {
        $scope = app(MessageReadLocks::class)->forTransaction(SpaceId::from('forum'), [ChannelId::from((string) $topic->channel_id)]);
        app(RecomputeTopicScoresService::class)->recompute(app(ForumTopicReadRepository::class)->lockOfChannel((string) $topic->channel_id), $scope);
    });

    expect(ForumTopic::query()->findOrFail($topic->getKey())->top_score)->toBe($stored);
});

it('counts the replies as committed now when it rescores inside the host transaction', function (): void {
    $owner = new TestActor('88888888-8888-4888-8888-888888888888');
    $member = new TestActor('99999999-9999-4999-8999-999999999999');
    $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(title: 'Counted', author: $owner, body: 'first post'));
    ForumMember::query()->create([
        'channel_id' => $topic->channel_id, 'actor_type' => 'user', 'actor_id' => $member->getChatomId(),
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);
    $reply = app(Messages::class)->send(new SendMessage(
        ChannelId::from((string) $topic->channel_id), ActorRef::of('user', $member->getChatomId()), MessageDocument::fromPlainText('a reply'), space: SpaceId::from('forum'),
    ))->message;
    $messages = (new ForumMessage)->getTable();
    $channelId = (string) $topic->channel_id;
    $reads = app(ForumRankingReadRepository::class);
    $db = rescoreRaceDb();
    $db->beginTransaction();

    try {
        // The host's first plain read fixes the snapshot under MySQL REPEATABLE READ: the reply counts.
        expect($reads->signalsFor([$channelId])[$channelId]->replyCount)->toBe(1);
        // The reply is deleted on the other session and committed.
        DB::connection('rescore_competitor')->table($messages)->where('id', $reply->id->value)->update(['deleted_at' => now()]);

        $scope = app(MessageReadLocks::class)->forTransaction(SpaceId::from('forum'), [ChannelId::from($channelId)]);
        expect($reads->signalsFor([$channelId], scope: $scope)[$channelId]->replyCount)->toBe(0);
    } finally {
        $db->rollBack();
    }
});
