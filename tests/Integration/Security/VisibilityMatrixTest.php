<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMention;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Models\ForumReaction;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Models\Reaction;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The visibility oracle matrix (D18): every reader-facing route × the status of one target message (visible, hidden,
 * pending, deleted) × the reader (its author, a member, a moderator of the channel, an outsider). A reader that
 * MessageVisibility does not show the target gets exactly the answer it would get if the target had never existed:
 * the response with the target in place equals, byte for byte, the response after the target and every row naming it
 * (reactions, pins, mentions, flags, votes, search documents, topic pointers) are removed and the scores recomputed.
 * So no id, body, counter, pointer, rank, facet or 404-versus-403 tells it apart. A reader that is shown the target
 * gets a different answer. A route reaching a message that is not in this matrix fails the registry check.
 *
 * Documented exceptions, asserted on their own below: recovery returns a withheld or deleted row as a content-free
 * tombstone (its place in the stream, by protocol), and reply_to_id/parent_id stay structural.
 */
uses(RefreshDatabase::class);

// The node fixture's table is DDL: on MySQL it outlives the test transaction, so it is dropped after each test.
afterEach(function (): void {
    if (Schema::hasTable((new CounterExtension)->getTable())) {
        CounterExtensionFixture::uninstall();
    }
});

const MATRIX_AUTHOR = '1a1a1a1a-0000-7000-8000-00000000000a';
const MATRIX_MEMBER = '2b2b2b2b-0000-7000-8000-00000000000b';
const MATRIX_MODERATOR = '3c3c3c3c-0000-7000-8000-00000000000c';
const MATRIX_OUTSIDER = '4d4d4d4d-0000-7000-8000-00000000000d';
const MATRIX_CANARY = 'matrixcanary';
const MATRIX_TERM = 'matrixneedle';
const MATRIX_NODE = 'matrix-counter';
const MATRIX_VIEWERS = ['author' => MATRIX_AUTHOR, 'member' => MATRIX_MEMBER, 'moderator' => MATRIX_MODERATOR, 'outsider' => MATRIX_OUTSIDER];

beforeEach(function (): void {
    $provider = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : visibilityMatrixActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return visibilityMatrixActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$provider::class]);
    app()->instance($provider::class, $provider);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $this->freezeTime();
});

function visibilityMatrixActor(string $id): Actor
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
            return 'Matrix '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A private channel of $space: an opening post by the moderator, the target by the author (it mentions the member,
 * carries the member's reaction, a pin in the default space, and in the forum the accepted answer of the topic, an
 * open flag, an up-vote and a search document), and a later post by the member, who has read up to the opening post.
 *
 * @return array{space: string, channel: string, target: string, slug: string|null, flag: string|null}
 */
function visibilityMatrixWorld(string $space, string $status): array
{
    $forum = $space === 'forum';

    if (! $forum) {
        // Schema change before any row: on MySQL DDL ends the test transaction.
        CounterExtensionFixture::install();
    }

    $channelClass = $forum ? ForumChannel::class : Channel::class;
    $memberClass = $forum ? ForumMember::class : ChannelMember::class;
    $messageClass = $forum ? ForumMessage::class : Message::class;
    $channel = $channelClass::query()->create(['type' => $forum ? 'forum_topic' : 'messaging', 'created_by_type' => 'user', 'created_by_id' => MATRIX_MODERATOR]);

    foreach ([MATRIX_MODERATOR => MemberRole::Moderator, MATRIX_AUTHOR => MemberRole::Member, MATRIX_MEMBER => MemberRole::Member] as $actor => $role) {
        $memberClass::query()->create([
            'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $actor, 'channel_role' => $role,
            'joined_at' => now(), 'notifications' => true, 'last_read_position' => $actor === MATRIX_MEMBER ? 1 : null,
        ]);
    }

    $post = static fn (string $sender, int $position, string $body): Message => $messageClass::query()->create([
        'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $sender,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => $body,
        'silent' => false, 'position' => $position, 'position_source' => 'commit',
    ]);
    $opening = $post(MATRIX_MODERATOR, 1, 'opening '.MATRIX_TERM);
    $target = $post(MATRIX_AUTHOR, 2, MATRIX_CANARY.' '.MATRIX_TERM.' @member');

    if (! $forum) {
        // A real interactive node with its child row, so a node action on a shown target succeeds and a refused one
        // is refused for the target's status, not for a missing node.
        $target->forceFill(['content' => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => MATRIX_CANARY.' '.MATRIX_TERM.' @member']]],
            ['type' => 'extension', 'attrs' => ['ext' => CounterExtensionFixture::SLUG, 'instanceId' => MATRIX_NODE, 'version' => 1, 'fallbackText' => '[counter]', 'data' => ['label' => 'Votes', 'count' => 0]]],
        ]]])->save();
        CounterExtension::query()->create(['message_id' => $target->getKey(), 'instance_id' => MATRIX_NODE, 'version' => 1, 'data' => ['label' => 'Votes', 'count' => 0]]);
    }
    $later = $post(MATRIX_MEMBER, 3, 'later '.MATRIX_TERM);
    $channel->forceFill(['last_message_id' => $later->getKey(), 'last_message_at' => now()])->save();

    ($forum ? ForumMention::class : Mention::class)::query()->create(['message_id' => $target->getKey(), 'actor_type' => 'user', 'actor_id' => MATRIX_MEMBER, 'created_at' => now()]);
    ($forum ? ForumReaction::class : Reaction::class)::query()->create(['message_id' => $target->getKey(), 'actor_type' => 'user', 'actor_id' => MATRIX_MEMBER, 'emoji' => '👍']);
    $slug = null;
    $flag = null;

    if ($forum) {
        ForumTopic::query()->create([
            'channel_id' => $channel->getKey(), 'slug' => 'matrix-topic', 'forum_mode' => 'flat',
            'first_message_id' => $opening->getKey(),
            'accepted_message_id' => $target->getKey(), 'accepted_at' => now(), 'accepted_by_member_type' => 'user', 'accepted_by_member_id' => MATRIX_MODERATOR,
            'hot_score' => 0, 'top_score' => 0, 'hot_rank_key' => ForumRankKey::zero(), 'top_rank_key' => ForumRankKey::zero(),
        ]);
        $flag = (string) ForumFlag::query()->create(['message_id' => $target->getKey(), 'flagger_member_type' => 'user', 'flagger_member_id' => MATRIX_MEMBER, 'reason' => 'Fixture'])->getKey();
        ForumMessageVote::query()->create(['message_id' => $target->getKey(), 'member_type' => 'user', 'member_id' => MATRIX_MEMBER, 'vote' => ForumMessageVote::UP]);
        ForumMessageVoteStat::query()->create(['message_id' => $target->getKey(), 'up_count' => 1, 'down_count' => 0, 'score' => 1, 'wilson' => 0.2, 'needs_rerank' => false]);
        ForumTopicUserState::query()->create(['channel_id' => $channel->getKey(), 'member_type' => 'user', 'member_id' => MATRIX_MEMBER, 'last_seen_post_number' => 1, 'last_read_at' => now()]);

        foreach ([$opening, $target, $later] as $message) {
            ForumSearchDocument::query()->create([
                'message_id' => $message->getKey(), 'channel_id' => $channel->getKey(),
                'author_type' => 'user', 'author_id' => $message->sender_id, 'body_text' => $message->body, 'created_at' => now(),
            ]);
        }

        $slug = 'matrix-topic';
    } else {
        Pin::query()->create(['channel_id' => $channel->getKey(), 'message_id' => $target->getKey(), 'pinned_by_type' => 'user', 'pinned_by_id' => MATRIX_MODERATOR, 'pinned_at' => now()]);
    }

    match ($status) {
        'visible' => null,
        'hidden' => $target->forceFill(['status' => MessageStatus::Hidden])->save(),
        'pending' => $target->forceFill(['status' => MessageStatus::Pending])->save(),
        'deleted' => $target->forceFill(['deleted_at' => now()])->save(),
    };

    $world = ['space' => $space, 'channel' => (string) $channel->getKey(), 'target' => (string) $target->getKey(), 'slug' => $slug, 'flag' => $flag];
    visibilityMatrixRescore($world);

    return $world;
}

/** Recompute the stored topic scores, as a hide, restore or delete does in its own operation (the world writes the status directly). */
function visibilityMatrixRescore(array $world): void
{
    if ($world['space'] === 'forum') {
        app(RecomputeTopicScoresService::class)->recompute(ForumTopic::query()->whereKey($world['channel'])->get());
    }
}

/** Remove the target and every row naming it: the world in which it never existed. */
function visibilityMatrixRemoveTarget(array $world): void
{
    $id = $world['target'];

    if ($world['space'] === 'forum') {
        foreach ([ForumMention::class, ForumReaction::class, ForumFlag::class, ForumMessageVote::class, ForumMessageVoteStat::class, ForumSearchDocument::class] as $class) {
            $class::query()->where('message_id', $id)->delete();
        }

        ForumTopic::query()->whereKey($world['channel'])->update(['accepted_message_id' => null, 'accepted_at' => null, 'accepted_by_member_type' => null, 'accepted_by_member_id' => null]);
        ForumMessage::query()->withTrashed()->whereKey($id)->forceDelete();
    } else {
        foreach ([Mention::class, Reaction::class, Pin::class] as $class) {
            $class::query()->where('message_id', $id)->delete();
        }

        Message::query()->withTrashed()->whereKey($id)->forceDelete();
    }

    visibilityMatrixRescore($world);
}

/**
 * The reader-facing routes that reach a message, keyed by route name: the request, the spaces it is asked in,
 * whether a moderator of the channel is shown a withheld target there (a moderation surface), and the spaces where
 * some reader it is shown to must get a different answer than without it (by default every space it is asked in; a
 * channel read carries nothing of a message, and the database search driver scans the default space only).
 *
 * A write route marked `succeeds` must answer a shown reader with a success in the visible world, so its refusals of
 * a withheld target are refusals for the target's status (not for a missing node or an invalid request).
 *
 * @return array<string, array{call: Closure(array, string): TestResponse, spaces: list<string>, moderation: bool, reflects?: list<string>, succeeds?: bool}>
 */
function visibilityMatrixRoutes(): array
{
    $both = ['default', 'forum'];
    $ask = static fn (string $method, string $route, array $parameters, array $body = []): Closure => static fn (array $w, string $actor): TestResponse => test()->json(
        $method,
        route('chatom.'.$route, [...array_map(static fn (string $value): string => $w[$value] ?? $value, $parameters), 'space' => $w['space']]),
        array_map(static fn (mixed $value): mixed => is_string($value) && isset($w[$value]) ? $w[$value] : $value, $body),
        ['X-Chatom-Actor' => $actor],
    );

    return [
        'channels.index' => ['call' => $ask('GET', 'channels.index', []), 'spaces' => $both, 'moderation' => false, 'reflects' => []],
        'channels.show' => ['call' => $ask('GET', 'channels.show', ['channel' => 'channel']), 'spaces' => $both, 'moderation' => false, 'reflects' => []],
        'messages.index' => ['call' => $ask('GET', 'messages.index', ['channel' => 'channel']), 'spaces' => $both, 'moderation' => false],
        'messages.show' => ['call' => $ask('GET', 'messages.show', ['message' => 'target']), 'spaces' => $both, 'moderation' => false],
        'messages.update' => ['call' => $ask('PATCH', 'messages.update', ['message' => 'target'], ['body' => 'edited', 'revision' => 1]), 'spaces' => $both, 'moderation' => false],
        'messages.destroy' => ['call' => $ask('DELETE', 'messages.destroy', ['message' => 'target'], ['revision' => 1, 'scope' => 'everyone']), 'spaces' => $both, 'moderation' => false],
        'channels.recovery' => ['call' => $ask('GET', 'channels.recovery', ['channel' => 'channel']), 'spaces' => $both, 'moderation' => false],
        'mentions.index' => ['call' => $ask('GET', 'mentions.index', []), 'spaces' => $both, 'moderation' => false],
        'reactions.store' => ['call' => $ask('POST', 'reactions.store', ['message' => 'target'], ['emoji' => '🎉']), 'spaces' => $both, 'moderation' => false],
        'reactions.destroy' => ['call' => $ask('DELETE', 'reactions.destroy', ['message' => 'target'], ['emoji' => '👍']), 'spaces' => $both, 'moderation' => false],
        'nodes.actions' => ['call' => $ask('POST', 'nodes.actions', ['message' => 'target', 'instance' => MATRIX_NODE], ['action_id' => 'increment', 'idempotency_key' => 'k-1']), 'spaces' => ['default'], 'moderation' => false, 'succeeds' => true],
        'pins.store' => ['call' => $ask('POST', 'pins.store', ['message' => 'target']), 'spaces' => ['default'], 'moderation' => false],
        'pins.destroy' => ['call' => $ask('DELETE', 'pins.destroy', ['message' => 'target']), 'spaces' => ['default'], 'moderation' => false],
        'channels.pins' => ['call' => $ask('GET', 'channels.pins', ['channel' => 'channel']), 'spaces' => ['default'], 'moderation' => false],
        'reads.store' => ['call' => $ask('POST', 'reads.store', ['channel' => 'channel'], ['up_to' => 'target']), 'spaces' => $both, 'moderation' => false],
        'reads.unread' => ['call' => $ask('GET', 'reads.unread', ['channel' => 'channel']), 'spaces' => $both, 'moderation' => false],
        'channels.search' => ['call' => $ask('GET', 'channels.search', ['channel' => 'channel', 'q' => MATRIX_TERM]), 'spaces' => $both, 'moderation' => false, 'reflects' => ['default']],
        'forum.topics.index' => ['call' => $ask('GET', 'forum.topics.index', []), 'spaces' => ['forum'], 'moderation' => true],
        'forum.topics.show' => ['call' => $ask('GET', 'forum.topics.show', ['slug' => 'slug']), 'spaces' => ['forum'], 'moderation' => true],
        'forum.search' => ['call' => $ask('GET', 'forum.search', ['q' => MATRIX_TERM]), 'spaces' => ['forum'], 'moderation' => false],
        'forum.search solved' => ['call' => $ask('GET', 'forum.search', ['q' => MATRIX_TERM, 'solved' => '1']), 'spaces' => ['forum'], 'moderation' => false],
        'forum.topics.accept' => ['call' => $ask('POST', 'forum.topics.accept', ['slug' => 'slug'], ['message_id' => 'target']), 'spaces' => ['forum'], 'moderation' => false],
        'forum.topics.read' => ['call' => $ask('POST', 'forum.topics.read', ['slug' => 'slug'], ['message_id' => 'target']), 'spaces' => ['forum'], 'moderation' => false],
        'forum.messages.vote' => ['call' => $ask('POST', 'forum.messages.vote', ['id' => 'target'], ['value' => 1]), 'spaces' => ['forum'], 'moderation' => false],
        'forum.messages.flag' => ['call' => $ask('POST', 'forum.messages.flag', ['id' => 'target'], ['reason' => 'Report']), 'spaces' => ['forum'], 'moderation' => true],
        'forum.messages.hide' => ['call' => $ask('POST', 'forum.messages.hide', ['id' => 'target'], ['revision' => 1]), 'spaces' => ['forum'], 'moderation' => true],
        'forum.messages.restore' => ['call' => $ask('POST', 'forum.messages.restore', ['id' => 'target'], ['revision' => 1]), 'spaces' => ['forum'], 'moderation' => true],
        'forum.topics.flags' => ['call' => $ask('GET', 'forum.topics.flags', ['slug' => 'slug']), 'spaces' => ['forum'], 'moderation' => true],
        'forum.flags.resolve' => ['call' => $ask('POST', 'forum.flags.resolve', ['id' => 'flag']), 'spaces' => ['forum'], 'moderation' => true],
    ];
}

/**
 * The chatom routes that reach no message (channel and membership writes, presence, taxonomy, topic creation,
 * subscriptions), each with the reason. With visibilityMatrixRoutes() it must name every registered chatom route.
 *
 * @return array<string, string>
 */
function visibilityMatrixRoutesWithoutMessages(): array
{
    return [
        'channels.store' => 'creates a channel',
        'channels.update' => 'channel write; names no message',
        'channels.destroy' => 'channel write; names no message',
        'channels.archive' => 'channel write; names no message',
        'channels.unarchive' => 'channel write; names no message',
        'channels.members.store' => 'membership write; names no message',
        'channels.members.destroy' => 'membership write; names no message',
        'messages.store' => 'sends a new message; stored reply_to_id/parent_id are structural, a new one must name a shown target (asserted below, D19)',
        'channels.attachments' => 'uploads into a channel; names no message',
        'presence.heartbeat' => 'presence; names no message',
        'presence.online' => 'presence of members; names no message',
        'typing.start' => 'typing signal; names no message',
        'typing.stop' => 'typing signal; names no message',
        'forum.categories.index' => 'taxonomy; names no message',
        'forum.tags.index' => 'taxonomy; names no message',
        'forum.topics.store' => 'creates a topic and its opening post',
        'forum.subscriptions.index' => 'topic subscriptions; names no message',
        'forum.subscriptions.store' => 'topic subscription write; names no message',
        'forum.subscriptions.update' => 'topic subscription write; names no message',
        'forum.subscriptions.destroy' => 'topic subscription write; names no message',
    ];
}

/** @return array{status: int, body: mixed, raw: string} */
function visibilityMatrixAsk(Closure $call, array $world, string $actor): array
{
    DB::beginTransaction();

    try {
        $response = $call($world, $actor);
        $raw = (string) $response->getContent();
        $body = $raw === '' ? null : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return ['status' => $response->getStatusCode(), 'body' => visibilityMatrixWithoutVolatile($body), 'raw' => $raw];
    } finally {
        DB::rollBack();
    }
}

function visibilityMatrixWithoutVolatile(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    unset($value['request_id'], $value['trace_id']);

    return array_map(visibilityMatrixWithoutVolatile(...), $value);
}

/**
 * Recovery returns every row of the stream, a withheld or deleted one as a tombstone: drop the tombstone of the target
 * after checking it carries nothing beyond its place in the stream.
 */
function visibilityMatrixWithoutTombstone(string $route, array $answer, string $target): array
{
    if ($route !== 'channels.recovery' || ! is_array($answer['body']['messages'] ?? null)) {
        return $answer;
    }

    $answer['body']['messages'] = array_values(array_filter($answer['body']['messages'], static function (array $row) use ($target): bool {
        if ($row['id'] !== $target) {
            return true;
        }

        expect($row['visible'])->toBeFalse()
            ->and([$row['body'], $row['content'], $row['extra_data'], $row['client_message_id']])->toBe([null, null, null, null]);

        return false;
    }));
    unset($answer['raw']);

    return $answer;
}

/** Whether MessageVisibility shows the target in $status to $viewer on a route. */
function visibilityMatrixShown(string $status, string $viewer, bool $moderation): bool
{
    return match ($status) {
        'visible' => $viewer !== 'outsider',
        'hidden', 'pending' => $viewer === 'moderator' && $moderation,
        default => false,
    };
}

/** @return iterable<string, array{0: string, 1: string, 2: string}> */
function visibilityMatrixCases(): iterable
{
    foreach (visibilityMatrixRoutes() as $route => $definition) {
        foreach ($definition['spaces'] as $space) {
            foreach (['visible', 'hidden', 'pending', 'deleted'] as $status) {
                yield "{$route} in {$space}, {$status}" => [$route, $space, $status];
            }
        }
    }
}

it('answers a reader the target is not shown to exactly as if it never existed', function (string $route, string $space, string $status): void {
    $definition = visibilityMatrixRoutes()[$route];
    $world = visibilityMatrixWorld($space, $status);
    $present = [];
    $absent = [];

    foreach (MATRIX_VIEWERS as $viewer => $actor) {
        $present[$viewer] = visibilityMatrixAsk($definition['call'], $world, $actor);
    }

    visibilityMatrixRemoveTarget($world);

    foreach (MATRIX_VIEWERS as $viewer => $actor) {
        $absent[$viewer] = visibilityMatrixAsk($definition['call'], $world, $actor);
    }

    $reflected = [];

    foreach (MATRIX_VIEWERS as $viewer => $actor) {
        if (visibilityMatrixShown($status, $viewer, $definition['moderation'])) {
            if ([$present[$viewer]['status'], $present[$viewer]['body']] !== [$absent[$viewer]['status'], $absent[$viewer]['body']]) {
                $reflected[] = $viewer;
            }

            continue;
        }

        expect($present[$viewer]['raw'])->not->toContain(MATRIX_CANARY, "{$viewer} reads the body of the {$status} target on {$route}");
        $shown = visibilityMatrixWithoutTombstone($route, $present[$viewer], $world['target']);
        $missing = visibilityMatrixWithoutTombstone($route, $absent[$viewer], $world['target']);
        expect([$shown['status'], $shown['body']])
            ->toBe([$missing['status'], $missing['body']], "{$viewer} tells the {$status} target apart on {$route}");
    }

    if ($status === 'visible' && ($definition['succeeds'] ?? false)) {
        foreach (['author', 'member'] as $viewer) {
            expect($present[$viewer]['status'])->toBeGreaterThanOrEqual(200)->toBeLessThan(300, "{$viewer} cannot {$route} a shown target: {$present[$viewer]['raw']}");
        }
    }

    // Not vacuous: where the route reflects the target, a reader it is shown to sees it.
    $shownTo = array_filter(array_keys(MATRIX_VIEWERS), static fn (string $viewer): bool => visibilityMatrixShown($status, $viewer, $definition['moderation']));

    if ($shownTo !== [] && in_array($space, $definition['reflects'] ?? $definition['spaces'], true)) {
        expect($reflected)->not->toBe([], "no reader shown the {$status} target sees it on {$route}");
    }
})->with(visibilityMatrixCases());

it('covers every registered chatom route, in the matrix or as a route that reaches no message', function (): void {
    $registered = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = $route->getName();

        if (is_string($name) && str_starts_with($name, 'chatom.')) {
            $registered[] = substr($name, strlen('chatom.'));
        }
    }

    $covered = array_merge(
        array_map(static fn (string $key): string => explode(' ', $key)[0], array_keys(visibilityMatrixRoutes())),
        array_keys(visibilityMatrixRoutesWithoutMessages()),
    );
    sort($registered);
    $covered = array_values(array_unique($covered));
    sort($covered);

    expect($registered)->toBe($covered);
});

it('keeps reply_to_id and parent_id structural: a visible reply names a withheld target, which answers like a missing one', function (string $status): void {
    $world = visibilityMatrixWorld('default', $status);
    $reply = Message::query()->create([
        'channel_id' => $world['channel'], 'sender_type' => 'user', 'sender_id' => MATRIX_MEMBER,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'a reply',
        'silent' => false, 'position' => 4, 'position_source' => 'commit',
        'reply_to_id' => $world['target'], 'parent_id' => $world['target'], 'thread_root_id' => $world['target'],
    ]);
    $headers = ['X-Chatom-Actor' => MATRIX_MEMBER];
    $history = test()->getJson(route('chatom.messages.index', ['channel' => $world['channel']]), $headers)->assertOk();
    $row = collect($history->json('data'))->firstWhere('id', (string) $reply->getKey());
    $show = static function (string $id) use ($headers): array {
        $response = test()->getJson(route('chatom.messages.show', ['message' => $id]), $headers);

        return [$response->status(), visibilityMatrixWithoutVolatile(json_decode(str_replace($id, '<id>', (string) $response->getContent()), true))];
    };
    $target = $show($world['target']);

    expect([$row['reply_to_id'], $row['parent_id']])->toBe([$world['target'], $world['target']])
        ->and((string) $history->getContent())->not->toContain(MATRIX_CANARY)
        ->and($target[0])->toBe(404)
        ->and($target)->toBe($show('0192f3a4-5b6c-7d8e-9f01-23456789abcd'));
})->with(['hidden', 'pending', 'deleted']);

it('answers a new reply or parent naming a target the sender is not shown exactly like a missing id (D19)', function (string $status): void {
    $world = visibilityMatrixWorld('default', $status);
    $send = static function (string $actor, string $field, string $target) use ($world): array {
        $response = test()->postJson(route('chatom.messages.store', ['channel' => $world['channel']]), ['body' => 'a reply', $field => $target], ['X-Chatom-Actor' => $actor]);

        return [$response->status(), visibilityMatrixWithoutVolatile(json_decode(str_replace($target, '<id>', (string) $response->getContent()), true))];
    };
    $missing = '0192f3a4-5b6c-7d8e-9f01-23456789abcd';

    foreach ([MATRIX_MEMBER, MATRIX_AUTHOR] as $actor) {
        $answer = $send($actor, 'reply_to_id', $world['target']);

        expect($answer[0])->toBe(422)
            ->and($answer)->toBe($send($actor, 'reply_to_id', $missing))
            ->and(json_encode($answer, JSON_THROW_ON_ERROR))->not->toContain(MATRIX_CANARY);
    }

    // A moderator of the channel is shown a withheld target and may answer it; a deleted one is shown to nobody. The
    // world wrote positions 1-3 by hand: the commit counter continues after them.
    DB::table('chatom_channels')->where('id', $world['channel'])->update(['next_message_position' => 3]);

    expect($send(MATRIX_MODERATOR, 'reply_to_id', $world['target'])[0])->toBe($status === 'deleted' ? 422 : 201);
})->with(['hidden', 'pending', 'deleted']);
