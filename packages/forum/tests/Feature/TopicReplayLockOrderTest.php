<?php

declare(strict_types=1);

use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->group('committed-schema');

/**
 * C11 / D25: a create-topic replay locks the topic's tags in Reauthorize and the existing topic channel after them —
 * space-level rows before the channel, the order of every operation. A channel operation on that topic (the channel
 * row, then a seat) therefore never waits for the replay that holds the tags, and the replay then takes the channel
 * after it. Two sessions on PostgreSQL or MySQL; SQLite has a single writer and skips.
 */
beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        $this->markTestSkipped('Lock ordering needs two independent sessions on PostgreSQL or MySQL; SQLite has a single writer.');
    }

    if (! Schema::hasTable((new ForumTopic)->getTable())) {
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);
    }

    topicReplayClean();
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    config()->set('database.connections.topic_replay_competitor', config('database.connections.'.topicReplayDb()->getName()));
    RaceForumHook::$work = null;
});

afterEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        DB::purge('topic_replay_competitor');
        topicReplayClean();
    }
});

function topicReplayDb(): Connection
{
    return DB::connection(app(SpaceRegistry::class)->get('forum')->connectionName());
}

/** The committed fixtures of this file: no RefreshDatabase transaction, so a second session sees them. */
function topicReplayClean(): void
{
    $db = topicReplayDb();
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

it('lets a channel operation on the topic pass while a create-topic replay holds its tags', function (): void {
    $author = new TestActor('66666666-6666-4666-8666-666666666666');
    $member = new TestActor('77777777-7777-4777-8777-777777777777');
    $tag = ForumTag::query()->create(['slug' => 'open', 'title' => 'Open', 'type' => 'facet', 'is_restricted' => false]);
    $command = static fn (): CreateTopicCommand => new CreateTopicCommand(title: 'Replayed', author: $author, body: 'post', tagSlugs: ['open'], clientKey: 'topic-replay-key');
    $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $author, $command());
    ForumMember::query()->create([
        'channel_id' => $topic->channel_id, 'actor_type' => 'user', 'actor_id' => $member->getChatomId(),
        'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true,
    ]);
    $channelTable = app(ChannelLookup::class)->find((string) $topic->channel_id, 'forum')?->getTable() ?? throw new LogicException('The topic has no channel.');
    $outcome = 'not run';

    // In the replay's Reauthorize, after the forum stage locked the tags: another session runs a channel operation's
    // locks on the same topic (the channel row, then a seat) and must not wait for the replay.
    PipelineTesting::stage(app(), StageDefinition::make('test.race-hook')->for(ForumPlugin::CREATE_TOPIC)->in(Phase::Reauthorize)->handledBy(RaceForumHook::class));
    ChatomConfig::override([]);
    RaceForumHook::$work = static function () use ($topic, $member, $channelTable, &$outcome): void {
        $competitor = DB::connection('topic_replay_competitor');
        $competitor->getDriverName() === 'pgsql'
            ? $competitor->statement("SET lock_timeout TO '2000ms'")
            : $competitor->statement('SET SESSION innodb_lock_wait_timeout = 2');
        $competitor->beginTransaction();

        try {
            $competitor->table($channelTable)->where('id', $topic->channel_id)->lockForUpdate()->first();
            $competitor->table((new ForumMember)->getTable())
                ->where('channel_id', $topic->channel_id)->where('actor_id', $member->getChatomId())->lockForUpdate()->first();
            $outcome = 'locked';
        } catch (QueryException $exception) {
            $outcome = 'waited: '.substr($exception->getMessage(), 0, 120);
        } finally {
            $competitor->rollBack();
        }
    };

    $replayed = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $author, $command());

    expect($outcome)->toBe('locked')
        ->and($replayed->getKey())->toBe($topic->getKey())
        ->and(ForumTopic::query()->count())->toBe(1)
        ->and($tag->refresh()->exists)->toBeTrue();
});
