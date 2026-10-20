<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The rerank mark of a new post is written in the transaction that stores the post (forum.mark-rerank, Project): a
 * failure in a later phase of the transaction takes the post and the mark back together, and a failure after the commit
 * leaves both in place.
 */
uses(RefreshDatabase::class);

const FRD_AUTHOR = '25f2b827-1f7f-fa7e-5a33-96421f54155f';

/** Fails in the Record phase, after Persist and Project have written. */
final class FrdFailInRecord implements Stage
{
    public static int $runs = 0;

    public function handle(OperationContext $context): void
    {
        self::$runs++;

        throw new RuntimeException('Record is down.');
    }
}

/** Fails after the commit. */
final class FrdFailAfterCommit implements Stage
{
    public static int $runs = 0;

    public function handle(OperationContext $context): void
    {
        self::$runs++;

        throw new RuntimeException('After-commit work is down.');
    }
}

function frdActor(string $id): Actor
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

            return $id === null || $id === '' ? null : frdActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return frdActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    FrdFailInRecord::$runs = 0;
    FrdFailAfterCommit::$runs = 0;
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Opens a topic over HTTP and returns its channel id; the mark the opening left is cleared. */
function frdOpenTopic(): string
{
    $created = test()->postJson(route('chatom.forum.topics.store'), ['title' => 'Durable rerank', 'body' => 'first post'], ['X-Chatom-Actor' => FRD_AUTHOR])->assertCreated();
    $channelId = (string) $created->json('data.channel_id');
    frdClearMark($channelId);

    return $channelId;
}

function frdClearMark(string $channelId): void
{
    ForumTopic::query()->whereKey($channelId)->update(['needs_rerank' => false]);
}

function frdMarked(string $channelId): bool
{
    return (bool) ForumTopic::query()->findOrFail($channelId)->needs_rerank;
}

function frdSend(string $channelId, string $body): void
{
    // The forum_topic type carries a slow-mode floor: each further post comes after it.
    Carbon::setTestNow(now()->addSeconds(10));
    app(Messages::class)->send(SendMessage::text(ChannelId::from($channelId), ActorRef::of('user', FRD_AUTHOR), $body, SpaceId::from('forum')));
}

it('marks the topic for rerank when a topic is opened', function (): void {
    $created = test()->postJson(route('chatom.forum.topics.store'), ['title' => 'Marked on open', 'body' => 'first post'], ['X-Chatom-Actor' => FRD_AUTHOR])->assertCreated();

    expect(frdMarked((string) $created->json('data.channel_id')))->toBeTrue();
});

it('marks the topic in the transaction that stores the post', function (): void {
    $channelId = frdOpenTopic();
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('forum'));
    $beforeCommit = null;

    // The outer transaction holds back everything that runs after the commit of the send: what is visible in it is
    // what the send wrote itself.
    $connection->transaction(function () use ($channelId, &$beforeCommit): void {
        frdSend($channelId, 'a reply');
        $beforeCommit = frdMarked($channelId);
    });

    expect($beforeCommit)->toBeTrue()
        ->and(frdMarked($channelId))->toBeTrue();
});

it('takes the mark back with the post when a Record stage fails after Persist', function (): void {
    $channelId = frdOpenTopic();
    $posts = ForumMessage::query()->where('channel_id', $channelId)->count();
    PipelineTesting::stage(app(), StageDefinition::make('test.fail-in-record')->for('message.send')->in(Phase::Record)
        ->effects(Effects::Db)->onlyFor(channelType: ForumPlugin::TYPE)->handledBy(FrdFailInRecord::class));

    expect(fn () => frdSend($channelId, 'rolled back'))->toThrow(RuntimeException::class, 'Record is down.');

    expect(FrdFailInRecord::$runs)->toBe(1)
        ->and(ForumMessage::query()->where('channel_id', $channelId)->count())->toBe($posts)
        ->and(frdMarked($channelId))->toBeFalse();
});

it('keeps the post and the mark when an AfterCommit stage fails', function (): void {
    $channelId = frdOpenTopic();
    $posts = ForumMessage::query()->where('channel_id', $channelId)->count();
    PipelineTesting::stage(app(), StageDefinition::make('test.fail-after-commit')->for('message.send')->in(Phase::AfterCommit)
        ->effects(Effects::External)->onlyFor(channelType: ForumPlugin::TYPE)->handledBy(FrdFailAfterCommit::class));

    frdSend($channelId, 'committed');

    expect(FrdFailAfterCommit::$runs)->toBe(1)
        ->and(ForumMessage::query()->where('channel_id', $channelId)->count())->toBe($posts + 1)
        ->and(frdMarked($channelId))->toBeTrue();
});
