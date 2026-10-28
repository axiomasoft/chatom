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
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Models\Reaction;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * Visibility before ability (O1.6, D7): a private channel — and every message, pin, reaction, node, read state,
 * presence and search result inside it — answers an actor who may not see it exactly like a resource that does not
 * exist: the same 404 and the same Problem Details body (the requested id aside), also when the same id names a
 * channel of another space the actor does see. A visible channel whose action the actor lacks stays 403.
 */
uses(RefreshDatabase::class);

const ORACLE_ALICE = '0b8c4f2e-6a1d-7c35-9e47-1f2a3b4c5d6e';
const ORACLE_MALLORY = 'e6d5c4b3-a2f1-7e90-8d7c-6b5a4f3e2d1c';
const ORACLE_MISSING = '0192f3a4-5b6c-7d8e-9f01-23456789abcd';

beforeEach(function (): void {
    $provider = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : oracleActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return oracleActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$provider::class]);
    app()->instance($provider::class, $provider);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function oracleActor(string $id): Actor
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
            return 'Oracle '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function oracleSeat(Channel $channel, string $actor, MemberRole $role, string $class = ChannelMember::class): void
{
    $class::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

/**
 * Alice's private messaging channel with one message; Mallory holds no seat in it, but owns a forum-space channel
 * with the same id, so a space selector or a cross-space id lookup must not reveal Alice's channel either.
 *
 * @return array{channel: Channel, message: Message}
 */
function oracleWorld(): array
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => ORACLE_ALICE]);
    oracleSeat($channel, ORACLE_ALICE, MemberRole::Owner);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => ORACLE_ALICE,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent,
        'body' => 'private', 'silent' => false, 'position' => 1, 'position_source' => 'commit',
    ]);
    $twin = ForumChannel::query()->create(['id' => $channel->getKey(), 'type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => ORACLE_MALLORY]);
    oracleSeat($twin, ORACLE_MALLORY, MemberRole::Owner, ForumMember::class);

    return compact('channel', 'message');
}

/**
 * Every channel- or message-addressed endpoint: [method, route, the route parameter key, body].
 *
 * @return array<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>}>
 */
function oracleEndpoints(): array
{
    return [
        'channel show' => ['GET', 'channels.show', 'channel', []],
        'channel update' => ['PATCH', 'channels.update', 'channel', ['name' => 'x', 'revision' => 1]],
        'channel delete' => ['DELETE', 'channels.destroy', 'channel', ['revision' => 1]],
        'channel archive' => ['POST', 'channels.archive', 'channel', ['revision' => 1]],
        'channel unarchive' => ['POST', 'channels.unarchive', 'channel', ['revision' => 1]],
        'member add' => ['POST', 'channels.members.store', 'channel', ['user_id' => ORACLE_MALLORY]],
        'member remove' => ['DELETE', 'channels.members.destroy', 'channel', []],
        'history' => ['GET', 'messages.index', 'channel', []],
        'send' => ['POST', 'messages.store', 'channel', ['body' => 'hello']],
        'recovery' => ['GET', 'channels.recovery', 'channel', []],
        'pins of channel' => ['GET', 'channels.pins', 'channel', []],
        'mark read' => ['POST', 'reads.store', 'channel', []],
        'unread' => ['GET', 'reads.unread', 'channel', []],
        'typing start' => ['POST', 'typing.start', 'channel', []],
        'typing stop' => ['POST', 'typing.stop', 'channel', []],
        'online' => ['GET', 'presence.online', 'channel', []],
        'search' => ['GET', 'channels.search', 'channel', ['q' => 'private']],
        'message show' => ['GET', 'messages.show', 'message', []],
        'message edit' => ['PATCH', 'messages.update', 'message', ['body' => 'edited', 'revision' => 1]],
        'message delete' => ['DELETE', 'messages.destroy', 'message', ['revision' => 1, 'scope' => 'everyone']],
        'reaction add' => ['POST', 'reactions.store', 'message', ['emoji' => '👍']],
        'reaction remove' => ['DELETE', 'reactions.destroy', 'message', ['emoji' => '👍']],
        'pin' => ['POST', 'pins.store', 'message', []],
        'unpin' => ['DELETE', 'pins.destroy', 'message', []],
        'node action' => ['POST', 'nodes.actions', 'message', ['action_id' => 'vote', 'idempotency_key' => 'k-1']],
    ];
}

function oracleCall(string $method, string $route, string $key, string $id, array $body, array $query = []): TestResponse
{
    $parameters = [$key => $id, ...$query];

    if ($route === 'channels.members.destroy') {
        $parameters['member'] = ORACLE_ALICE;
    }

    if ($route === 'nodes.actions') {
        $parameters['instance'] = 'poll-1';
    }

    return test()->json($method, route('chatom.'.$route, $parameters), $body, ['X-Chatom-Actor' => ORACLE_MALLORY]);
}

/** A missing channel answers 404, except recovery: its protocol answers 200 `clear`, reason not_found. */
function oracleMissingStatus(string $route): int
{
    return $route === 'channels.recovery' ? 200 : 404;
}

/** The response with the requested id masked, so two answers about different ids compare byte for byte. */
function oracleShape(TestResponse $response, string $id): array
{
    $json = json_decode(str_replace($id, '<id>', (string) $response->getContent()), true, 512, JSON_THROW_ON_ERROR);
    unset($json['request_id'], $json['trace_id']);

    return ['status' => $response->getStatusCode(), 'body' => $json];
}

it('answers an invisible resource exactly like a missing one', function (string $method, string $route, string $key, array $body): void {
    $world = oracleWorld();
    $id = (string) $world[$key]->getKey();

    $invisible = oracleShape(oracleCall($method, $route, $key, $id, $body), $id);
    $missing = oracleShape(oracleCall($method, $route, $key, ORACLE_MISSING, $body), ORACLE_MISSING);

    expect($invisible['status'])->toBe(oracleMissingStatus($route))
        ->and($invisible)->toBe($missing);
})->with(oracleEndpoints());

it('does not reveal a private channel through a channel of the same id in another space', function (string $method, string $route, string $key, array $body): void {
    $world = oracleWorld();
    $id = (string) $world[$key]->getKey();

    $invisible = oracleShape(oracleCall($method, $route, $key, $id, $body), $id);
    $selected = oracleShape(oracleCall($method, $route, $key, $id, $body, ['space' => 'default']), $id);
    $missing = oracleShape(oracleCall($method, $route, $key, ORACLE_MISSING, $body, ['space' => 'default']), ORACLE_MISSING);

    expect($invisible['status'])->toBe(oracleMissingStatus($route))
        ->and($selected)->toBe($missing)
        ->and($invisible['body']['code'] ?? $invisible['body']['reason'])->toBe($missing['body']['code'] ?? $missing['body']['reason']);
})->with(array_filter(oracleEndpoints(), static fn (array $endpoint): bool => $endpoint[2] === 'channel'));

it('answers an upload to an invisible channel exactly like one to a missing channel, storing nothing', function (): void {
    Storage::fake('local');
    $world = oracleWorld();
    $id = (string) $world['channel']->getKey();
    $upload = static fn (string $channel, array $query = []): TestResponse => test()->post(
        route('chatom.channels.attachments', ['channel' => $channel, ...$query]),
        ['file' => UploadedFile::fake()->create('secret.txt', 1, 'text/plain')],
        ['X-Chatom-Actor' => ORACLE_MALLORY, 'Accept' => 'application/json'],
    );

    $invisible = oracleShape($upload($id), $id);

    expect($invisible['status'])->toBe(404)
        ->and($invisible)->toBe(oracleShape($upload(ORACLE_MISSING), ORACLE_MISSING))
        ->and(oracleShape($upload($id, ['space' => 'default']), $id))->toBe(oracleShape($upload(ORACLE_MISSING, ['space' => 'default']), ORACLE_MISSING))
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('answers a pending or hidden message to its own author in its channel exactly like a missing one', function (string $method, string $route, string $key, array $body, MessageStatus $status): void {
    $world = oracleWorld();
    oracleSeat($world['channel'], ORACLE_MALLORY, MemberRole::Owner);
    $world['message']->forceFill(['sender_id' => ORACLE_MALLORY, 'status' => $status])->save();
    $id = (string) $world['message']->getKey();

    $withheld = oracleShape(oracleCall($method, $route, $key, $id, $body), $id);

    expect($withheld['status'])->toBe(404)
        ->and($withheld)->toBe(oracleShape(oracleCall($method, $route, $key, ORACLE_MISSING, $body), ORACLE_MISSING))
        ->and(Reaction::query()->count() + Pin::query()->count())->toBe(0)
        ->and($world['message']->fresh()?->body)->toBe('private');
})->with(array_filter(oracleEndpoints(), static fn (array $endpoint): bool => $endpoint[2] === 'message'))
    ->with(['hidden' => [MessageStatus::Hidden], 'pending' => [MessageStatus::Pending]]);

it('keeps 403 for a visible channel whose action the actor lacks', function (string $method, string $route, array $body): void {
    $world = oracleWorld();
    oracleSeat($world['channel'], ORACLE_MALLORY, MemberRole::Member);

    expect(oracleCall($method, $route, 'channel', (string) $world['channel']->getKey(), $body)->getStatusCode())->toBe(403);
})->with([
    'update' => ['PATCH', 'channels.update', ['name' => 'x', 'revision' => 1]],
    'archive' => ['POST', 'channels.archive', ['revision' => 1]],
    'delete' => ['DELETE', 'channels.destroy', ['revision' => 1]],
]);

/**
 * Alice's forum topic with one post and one open flag; Mallory holds no seat.
 *
 * @return array{slug: string, id: string, flag: string}
 */
function oracleForum(): array
{
    $channel = ForumChannel::query()->create(['type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => ORACLE_ALICE]);
    oracleSeat($channel, ORACLE_ALICE, MemberRole::Owner, ForumMember::class);
    $post = ForumMessage::query()->create([
        'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => ORACLE_ALICE,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'private post',
    ]);
    ForumTopic::query()->create([
        'channel_id' => $channel->getKey(), 'slug' => 'private-topic', 'first_message_id' => $post->getKey(), 'forum_mode' => 'flat',
        'hot_score' => 0, 'top_score' => 0, 'hot_rank_key' => ForumRankKey::zero(), 'top_rank_key' => ForumRankKey::zero(),
    ]);
    $flag = ForumFlag::query()->create(['message_id' => $post->getKey(), 'flagger_member_type' => 'user', 'flagger_member_id' => ORACLE_ALICE, 'reason' => 'Fixture']);

    return ['slug' => 'private-topic', 'id' => (string) $post->getKey(), 'flag' => (string) $flag->getKey()];
}

it('answers an invisible forum topic, post or flag exactly like a missing one', function (string $method, string $route, string $key, array $body): void {
    $world = oracleForum();
    $existing = $world[$key];
    $absent = $key === 'slug' ? 'no-such-topic' : ORACLE_MISSING;
    $call = static fn (string $value): TestResponse => test()->json($method, route('chatom.'.$route, [$key === 'slug' ? 'slug' : 'id' => $value, 'space' => 'forum']), $body, ['X-Chatom-Actor' => ORACLE_MALLORY]);

    $invisible = oracleShape($call($existing), $existing);
    $missing = oracleShape($call($absent), $absent);

    expect($invisible['status'])->toBe(404)
        ->and($invisible)->toBe($missing);
})->with([
    'topic show' => ['GET', 'forum.topics.show', 'slug', []],
    'accept answer' => ['POST', 'forum.topics.accept', 'slug', ['message_id' => ORACLE_MISSING]],
    'mark read' => ['POST', 'forum.topics.read', 'slug', ['post_number' => 1]],
    'flag queue' => ['GET', 'forum.topics.flags', 'slug', []],
    'vote' => ['POST', 'forum.messages.vote', 'id', ['value' => 1]],
    'flag' => ['POST', 'forum.messages.flag', 'id', ['reason' => 'Report']],
    'hide' => ['POST', 'forum.messages.hide', 'id', ['revision' => 1]],
    'restore' => ['POST', 'forum.messages.restore', 'id', ['revision' => 1]],
    'resolve flag' => ['POST', 'forum.flags.resolve', 'flag', []],
]);

it('lists no forum topic its viewer may not open', function (): void {
    ['slug' => $slug] = oracleForum();
    $feed = static fn (string $actor): array => array_column(
        test()->getJson(route('chatom.forum.topics.index', ['space' => 'forum']), ['X-Chatom-Actor' => $actor])->assertOk()->json('data'),
        'slug',
    );

    expect($feed(ORACLE_ALICE))->toBe([$slug])
        ->and($feed(ORACLE_MALLORY))->toBe([]);
});

it('answers a pending or hidden post to a member who may not moderate it exactly like a missing one', function (string $method, string $route, string $key, array $body, string $actor, int $expected, MessageStatus $status): void {
    $world = oracleForum();
    $post = ForumMessage::query()->findOrFail($world['id']);
    oracleSeat(ForumChannel::query()->findOrFail($post->channel_id), ORACLE_MALLORY, MemberRole::Member, ForumMember::class);
    $post->forceFill(['status' => $status])->save();
    $call = static fn (string $id): TestResponse => test()->json(
        $method,
        route('chatom.'.$route, [$key => $key === 'slug' ? $world['slug'] : $id, 'space' => 'forum']),
        array_map(static fn (mixed $value): mixed => $value === '<post>' ? $id : $value, $body),
        ['X-Chatom-Actor' => $actor],
    );

    $withheld = oracleShape($call($world['id']), $world['id']);

    expect($withheld['status'])->toBe($expected)
        ->and($withheld)->toBe(oracleShape($call(ORACLE_MISSING), ORACLE_MISSING));
})->with([
    'vote' => ['POST', 'forum.messages.vote', 'id', ['value' => 1], ORACLE_MALLORY, 404],
    'flag' => ['POST', 'forum.messages.flag', 'id', ['reason' => 'Report'], ORACLE_MALLORY, 404],
    'hide' => ['POST', 'forum.messages.hide', 'id', ['revision' => 1], ORACLE_MALLORY, 404],
    'restore' => ['POST', 'forum.messages.restore', 'id', ['revision' => 1], ORACLE_MALLORY, 404],
    'mark read' => ['POST', 'forum.topics.read', 'slug', ['message_id' => '<post>'], ORACLE_MALLORY, 422],
    'accept answer' => ['POST', 'forum.topics.accept', 'slug', ['message_id' => '<post>'], ORACLE_ALICE, 404],
])->with(['hidden' => [MessageStatus::Hidden], 'pending' => [MessageStatus::Pending]]);

it('lets a moderator act on a hidden post: flag, restore', function (): void {
    $world = oracleForum();
    ForumMessage::query()->whereKey($world['id'])->update(['status' => MessageStatus::Hidden->value]);
    $call = static fn (string $route, array $body): TestResponse => test()->postJson(
        route('chatom.'.$route, ['id' => $world['id'], 'space' => 'forum']),
        $body,
        ['X-Chatom-Actor' => ORACLE_ALICE],
    );

    $call('forum.messages.flag', ['reason' => 'Report'])->assertCreated();
    $call('forum.messages.restore', ['revision' => ForumMessage::query()->findOrFail($world['id'])->revision])->assertOk();

    expect(ForumMessage::query()->findOrFail($world['id'])->status)->toBe(MessageStatus::Sent);
});

it('searches a channel of another space in that space only, never in a private channel with the same ids', function (): void {
    ['channel' => $channel, 'message' => $message] = oracleWorld();
    // Mallory's forum twin holds a post with the private message's id as well.
    ForumMessage::query()->create([
        'id' => $message->getKey(), 'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => ORACLE_MALLORY,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'public',
    ]);
    $search = static fn (string $term): array => test()->getJson(
        route('chatom.channels.search', ['channel' => $channel->getKey(), 'space' => 'forum', 'q' => $term]),
        ['X-Chatom-Actor' => ORACLE_MALLORY],
    )->assertOk()->json('data');

    expect($search('private'))->toBe([]);
});

it('marks read in the body selected space and defaults an omitted selector without advancing the twin space', function (): void {
    ['channel' => $channel, 'message' => $message] = oracleWorld();
    $twin = ForumChannel::query()->findOrFail($channel->getKey());
    oracleSeat($twin, ORACLE_ALICE, MemberRole::Member, ForumMember::class);
    ForumMessage::query()->create([
        'id' => $message->getKey(), 'channel_id' => $twin->getKey(),
        'sender_type' => 'user', 'sender_id' => ORACLE_MALLORY,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent,
        'body' => 'forum read target', 'position' => 7, 'position_source' => 'commit',
    ]);
    $seat = static fn (string $model) => $model::query()->where('channel_id', $channel->getKey())->where('actor_id', ORACLE_ALICE);
    $url = route('chatom.reads.store', ['channel' => $channel->getKey()]);
    $headers = ['X-Chatom-Actor' => ORACLE_ALICE];

    $this->postJson($url, ['space' => 'forum', 'up_to' => $message->getKey()], $headers)
        ->assertOk()->assertJsonPath('unread_count', 0);

    expect($seat(ForumMember::class)->value('last_read_position'))->toBe(7)
        ->and($seat(ChannelMember::class)->value('last_read_position'))->toBeNull();

    $this->postJson($url, ['up_to' => $message->getKey()], $headers)
        ->assertOk()->assertJsonPath('unread_count', 0);

    expect($seat(ChannelMember::class)->value('last_read_position'))->toBe(1)
        ->and($seat(ForumMember::class)->value('last_read_position'))->toBe(7);
});

it('answers a forum topic or flag whose channel is deleted exactly like a missing one', function (string $method, string $route, string $key, array $body): void {
    $world = oracleForum();
    ForumChannel::query()->whereKey(ForumTopic::query()->where('slug', $world['slug'])->value('channel_id'))->delete();
    $absent = $key === 'slug' ? 'no-such-topic' : ORACLE_MISSING;
    $call = static fn (string $value): TestResponse => test()->json($method, route('chatom.'.$route, [$key === 'slug' ? 'slug' : 'id' => $value, 'space' => 'forum']), $body, ['X-Chatom-Actor' => ORACLE_ALICE]);

    $deleted = oracleShape($call($world[$key]), $world[$key]);

    expect($deleted['status'])->toBe(404)
        ->and($deleted)->toBe(oracleShape($call($absent), $absent));
})->with([
    'topic show' => ['GET', 'forum.topics.show', 'slug', []],
    'accept answer' => ['POST', 'forum.topics.accept', 'slug', ['message_id' => ORACLE_MISSING]],
    'mark read' => ['POST', 'forum.topics.read', 'slug', ['post_number' => 1]],
    'flag queue' => ['GET', 'forum.topics.flags', 'slug', []],
    'resolve flag' => ['POST', 'forum.flags.resolve', 'flag', []],
]);

it('lists no forum topic and no mention of a deleted channel', function (): void {
    ['slug' => $slug] = oracleForum();
    ['channel' => $channel, 'message' => $message] = oracleWorld();
    Mention::query()->create(['message_id' => $message->getKey(), 'actor_type' => 'user', 'actor_id' => ORACLE_ALICE, 'created_at' => now()]);
    $feed = static fn (): array => array_column(test()->getJson(route('chatom.forum.topics.index', ['space' => 'forum']), ['X-Chatom-Actor' => ORACLE_ALICE])->assertOk()->json('data'), 'slug');
    $inbox = static fn (): array => test()->getJson(route('chatom.mentions.index'), ['X-Chatom-Actor' => ORACLE_ALICE])->assertOk()->json('data');

    expect($feed())->toBe([$slug])->and($inbox())->toHaveCount(1);

    ForumChannel::query()->whereKey(ForumTopic::query()->where('slug', $slug)->value('channel_id'))->delete();
    $channel->delete();

    expect($feed())->toBe([])->and($inbox())->toBe([]);
});

it('renders a mention with the message of its own space, never a private message with the same id', function (): void {
    ['channel' => $channel, 'message' => $message] = oracleWorld();
    // Mallory's forum twin holds a post with the private message's id, and Mallory is mentioned in it.
    ForumMessage::query()->create([
        'id' => $message->getKey(), 'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => ORACLE_MALLORY,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'public',
    ]);
    ForumMention::query()->create(['message_id' => $message->getKey(), 'actor_type' => 'user', 'actor_id' => ORACLE_MALLORY, 'created_at' => now()]);

    $inbox = test()->getJson(route('chatom.mentions.index', ['space' => 'forum']), ['X-Chatom-Actor' => ORACLE_MALLORY])->assertOk();

    expect($inbox->json('data'))->toHaveCount(1)
        ->and((string) $inbox->getContent())->not->toContain('"private"')
        ->and($inbox->json('data.0.message.body'))->toBe('public');
});

it('answers a subscription to a topic whose channel is deleted like one to a missing topic', function (): void {
    ['slug' => $slug] = oracleForum();
    $channelId = (string) ForumTopic::query()->where('slug', $slug)->value('channel_id');
    ForumChannel::query()->whereKey($channelId)->delete();
    $subscribe = static fn (string $target): TestResponse => test()->postJson(
        route('chatom.forum.subscriptions.store', ['space' => 'forum']),
        ['target_type' => 'topic', 'target_id' => $target, 'level' => 'watching'],
        ['X-Chatom-Actor' => ORACLE_ALICE],
    );

    $deleted = oracleShape($subscribe($channelId), $channelId);

    expect($deleted['status'])->toBe(422)
        ->and($deleted)->toBe(oracleShape($subscribe(ORACLE_MISSING), ORACLE_MISSING));
});

it('lists no subscription to a topic its member may no longer open', function (): void {
    ['slug' => $slug] = oracleForum();
    $channelId = (string) ForumTopic::query()->where('slug', $slug)->value('channel_id');
    test()->postJson(route('chatom.forum.subscriptions.store', ['space' => 'forum']), ['target_type' => 'topic', 'target_id' => $channelId, 'level' => 'watching'], ['X-Chatom-Actor' => ORACLE_ALICE])->assertSuccessful();
    $listed = static fn (): array => array_column(test()->getJson(route('chatom.forum.subscriptions.index', ['space' => 'forum']), ['X-Chatom-Actor' => ORACLE_ALICE])->assertOk()->json('data'), 'target_id');

    expect($listed())->toBe([$channelId]);

    ForumChannel::query()->whereKey($channelId)->delete();

    expect($listed())->toBe([]);
});

it('lists polymorphic subscription text without casting unrelated or stale targets to channel keys', function (): void {
    ['slug' => $slug] = oracleForum();
    $channelId = (string) ForumTopic::query()->where('slug', $slug)->value('channel_id');
    $targets = [
        ['topic', $channelId],
        ['category', 'legacy-category-key'],
        ['tag', '42'],
        ['topic', ORACLE_MISSING],
        ['topic', 'stale-non-key'],
    ];

    // The frozen schema stores every target as text and has no target FK; stale rows must also fail closed.
    foreach ($targets as [$type, $id]) {
        ForumSubscription::query()->create([
            'member_type' => 'user', 'member_id' => ORACLE_ALICE,
            'target_type' => $type, 'target_id' => $id, 'level' => 'watching',
        ]);
    }
    ForumSubscription::query()->create([
        'member_type' => 'user', 'member_id' => ORACLE_MALLORY,
        'target_type' => 'tag', 'target_id' => 'other-viewer-only', 'level' => 'watching',
    ]);
    $listed = static fn (): array => array_column(test()->getJson(
        route('chatom.forum.subscriptions.index', ['space' => 'forum']), ['X-Chatom-Actor' => ORACLE_ALICE],
    )->assertOk()->json('data'), 'target_id');

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        expect($listed())->toEqualCanonicalizing([$channelId, 'legacy-category-key', '42']);
        $queries = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains($query['query'], 'chatom_forum_topics'));
        expect($queries)->toHaveCount(1);
        $query = $queries->first();
        // Keep the topic PK usable: only this viewer's canonical topic keys enter an indexed IN lookup.
        expect(strtolower($query['query']))->not->toContain('cast(')
            ->and($query['bindings'])->toContain($channelId, ORACLE_MISSING)
            ->not->toContain('stale-non-key', 'legacy-category-key', '42', 'other-viewer-only');
    } finally {
        DB::disableQueryLog();
    }

    ForumMember::query()->where('channel_id', $channelId)->where('actor_id', ORACLE_ALICE)->update(['left_at' => now()]);

    expect($listed())->toEqualCanonicalizing(['legacy-category-key', '42']);
});
