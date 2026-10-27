<?php

declare(strict_types=1);

use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Tests\Support\PortInputs;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Effects;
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
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

pest()->group('committed-schema');

/**
 * Forum operations reauthorize under lock (O1.5): each Reauthorize stage locks the topic channel row, then the actor's
 * seat — the order of every core membership and channel transition — and repeats its Authorize decision. A revoke
 * that commits after Authorize refuses the operation; one in flight holds it until it commits and then refuses it; an
 * operation that holds the lock makes the revoke wait. Either way there is one outcome and a refused operation leaves
 * no row, outbox intent or receipt. Two sessions on PostgreSQL or MySQL; SQLite has a single writer and skips.
 */
beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        $this->markTestSkipped('Lock ordering needs two independent sessions on PostgreSQL or MySQL; SQLite has a single writer.');
    }

    if (! Schema::hasTable((new ForumTopic)->getTable())) {
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);
    }

    raceForumClean();
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    config()->set('database.connections.forum_competitor', config('database.connections.'.raceForumDb()->getName()));
    RaceForumHook::$work = null;
});

afterEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        DB::purge('forum_competitor');
        raceForumLockTimeout(raceForumDb(), null);
        raceForumClean();
    }
});

function raceForumDb(): Connection
{
    return DB::connection(app(SpaceRegistry::class)->get('forum')->connectionName());
}

function raceForumCompetitor(): Connection
{
    return DB::connection('forum_competitor');
}

/** The committed fixtures of this file: no RefreshDatabase transaction, so a second session sees them. */
function raceForumClean(): void
{
    $db = raceForumDb();
    // MySQL lists every database the user can see: with one database per parallel worker that includes the other workers' tables.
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

/** Row counts of every table, so "nothing written" is one comparison. @return array<string, int> */
function raceForumRows(): array
{
    $db = raceForumDb();
    $rows = [];

    $schema = $db->getDriverName() === 'mysql' ? $db->getDatabaseName() : null;

    foreach ($db->getSchemaBuilder()->getTableListing($schema, schemaQualified: false) as $table) {
        $rows[$table] = $db->table($table)->count();
    }

    ksort($rows);

    return $rows;
}

function raceForumLockTimeout(Connection $connection, ?int $milliseconds): void
{
    match ($connection->getDriverName()) {
        'pgsql' => $connection->statement($milliseconds === null ? 'SET lock_timeout TO DEFAULT' : "SET lock_timeout TO '{$milliseconds}ms'"),
        default => $connection->statement('SET SESSION innodb_lock_wait_timeout = '.($milliseconds === null ? 50 : max(1, intdiv($milliseconds, 1000)))),
    };
}

function raceForumIsLockTimeout(Throwable $exception): bool
{
    return $exception instanceof QueryException
        && ((string) $exception->getCode() === '55P03' || ($exception->errorInfo[1] ?? null) === 1205);
}

/**
 * A topic whose owner and member hold seats, committed.
 *
 * @return array{topic: ForumTopic, channel: Channel, message: Message, owner: TestActor, member: TestActor}
 */
function raceForumTopic(): array
{
    $owner = new TestActor('11111111-1111-4111-8111-111111111111');
    $member = new TestActor('22222222-2222-4222-8222-222222222222');
    $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(
        title: 'Race topic', author: $owner, body: 'first post',
    ));
    ForumMember::query()->where('channel_id', $topic->channel_id)->where('actor_id', $owner->getChatomId())->update(['channel_role' => MemberRole::Owner]);
    ForumMember::query()->create([
        'channel_id' => $topic->channel_id,
        'actor_type' => 'user', 'actor_id' => $member->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    $channel = app(ChannelLookup::class)->find((string) $topic->channel_id, 'forum');
    $message = app(MessageLookup::class)->find((string) $topic->first_message_id, 'forum');
    assert($channel instanceof Channel && $message instanceof Message);

    return compact('topic', 'channel', 'message', 'owner', 'member');
}

/** The moderator revoke, as core's member.remove takes it: the channel row first, then the seat. */
function raceForumRevoke(Connection $connection, Channel $channel, TestActor $actor): void
{
    $connection->table($channel->getTable())->where('id', $channel->getKey())->lockForUpdate()->first();
    $connection->table((new ForumMember)->getTable())
        ->where('channel_id', $channel->getKey())->where('actor_id', $actor->getChatomId())
        ->update(['left_at' => now()]);
}

/**
 * Every forum operation that acts on a topic channel: [operation, actor key, command factory, refusal].
 *
 * @return array<string, array{0: string, 1: string, 2: Closure(array): object, 3: class-string<Throwable>}>
 */
function raceForumOperations(): array
{
    return [
        'cast-vote' => [ForumPlugin::CAST_VOTE, 'member', static fn (array $f): object => new CastVoteCommand(PortInputs::message($f['message']), PortInputs::channel($f['channel']), $f['member'], 1), ActionNotAllowedException::class],
        'flag-post' => [ForumPlugin::FLAG_POST, 'member', static fn (array $f): object => new FlagPostCommand(PortInputs::message($f['message']), PortInputs::channel($f['channel']), $f['member'], 'spam'), ActionNotAllowedException::class],
        'hide-post' => [ForumPlugin::HIDE_POST, 'owner', static fn (array $f): object => new HidePostCommand(PortInputs::message($f['message']), PortInputs::channel($f['channel']), $f['owner'], (int) $f['message']->getAttribute('revision')), ActionNotAllowedException::class],
        'accept-answer' => [ForumPlugin::ACCEPT_ANSWER, 'member', static fn (array $f): object => new AcceptAnswerCommand($f['topic'], PortInputs::channel($f['channel']), (string) $f['message']->getKey(), $f['member']), ActionNotAllowedException::class],
        'mark-read' => [ForumPlugin::MARK_READ, 'member', static fn (array $f): object => new MarkTopicReadCommand(PortInputs::channel($f['channel']), $f['member']), ActionNotAllowedException::class],
        'set-subscription' => [ForumPlugin::SET_SUBSCRIPTION, 'member', static fn (array $f): object => new SetSubscriptionCommand($f['member'], ForumSubscriptionTarget::Topic, (string) $f['channel']->getKey(), ForumSubscriptionLevel::Watching), ValidationException::class],
    ];
}

dataset('forum topic operations', array_map(static fn (array $row): array => [$row[0]], raceForumOperations()));

function raceForumRun(string $operation, array $fixture): void
{
    $row = array_values(array_filter(raceForumOperations(), static fn (array $row): bool => $row[0] === $operation))[0];
    app(ForumOperations::class)->run($operation, $fixture[$row[1]], $row[2]($fixture));
}

/** @return class-string<Throwable> */
function raceForumRefusal(string $operation): string
{
    return array_values(array_filter(raceForumOperations(), static fn (array $row): bool => $row[0] === $operation))[0][3];
}

function raceForumHook(string $operation, Phase $phase, Closure $work): void
{
    $stage = StageDefinition::make('test.race-hook')->for($operation)->in($phase)->handledBy(RaceForumHook::class);
    PipelineTesting::stage(app(), $phase === Phase::Project ? $stage->effects(Effects::Db) : $stage);
    ChatomConfig::override([]);
    RaceForumHook::$work = $work;
}

it('refuses an operation whose actor is revoked after Authorize, leaving nothing', function (string $operation): void {
    $fixture = raceForumTopic();
    $actor = $fixture[array_values(array_filter(raceForumOperations(), static fn (array $row): bool => $row[0] === $operation))[0][1]];
    raceForumHook($operation, Phase::Validate, static fn () => raceForumCompetitor()->transaction(
        static fn () => raceForumRevoke(raceForumCompetitor(), $fixture['channel'], $actor),
    ));
    $before = raceForumRows();

    expect(fn () => raceForumRun($operation, $fixture))->toThrow(raceForumRefusal($operation))
        ->and(raceForumRows())->toBe($before);
})->with('forum topic operations');

it('holds an operation behind a revoke in flight, then refuses it once the revoke commits', function (string $operation): void {
    $fixture = raceForumTopic();
    $actor = $fixture[array_values(array_filter(raceForumOperations(), static fn (array $row): bool => $row[0] === $operation))[0][1]];
    $before = raceForumRows();
    raceForumCompetitor()->beginTransaction();
    raceForumRevoke(raceForumCompetitor(), $fixture['channel'], $actor);
    raceForumLockTimeout(raceForumDb(), 500);
    $blocked = null;

    try {
        raceForumRun($operation, $fixture);
    } catch (Throwable $exception) {
        $blocked = $exception;
    } finally {
        raceForumCompetitor()->commit();
        raceForumLockTimeout(raceForumDb(), null);
    }

    expect($blocked)->not->toBeNull()
        ->and(raceForumIsLockTimeout($blocked))->toBeTrue()
        ->and(raceForumRows())->toBe($before)
        ->and(fn () => raceForumRun($operation, $fixture))->toThrow(raceForumRefusal($operation))
        ->and(raceForumRows())->toBe($before);
})->with('forum topic operations');

it('makes a revoke wait for an operation that holds the lock, which then commits first', function (): void {
    $fixture = raceForumTopic();
    $waited = null;
    raceForumHook(ForumPlugin::CAST_VOTE, Phase::Project, static function () use ($fixture, &$waited): void {
        $competitor = raceForumCompetitor();
        raceForumLockTimeout($competitor, 500);

        try {
            $competitor->transaction(static fn () => raceForumRevoke($competitor, $fixture['channel'], $fixture['member']));
        } catch (Throwable $exception) {
            $waited = $exception;
        } finally {
            raceForumLockTimeout($competitor, null);
        }
    });

    raceForumRun(ForumPlugin::CAST_VOTE, $fixture);
    RaceForumHook::$work = null;
    raceForumCompetitor()->transaction(static fn () => raceForumRevoke(raceForumCompetitor(), $fixture['channel'], $fixture['member']));

    expect($waited)->not->toBeNull()
        ->and(raceForumIsLockTimeout($waited))->toBeTrue()
        ->and(ForumMessageVote::query()->count())->toBe(1)
        ->and(ForumMember::query()->where('actor_id', $fixture['member']->getChatomId())->whereNotNull('left_at')->count())->toBe(1);
});

it('refuses a topic whose tag became restricted after Authorize, leaving nothing — not even a receipt', function (?string $clientKey): void {
    $author = new TestActor('44444444-4444-4444-8444-444444444444');
    $tag = ForumTag::query()->create(['slug' => 'open', 'title' => 'Open', 'type' => 'facet', 'is_restricted' => false]);
    raceForumHook(ForumPlugin::CREATE_TOPIC, Phase::Validate, static fn () => raceForumCompetitor()->table($tag->getTable())
        ->where('id', $tag->getKey())->update(['is_restricted' => true]));
    $before = raceForumRows();

    expect(fn () => app(ForumOperations::class)->run(ForumPlugin::CREATE_TOPIC, $author, new CreateTopicCommand(
        title: 'Tagged', author: $author, body: 'post', tagSlugs: ['open'], clientKey: $clientKey,
    )))->toThrow(HttpException::class, 'manage-tags grant')
        ->and(raceForumRows())->toBe($before);
})->with(['without a client key' => [null], 'with a client key' => ['race-topic-key']]);

it('refuses a vote whose topic is archived after Authorize, leaving nothing', function (): void {
    $fixture = raceForumTopic();
    raceForumHook(ForumPlugin::CAST_VOTE, Phase::Validate, static fn () => raceForumCompetitor()->table($fixture['channel']->getTable())
        ->where('id', $fixture['channel']->getKey())->update(['archived_at' => now()]));
    $before = raceForumRows();

    expect(fn () => raceForumRun(ForumPlugin::CAST_VOTE, $fixture))->toThrow(ChannelArchivedException::class)
        ->and(raceForumRows())->toBe($before);
});

it('refuses a vote or a flag on a post hidden or deleted after Authorize like a missing post, leaving nothing', function (string $operation, array $change): void {
    $fixture = raceForumTopic();
    raceForumHook($operation, Phase::Validate, static fn () => raceForumCompetitor()->table($fixture['message']->getTable())
        ->where('id', $fixture['message']->getKey())->update($change));
    $before = raceForumRows();

    expect(fn () => raceForumRun($operation, $fixture))->toThrow(MessageNotFoundException::class)
        ->and(raceForumRows())->toBe($before);
})->with([
    'vote, hidden' => [ForumPlugin::CAST_VOTE, ['status' => 'hidden']],
    'vote, pending' => [ForumPlugin::CAST_VOTE, ['status' => 'pending']],
    'vote, deleted' => [ForumPlugin::CAST_VOTE, ['deleted_at' => '2026-01-01 00:00:00']],
    'flag, hidden' => [ForumPlugin::FLAG_POST, ['status' => 'hidden']],
    'flag, deleted' => [ForumPlugin::FLAG_POST, ['deleted_at' => '2026-01-01 00:00:00']],
]);

it('still lets a moderator flag a post hidden after Authorize', function (): void {
    $fixture = raceForumTopic();
    raceForumHook(ForumPlugin::FLAG_POST, Phase::Validate, static fn () => raceForumCompetitor()->table($fixture['message']->getTable())
        ->where('id', $fixture['message']->getKey())->update(['status' => 'hidden']));

    app(ForumOperations::class)->run(ForumPlugin::FLAG_POST, $fixture['owner'], new FlagPostCommand(PortInputs::message($fixture['message']), PortInputs::channel($fixture['channel']), $fixture['owner'], 'spam'));

    expect(ForumFlag::query()->count())->toBe(1);
});

it('decides on the locked seat even inside a transaction that read the seat before a demotion committed', function (): void {
    $fixture = raceForumTopic();
    $db = raceForumDb();
    $db->beginTransaction();

    try {
        // The enclosing transaction's first plain read: under MySQL REPEATABLE READ it fixes the snapshot here.
        $db->table((new ForumMember)->getTable())->where('actor_id', $fixture['member']->getChatomId())->first();
        raceForumCompetitor()->table((new ForumMember)->getTable())
            ->where('channel_id', $fixture['channel']->getKey())->where('actor_id', $fixture['member']->getChatomId())
            ->update(['channel_role' => MemberRole::Guest->value]);

        expect(fn () => raceForumRun(ForumPlugin::CAST_VOTE, $fixture))->toThrow(ActionNotAllowedException::class)
            ->and(ForumMessageVote::query()->count())->toBe(0);
    } finally {
        $db->rollBack();
    }
});
