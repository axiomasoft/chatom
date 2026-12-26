<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Channels\Events\ChannelUpdated;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-1 (forum_topic CRUD) end-to-end against the real registered forum
 * routes (chatom.forum.topics.store / topics.show) on SQLite + Null drivers.
 *
 * Drives the full vertical the slice ships: CreateTopicAction atomically wiring a
 * forum_topic channel + a chatom_forum_topics sidecar row + the FIRST post THROUGH
 * the core MessageService::send pipeline (asserted via the staged Outbox row, not a
 * raw insert), then GET /forum/topics/{slug} returning the topic plus its flat,
 * cursor-paginated post list. The forum_topic typed grant matrix gates create (403
 * without CreateTopic), channel visibility gates reads (404 for a non-member), and
 * the FormRequest rejects an empty payload (422).
 *
 * Actor wiring mirrors HttpAccessLayerTest: a header-driven ActorProvider bound via
 * config('chatom.user.resolver') resolves the acting Actor from X-Chatom-Actor;
 * no header => null actor => the middleware 401s.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function forumActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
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

            return $id === null || $id === '' ? null : forumActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return forumActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports (the default broadcast
    // driver in config is 'echo', not registered here).
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function forumHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function forumUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * The core messages.store URL for posting a reply into the topic's channel. The
 * topic's channel lives on the forum space, so a reply must target that space too;
 * the space selector rides on the request body (space=forum) in the caller.
 */
function chatomMessageUrl(string $channelId): string
{
    return route('chatom.messages.store', ['channel' => $channelId]);
}

/**
 * Post a reply into the topic's channel on the FORUM space (the channel + posts live
 * in forum_channels / forum_messages, never the default tables).
 */
function postForumReply(string $channelId, string $body, string|int $actorId): TestResponse
{
    return test()->postJson(
        chatomMessageUrl($channelId),
        ['body' => $body, 'space' => 'forum'],
        forumHeaders($actorId),
    );
}

/**
 * Open a topic over HTTP as the given actor and return the response.
 */
function openTopic(string|int $actorId, string $title, string $body = 'first post'): TestResponse
{
    return test()->postJson(
        forumUrl('topics.store'),
        ['title' => $title, 'body' => $body],
        forumHeaders($actorId),
    );
}

/**
 * Append a custom pipe to the END of the send pipeline so it runs INSIDE the
 * MessageService::send transaction — which itself runs INSIDE CreateTopicAction's
 * outer transaction. A throw here models the first-post send failing mid-open,
 * so the channel + topic row created earlier in that outer transaction must roll
 * back whole. Mirrors MessagePipelineAtomicityTest::appendSendPipe.
 *
 * @param  class-string<Stage>  $pipe
 */
function appendForumSendPipe(string $pipe): void
{
    DB::listen(static function (QueryExecuted $query): void {
        if (preg_match('/^insert.*chatom_forum_outbox/i', $query->sql) === 1) {
            throw new RuntimeException('first-post send failed after intent staging');
        }
    });
}

/**
 * A pipe that detonates inside the send transaction once the message + outbox
 * rows exist. Appended last so the failure is strictly post-persist — the worst
 * case for atomicity, because the channel and topic row already exist in the
 * surrounding CreateTopicAction transaction when it fires.
 */

// ===========================================================================
// routes — the slice mounts both endpoints under the chatom prefix
// ===========================================================================

it('registers the forum topic routes under the chatom prefix', function (): void {
    expect(route('chatom.forum.topics.store'))->toContain('forum/topics')
        ->and(route('chatom.forum.topics.show', ['slug' => 'x']))->toContain('forum/topics/x');
});

// ===========================================================================
// AC1 — POST atomically creates channel + topic row + FIRST post via send
// ===========================================================================

it('opens a topic: 201 with the topic and its derived slug', function (): void {
    $response = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Release Planning', 'Let us plan the release.');

    $response->assertCreated()
        ->assertJsonStructure(['data' => [
            'channel_id', 'slug', 'first_message_id', 'forum_mode',
            'created_at', 'updated_at',
        ]])
        // slug is derived server-side from the title (never accepted from client)
        ->assertJsonPath('data.slug', 'release-planning')
        ->assertJsonPath('data.forum_mode', 'flat')
        // the created topic carries the first post pointer
        ->assertJsonPath('data.first_message_id', fn (?string $id): bool => $id !== null);
});

it('atomically creates a forum_topic channel, a topic row and the first post', function (): void {
    $response = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Atomic Topic', 'Hello forum');

    $channelId = $response->json('data.channel_id');
    $messageId = $response->json('data.first_message_id');

    // The channel exists in the FORUM space tables (forum_channels), is a forum_topic
    // and carries the title — NOT in the default chatom_channels.
    $channel = ForumChannel::query()->findOrFail($channelId);
    expect($channel->type)->toBe('forum_topic')
        ->and($channel->title)->toBe('Atomic Topic')
        ->and($channel->chatomSpaceId())->toBe('forum');

    // The sidecar topic row exists, shares the channel key and points at the post.
    $topic = ForumTopic::query()->findOrFail($channelId);
    expect((string) $topic->channel_id)->toBe((string) $channelId)
        ->and($topic->slug)->toBe('atomic-topic')
        ->and((string) $topic->first_message_id)->toBe((string) $messageId);

    // The first post exists in the FORUM space messages (forum_messages), sent by the
    // author — and NOT in the default chatom_messages.
    $message = ForumMessage::query()->findOrFail($messageId);
    expect((string) $message->channel_id)->toBe((string) $channelId)
        ->and((string) $message->sender_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->and($message->type)->toBe(MessageType::Regular)
        ->and($message->body)->toBe('Hello forum');

    // Isolation: the rows live in the forum space, NOT the default chatom_* tables.
    expect(ForumMessage::query()->count())->toBe(1)
        ->and(Message::query()->count())->toBe(0)
        ->and(Channel::query()->count())->toBe(0);
});

it('seats the topic author as Owner on the new channel', function (): void {
    $response = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Owner Seat');

    $channelId = $response->json('data.channel_id');

    expect(
        ForumMember::query()
            ->where('channel_id', $channelId)
            ->where('actor_id', '25f2b827-1f7f-fa7e-5a33-96421f54155f')
            ->value('channel_role'),
    )->toBe(MemberRole::Owner);
});

it('sends the first post THROUGH the send pipeline, staging the outbox row', function (): void {
    // The send pipeline's TriggerWebhooks pipe stages a message.created outbox row
    // keyed on the message id — a side-effect a raw Message::create would NOT
    // produce. Its presence proves the first post traversed MessageService::send.
    $response = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Through Send', 'piped post');

    $messageId = $response->json('data.first_message_id');

    // The forum space stages its own outbox rows in its own tables.
    $outbox = DB::table(app(SpaceRegistry::class)->get('forum')->table('outbox'))->where('event', 'message.created')->first();

    expect($outbox)->not->toBeNull()
        ->and($outbox->event_id)->toBe("message.created:{$messageId}")
        ->and(json_decode($outbox->payload, true)['id'])->toBe((string) $messageId)
        ->and($outbox->status)->toBe('settled');
});

it('rolls back the channel AND the topic row when the first-post send fails mid-open', function (): void {
    // Force the first-post send to throw AFTER the channel + chatom_forum_topics
    // row have been created inside CreateTopicAction::open's DB::transaction. The
    // whole open is one transaction, so the failure must leave NO orphan channel
    // and NO orphan topic row — atomic all-or-nothing.
    appendForumSendPipe(ForumFirstPostBoomPipe::class);

    $response = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Doomed Topic', 'never lands');

    // The request surfaces the failure as an error (not a 201).
    expect($response->getStatusCode())->toBeGreaterThanOrEqual(500);

    // Nothing the outer transaction wrote survived: no forum channel, no topic row,
    // no forum message, no staged outbox row.
    expect(ForumChannel::query()->count())->toBe(0)
        ->and(ForumTopic::query()->count())->toBe(0)
        ->and(ForumMessage::query()->count())->toBe(0)
        ->and(DB::table(app(SpaceRegistry::class)->get('forum')->table('outbox'))->count())->toBe(0);
})->note('rollback modelled via a pipe appended after PersistMessage that throws inside the send transaction nested in CreateTopicAction::open');

it('carries the title on channel CREATE and emits ChannelCreated once, never ChannelUpdated', function (): void {
    // The Action sets the title on the create call (no follow-up update), so the
    // core ChannelService dispatches ChannelCreated exactly once and never
    // ChannelUpdated. Scope the fake to just these two channel events so the send
    // pipeline (MessageSent + side-effect pipes) still runs for real.
    Event::fake([ChannelCreated::class, ChannelUpdated::class]);

    $response = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Titled Topic', 'first post')->assertCreated();
    $channelId = $response->json('data.channel_id');

    // The created channel carries the title with no follow-up update step.
    expect(ForumChannel::query()->findOrFail($channelId)->title)->toBe('Titled Topic');

    Event::assertDispatchedTimes(ChannelCreated::class, 1);
    Event::assertDispatched(
        ChannelCreated::class,
        fn (ChannelCreated $event): bool => (string) $event->channel->id->value === (string) $channelId,
    );
    Event::assertNotDispatched(ChannelUpdated::class);
});

it('disambiguates duplicate titles into unique slugs', function (): void {
    $first = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Same Title')->assertCreated();
    $second = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Same Title')->assertCreated();

    expect($first->json('data.slug'))->toBe('same-title')
        ->and($second->json('data.slug'))->toBe('same-title-2');

    expect(ForumTopic::query()->count())->toBe(2);
});

it('keeps a derived and disambiguated slug inside its SQL column bound', function (string $title): void {
    $first = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', $title)->assertCreated();
    $second = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', $title)->assertCreated();

    expect(strlen($first->json('data.slug')))->toBeLessThanOrEqual(255)
        ->and(strlen($second->json('data.slug')))->toBeLessThanOrEqual(255)
        ->and($second->json('data.slug'))->toEndWith('-2');
})->with([str_repeat('a', 255), str_repeat('щ', 100)]);

// ===========================================================================
// AC2 — GET returns the topic + flat post list with WORKING cursor pagination
// (the previously-deferred regression: posts.meta.next_cursor must be present)
// ===========================================================================

it('shows a topic with its flat post list nested under posts', function (): void {
    $created = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Show Topic', 'first post')->assertCreated();
    $slug = $created->json('data.slug');

    $response = $this->getJson(forumUrl('topics.show', ['slug' => $slug]), forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'));

    $response->assertOk()
        ->assertJsonPath('data.slug', $slug)
        ->assertJsonStructure([
            'data' => ['channel_id', 'slug', 'first_message_id'],
            'posts' => [
                'data' => [['id', 'channel_id', 'sender', 'body']],
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['path', 'per_page', 'next_cursor', 'prev_cursor'],
            ],
        ]);

    // The single existing post is the first post.
    expect($response->json('posts.data'))->toHaveCount(1)
        ->and($response->json('posts.data.0.body'))->toBe('first post');
});

it('paginates the post list by cursor with no overlap and no gap (regression)', function (): void {
    $created = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Paginated Topic', 'post 1')->assertCreated();
    $slug = $created->json('data.slug');
    $channelId = $created->json('data.channel_id');

    // Add four more posts (5 total), each well past the forum_topic 5s slow-mode
    // floor and at a strictly increasing timestamp so the newest-first history
    // order is fully determined.
    foreach (range(2, 5) as $i) {
        Carbon::setTestNow(now()->addSeconds(10));

        postForumReply($channelId, "post {$i}", '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertCreated();
    }
    Carbon::setTestNow();

    // First page of 2 — history is newest-first, so posts 5 and 4.
    $page1 = $this->getJson(
        forumUrl('topics.show', ['slug' => $slug]).'?limit=2',
        forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertOk();

    $bodies1 = collect($page1->json('posts.data'))->pluck('body')->all();
    $next = $page1->json('posts.meta.next_cursor');

    expect($bodies1)->toBe(['post 5', 'post 4'])
        // more pages exist => the cursor is present and non-null
        ->and($next)->not->toBeNull();

    // Follow the cursor — the NEXT two posts, no overlap with page 1.
    $page2 = $this->getJson(
        forumUrl('topics.show', ['slug' => $slug])."?limit=2&cursor={$next}",
        forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertOk();

    $bodies2 = collect($page2->json('posts.data'))->pluck('body')->all();
    $next2 = $page2->json('posts.meta.next_cursor');

    expect($bodies2)->toBe(['post 3', 'post 2'])
        ->and(array_intersect($bodies1, $bodies2))->toBe([])
        ->and($next2)->not->toBeNull();

    // Last page — the final post, and next_cursor is null (no more pages).
    $page3 = $this->getJson(
        forumUrl('topics.show', ['slug' => $slug])."?limit=2&cursor={$next2}",
        forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertOk();

    $bodies3 = collect($page3->json('posts.data'))->pluck('body')->all();

    expect($bodies3)->toBe(['post 1'])
        ->and($page3->json('posts.meta.next_cursor'))->toBeNull();

    // The three pages reconstruct every post exactly once — no gap, no overlap.
    expect(array_merge($bodies1, $bodies2, $bodies3))
        ->toBe(['post 5', 'post 4', 'post 3', 'post 2', 'post 1']);
});

// ===========================================================================
// AC5 — flat ordering is stable across pages (covered above) and on a single page
// ===========================================================================

it('returns posts in stable newest-first sequence order on one page', function (): void {
    $created = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Ordered Topic', 'post a')->assertCreated();
    $slug = $created->json('data.slug');
    $channelId = $created->json('data.channel_id');

    foreach (['post b', 'post c'] as $body) {
        // Past the 5s slow-mode floor and strictly increasing.
        Carbon::setTestNow(now()->addSeconds(10));

        postForumReply($channelId, $body, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertCreated();
    }
    Carbon::setTestNow();

    $response = $this->getJson(forumUrl('topics.show', ['slug' => $slug]), forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk();

    expect(collect($response->json('posts.data'))->pluck('body')->all())
        ->toBe(['post c', 'post b', 'post a']);
});

// ===========================================================================
// AC3 — typed grants gate create; channel visibility gates reads
// ===========================================================================

it('403s a POST when the creator role lacks the CreateTopic grant', function (): void {
    // Seat authors as guest — the forum_topic grant matrix denies guests
    // CreateTopic, so the create gate (ForumTopicAuthorization) refuses with 403.
    ChatomConfig::set('chatom-forum.creator_role', MemberRole::Guest->value);

    openTopic('would-be-author', 'Forbidden Topic')
        ->assertStatus(403);

    expect(ForumTopic::query()->count())->toBe(0)
        ->and(ForumChannel::query()->count())->toBe(0)
        ->and(ForumMessage::query()->count())->toBe(0);
});

it('confirms the default creator role IS granted CreateTopic on forum_topic', function (): void {
    // Sanity peg for the gate the 403 test inverts: member (default creator role)
    // carries CreateTopic in the typed grant matrix.
    $definition = app(ChannelTypeRegistry::class)->get(ForumServiceProvider::TYPE);

    expect($definition->allows(MemberRole::Member, ForumAction::CreateTopic))->toBeTrue()
        ->and($definition->allows(MemberRole::Guest, ForumAction::CreateTopic))->toBeFalse();
});

it('404s a read for a non-member of the topic channel (visibility), like an unknown slug', function (): void {
    $created = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Private Reading')->assertCreated();
    $slug = $created->json('data.slug');

    // A different actor who is not seated on the topic's channel is rejected.
    $this->getJson(forumUrl('topics.show', ['slug' => $slug]), forumHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'))
        ->assertStatus(404)->assertJsonPath('code', 'channel_not_found');
});

it('404s a read for an unknown slug', function (): void {
    $this->getJson(forumUrl('topics.show', ['slug' => 'no-such-topic']), forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(404);
});

it('401s the write route when no actor can be resolved', function (): void {
    $this->postJson(forumUrl('topics.store'), ['title' => 'X', 'body' => 'y'])
        ->assertStatus(401)
        ->assertJson(['code' => 'unauthenticated']);
});

// ===========================================================================
// AC4 — validation via the FormRequest (422)
// ===========================================================================

it('422s a POST with a missing title', function (): void {
    $this->postJson(forumUrl('topics.store'), ['body' => 'orphan post'], forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/title']);

    expect(ForumTopic::query()->count())->toBe(0);
});

it('accepts a 255 character title and rejects a 256 character title without opening another topic', function (): void {
    $title = str_repeat('a', 255);
    $created = openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', $title)->assertCreated();

    expect(ForumChannel::query()->findOrFail($created->json('data.channel_id'))->title)->toBe($title);

    openTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', $title.'b')
        ->assertUnprocessable()
        ->assertJsonFragment(['pointer' => '#/title']);

    expect(ForumTopic::query()->count())->toBe(1)
        ->and(ForumChannel::query()->count())->toBe(1)
        ->and(ForumMessage::query()->count())->toBe(1);
});

it('rejects a client supplied slug before creating a topic or its first post', function (): void {
    $this->postJson(forumUrl('topics.store'), [
        'title' => 'Server Derived', 'body' => 'first post', 'slug' => 'client-selected',
    ], forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertUnprocessable()
        ->assertJsonFragment(['pointer' => '#/slug']);

    expect(ForumTopic::query()->count())->toBe(0)
        ->and(ForumChannel::query()->count())->toBe(0)
        ->and(ForumMessage::query()->count())->toBe(0);
});

it('422s a POST with a blank title', function (): void {
    $this->postJson(forumUrl('topics.store'), ['title' => '', 'body' => 'post'], forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/title']);
});

it('422s a POST with neither body nor content (topic never opened empty)', function (): void {
    $this->postJson(forumUrl('topics.store'), ['title' => 'Empty First Post'], forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/body']);

    expect(ForumTopic::query()->count())->toBe(0);
});

it('422s a POST with an unknown forum_mode', function (): void {
    $this->postJson(
        forumUrl('topics.store'),
        ['title' => 'Bad Mode', 'body' => 'post', 'forum_mode' => 'threaded'],
        forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/forum_mode']);
});

it('422s a POST whose body or structured content exceeds max_content_bytes before opening a topic', function (): void {
    ChatomConfig::set('chatom.messages.max_content_bytes', 256);

    $this->postJson(
        forumUrl('topics.store'),
        ['title' => 'Oversized Body', 'body' => str_repeat('a', 300)],
        forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/body']);

    $this->postJson(
        forumUrl('topics.store'),
        [
            'title' => 'Oversized Content',
            'content' => [
                'schemaVersion' => 1,
                'type' => 'doc',
                'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => str_repeat('b', 300)]]]],
            ],
        ],
        forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/content']);

    expect(ForumTopic::query()->count())->toBe(0)
        ->and(ForumChannel::query()->count())->toBe(0)
        ->and(ForumMessage::query()->count())->toBe(0);
});

it('422s a POST with oversized category, too many tags, oversized tag, or oversized X-Idempotency-Key', function (): void {
    $headers = forumHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $this->postJson(
        forumUrl('topics.store'),
        ['title' => 'Long Category', 'body' => 'post', 'category' => str_repeat('c', 129)],
        $headers,
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/category']);

    $this->postJson(
        forumUrl('topics.store'),
        ['title' => 'Many Tags', 'body' => 'post', 'tags' => array_map(static fn (int $i): string => "tag-{$i}", range(1, 51))],
        $headers,
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/tags']);

    $this->postJson(
        forumUrl('topics.store'),
        ['title' => 'Long Tag', 'body' => 'post', 'tags' => [str_repeat('t', 129)]],
        $headers,
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/tags/0']);

    $this->postJson(
        forumUrl('topics.store'),
        ['title' => 'Long Key', 'body' => 'post'],
        array_merge($headers, ['X-Idempotency-Key' => str_repeat('k', 129)]),
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/X-Idempotency-Key']);

    expect(ForumTopic::query()->count())->toBe(0)
        ->and(ForumChannel::query()->count())->toBe(0)
        ->and(ForumMessage::query()->count())->toBe(0);
});
