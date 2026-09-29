<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Schema\ForumIntegritySchema;
use Chatom\Forum\Moderation\Internal\Actions\HidePostAction;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Services\ForumTaxonomyGraph;
use Chatom\Forum\Topics\Internal\Actions\AcceptAnswerAction;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Actions\CastVoteAction;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('keeps forum writes, lock contention and populated upgrades on its named PostgreSQL connection', function (): void {
    if (getenv('CHATOM_TEST_FORUM_CONNECTION') !== 'forum_testing' || getenv('DB_CONNECTION') !== 'pgsql') {
        test()->markTestSkipped('Requires two isolated PostgreSQL test databases and forum_testing.');
    }

    Schema::connection('forum_testing')->dropAllTables();
    Schema::connection('testing')->dropAllTables();
    expect(Artisan::call('migrate', ['--database' => 'testing', '--force' => true]))->toBe(0);

    $space = app(SpaceRegistry::class)->get('forum');
    expect($space->connectionName())->toBe('forum_testing')
        ->and(Schema::connection('forum_testing')->hasTable(ForumTopic::TABLE))->toBeTrue()
        ->and(Schema::connection('testing')->hasTable(ForumTopic::TABLE))->toBeFalse();

    $actor = new class implements Actor
    {
        public function getChatomId(): string
        {
            return '4c8e8a65-8aae-4a44-93e4-82ee9c9358b8';
        }

        public function getChatomName(): string
        {
            return 'Forum voter';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };

    $channel = ForumChannel::query()->create([
        'type' => 'forum_topic',
        'created_by' => $actor->getChatomId(),
    ]);
    ForumMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Moderator,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    $message = ForumMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => $actor->getChatomId(),
        'type' => 'regular',
        'status' => 'sent',
        'body' => 'named connection post',
    ]);
    ForumTopic::query()->create([
        'channel_id' => $channel->getKey(),
        'slug' => 'named-connection',
        'first_message_id' => $message->getKey(),
        'forum_mode' => 'flat',
        'hot_score' => 12.5,
        'top_score' => 3.25,
    ]);

    $levels = [];
    DB::connection('forum_testing')->listen(function ($query) use (&$levels): void {
        if (str_contains($query->sql, 'chatom_forum_message_votes')) {
            $levels[] = [
                DB::connection('forum_testing')->transactionLevel(),
                DB::connection('testing')->transactionLevel(),
            ];
        }
    });

    $action = app(CastVoteAction::class);
    $command = new CastVoteCommand($message, $actor, 1);
    expect($action->execute($command)->myVote)->toBe(1)
        ->and($levels)->not->toBeEmpty()
        ->and(collect($levels)->every(fn (array $level): bool => $level === [1, 0]))->toBeTrue();

    config()->set('database.connections.forum_competitor', config('database.connections.forum_testing'));
    $competitor = DB::connection('forum_competitor');
    $competitor->beginTransaction();
    $competitor->table(ForumMessageVoteStat::TABLE)
        ->where('message_id', $message->getKey())
        ->lockForUpdate()
        ->first();
    DB::connection('forum_testing')->statement("SET lock_timeout TO '300ms'");

    try {
        $blockedVote = null;

        try {
            $action->execute(new CastVoteCommand($message, $actor, -1));
        } catch (QueryException $exception) {
            $blockedVote = $exception;
        }

        expect($blockedVote)->toBeInstanceOf(QueryException::class)
            ->and((string) $blockedVote?->getCode())->toBe('55P03');
    } finally {
        $competitor->rollBack();
        DB::connection('forum_testing')->statement('SET lock_timeout TO DEFAULT');
    }

    expect(ForumMessageVote::query()->value('vote'))->toBe(1)
        ->and(ForumMessageVoteStat::query()->value('score'))->toBe(1);
    expect($action->execute(new CastVoteCommand($message, $actor, -1))->myVote)->toBe(-1);

    $readState = app(ForumReadStateReadRepository::class);
    $signal = app(ForumRankingReadRepository::class)->signalsFor([(string) $channel->getKey()]);
    expect($readState->postNumberOf((string) $channel->getKey(), (string) $message->getKey()))->toBe(1)
        ->and($readState->latestPostNumber((string) $channel->getKey()))->toBe(1)
        ->and($signal[(string) $channel->getKey()]->voteScore)->toBe(-1);
    app(ForumTaxonomyGraph::class)->assertParent(
        ForumCategory::TABLE,
        null,
        '62f815a4-1d74-4b62-aaf8-105f1746a3be',
    );

    $competitor->beginTransaction();
    $competitor->table(ForumTopic::TABLE)
        ->where('channel_id', $channel->getKey())
        ->lockForUpdate()
        ->first();
    DB::connection('forum_testing')->statement("SET lock_timeout TO '300ms'");

    try {
        $blockedAccept = null;

        try {
            app(AcceptAnswerAction::class)->execute(new AcceptAnswerCommand(
                ForumTopic::query()->findOrFail($channel->getKey()),
                $message,
                $actor,
            ));
        } catch (QueryException $exception) {
            $blockedAccept = $exception;
        }

        expect($blockedAccept)->toBeInstanceOf(QueryException::class)
            ->and((string) $blockedAccept?->getCode())->toBe('55P03');
    } finally {
        $competitor->rollBack();
        DB::connection('forum_testing')->statement('SET lock_timeout TO DEFAULT');
    }

    expect(ForumTopic::query()->findOrFail($channel->getKey())->accepted_message_id)->toBeNull();
    app(AcceptAnswerAction::class)->execute(new AcceptAnswerCommand(
        ForumTopic::query()->findOrFail($channel->getKey()),
        $message,
        $actor,
    ));
    expect(ForumTopic::query()->findOrFail($channel->getKey())->accepted_message_id)->toBe((string) $message->getKey());

    $competitor->beginTransaction();
    $competitor->table($message->getTable())
        ->where('id', $message->getKey())
        ->lockForUpdate()
        ->first();
    DB::connection('forum_testing')->statement("SET lock_timeout TO '300ms'");

    try {
        $blockedHide = null;

        try {
            app(HidePostAction::class)->execute(new HidePostCommand(
                $message,
                $actor,
                (int) $message->getAttribute('revision'),
            ));
        } catch (QueryException $exception) {
            $blockedHide = $exception;
        }

        expect($blockedHide)->toBeInstanceOf(QueryException::class)
            ->and((string) $blockedHide?->getCode())->toBe('55P03');
    } finally {
        $competitor->rollBack();
        DB::connection('forum_testing')->statement('SET lock_timeout TO DEFAULT');
    }

    expect(ForumModerationAction::query()->count())->toBe(0);
    $message = ForumMessage::query()->findOrFail($message->getKey());
    app(HidePostAction::class)->execute(new HidePostCommand(
        $message,
        $actor,
        (int) $message->getAttribute('revision'),
    ));
    expect(ForumModerationAction::query()->count())->toBe(1)
        ->and(ForumMessage::query()->findOrFail($message->getKey())->getRawOriginal('status'))->toBe('hidden');

    $integrity = new ForumIntegritySchema;
    $integrity->revert($space);
    expect(Schema::connection('forum_testing')->hasColumn(ForumTopic::TABLE, 'hot_rank_key'))->toBeFalse();

    $integrity->apply($space);
    $topic = ForumTopic::query()->findOrFail($channel->getKey());
    expect($topic->hot_rank_key)->toBe(ForumRankKey::fromFloat(12.5))
        ->and($topic->top_rank_key)->toBe(ForumRankKey::fromFloat(3.25))
        ->and(ForumMessageVote::query()->count())->toBe(1);

    foreach ([ForumCategory::class, ForumTag::class] as $class) {
        $attributes = $class === ForumTag::class ? ['type' => 'facet'] : [];
        $first = $class::query()->create($attributes + ['slug' => 'first-'.class_basename($class), 'title' => 'First']);
        $second = $class::query()->create($attributes + ['slug' => 'second-'.class_basename($class), 'title' => 'Second']);
        $table = $first->getTable();

        $competitor->beginTransaction();
        $competitor->table($table)->where('id', $first->getKey())->update(['parent_id' => $second->getKey()]);
        DB::connection('forum_testing')->statement("SET lock_timeout TO '300ms'");

        try {
            $blockedParent = null;

            try {
                DB::connection('forum_testing')->table($table)
                    ->where('id', $second->getKey())
                    ->update(['parent_id' => $first->getKey()]);
            } catch (QueryException $exception) {
                $blockedParent = $exception;
            }

            expect($blockedParent)->toBeInstanceOf(QueryException::class)
                ->and((string) $blockedParent?->getCode())->toBe('55P03');
        } finally {
            $competitor->commit();
            DB::connection('forum_testing')->statement('SET lock_timeout TO DEFAULT');
        }

        $cycle = null;

        try {
            DB::connection('forum_testing')->table($table)
                ->where('id', $second->getKey())
                ->update(['parent_id' => $first->getKey()]);
        } catch (QueryException $exception) {
            $cycle = $exception;
        }

        expect($cycle)->toBeInstanceOf(QueryException::class)
            ->and((string) $cycle?->getCode())->toBe('23514')
            ->and($class::query()->findOrFail($second->getKey())->parent_id)->toBeNull();
    }
});
