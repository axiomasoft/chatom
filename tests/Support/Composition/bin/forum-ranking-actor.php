<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Internal\Services\RepairService;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Chatom\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$payload = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$case = new class('forum-ranking-worker') extends TestCase
{
    public function boot(): void
    {
        $this->createApplication();
    }
};
$case->boot();
config(['database.connections.testing' => $payload['connection'], 'database.default' => 'testing']);
DB::purge('testing');
ForumPortFixture::configure();
ChatomConfig::set('chatom-forum.connection', 'testing');
$space = SpaceId::from('forum');
$db = app(SpaceTransactions::class)->connection($space);
$driver = $db->getDriverName();
$driver === 'pgsql' ? $db->statement("SET lock_timeout = '10s'") : $db->statement('SET SESSION innodb_lock_wait_timeout = 10');
$identity = $db->selectOne($driver === 'pgsql' ? 'select pg_backend_pid() as id' : 'select connection_id() as id')->id;
$emit = static function (array $value): void {
    echo json_encode($value, JSON_THROW_ON_ERROR)."\n";
    flush();
};
$emit(['session' => $identity]);
$db->beforeExecuting(static function (string $sql) use ($payload, $emit): void {
    if (str_contains(strtolower($sql), 'for update')) {
        foreach (['channel', 'topic', 'score', 'message'] as $kind) {
            if (str_contains($sql, $payload['tables'][$kind])) {
                $emit(['want' => $kind]);

                break;
            }
        }
    }
});
$paused = false;
DB::listen(static function (QueryExecuted $query) use ($payload, $emit, &$paused): void {
    if (! preg_match('/for (?:update|share)|lock in share mode/i', $query->sql)) {
        return;
    }
    foreach (['channel', 'topic', 'score', 'message'] as $kind) {
        if (str_contains($query->sql, $payload['tables'][$kind])) {
            $emit(['locked' => $kind, 'bindings' => $query->bindings]);

            if (($payload['pause'] ?? null) === $kind && ! $paused) {
                $paused = true;

                if (trim((string) fgets(STDIN)) !== 'continue') {
                    throw new RuntimeException('Barrier was not released.');
                }
            }

            break;
        }
    }
});

try {
    if ($payload['old_snapshot'] ?? false) {
        $db->beginTransaction();
        $db->table($payload['tables']['topic'])->first();
        $emit(['snapshot' => true]);

        if (trim((string) fgets(STDIN)) !== 'continue') {
            throw new RuntimeException('Snapshot barrier was not released.');
        }
    }

    if ($payload['action'] === 'rerank') {
        $exit = Artisan::call('chatom:forum:rerank', ['--chunk' => 200]);
        $emit(['command_exit' => $exit, 'output' => Artisan::output()]);
    } elseif ($payload['action'] === 'repair-vote') {
        $repair = app(RepairService::class);
        $actor = ActorRef::of('operator', 'concurrent-repair');
        $scope = new RepairScope('forum', ForumProjection::Vote, [$payload['message']], $actor);
        $digest = $repair->dryRun($scope)->digest;
        $result = $repair->apply(new RepairScope('forum', ForumProjection::Vote, [$payload['message']], $actor, expectedDigest: $digest));

        if ($result->outcome !== RepairOutcome::Applied) {
            throw new RuntimeException('Vote repair refused: '.$result->reason);
        }
    } else {
        $actor = new TestActor($payload['actor'] ?? ForumPortFixture::OWNER);
        $channel = app(ChannelSnapshotReader::class)->find($space, ChannelId::from($payload['channel']));
        $message = app(MessageSnapshotReader::class)->find($space, MessageId::from($payload['message']));
        match ($payload['action']) {
            'send' => app(Messages::class)->send(new SendMessage($channel->id, ActorRef::of('user', ForumPortFixture::OWNER), MessageDocument::fromPlainText('competing send'), space: $space)),
            'vote' => app(ForumOperations::class)->run(ForumPlugin::CAST_VOTE, $actor, new CastVoteCommand($message, $channel, $actor, $payload['vote'] ?? 1)),
            'accept' => app(ForumOperations::class)->run(ForumPlugin::ACCEPT_ANSWER, $actor, new AcceptAnswerCommand(ForumTopic::query()->findOrFail($payload['channel']), $channel, $payload['message'], $actor)),
            'hide' => app(ForumOperations::class)->run(ForumPlugin::HIDE_POST, $actor, new HidePostCommand($message, $channel, $actor, $message->revision)),
            'restore' => app(ForumOperations::class)->run(ForumPlugin::RESTORE_POST, $actor, new RestorePostCommand($message, $channel, $actor, $message->revision)),
        };
    }

    if ($payload['old_snapshot'] ?? false) {
        $db->commit();
    }
    $emit(['done' => true]);
} catch (Throwable $error) {
    if ($db->transactionLevel() > 0) {
        $db->rollBack(0);
    }
    fwrite(STDERR, $error::class.': '.$error->getMessage());
    exit(1);
}
