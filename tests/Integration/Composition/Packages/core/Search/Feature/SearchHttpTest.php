<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Drives the chatom channel-search HTTP slice end-to-end against the
 * real registered route on SQLite + the default DatabaseSearchDriver, mirroring
 * HttpAccessLayerTest / PinHttpTest: a header-driven ActorProvider bound via config
 * reads the acting actor identifier from X-Chatom-Actor, so each request acts as a
 * distinct subject (absent header => null => 401).
 *
 *   - GET channels/{channel}/search?q=...  (chatom.channels.search -> 200 collection)
 *
 * Search only requires the actor to be able to VIEW the channel (membership): a
 * non-member gets the 404 channel_not_found of an unknown channel id (visibility before ability).
 * The DatabaseSearchDriver runs a channel-scoped, case-insensitive LIKE over
 * message bodies and returns only the matching MessageResource rows; a blank /
 * whitespace query yields an empty 200 collection (no error).
 */
uses(RefreshDatabase::class);

it('uses the compiled default search size when omitted and clamps direct service calls at the configured maximum', function (): void {
    expect(app(PaginationLimits::class)->defaultLimit)->toBe(50)
        ->and(app(PaginationLimits::class)->maxLimit)->toBe(100);
    ChatomConfig::override(['chatom.pagination.default_limit' => 2, 'chatom.pagination.max_limit' => 3]);
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = searchChannelWithMember($actor);
    $ids = [];
    for ($index = 0; $index < 4; $index++) {
        $ids[] = (string) searchSeedMessage($channel, 'pagebound '.$index)->getKey();
    }

    $default = $this->getJson(searchUrl('channels.search', ['channel' => $channel->getKey(), 'q' => 'pagebound']), searchHeaders($actor))->assertOk();
    $maximum = $this->getJson(searchUrl('channels.search', ['channel' => $channel->getKey(), 'q' => 'pagebound', 'limit' => 3]), searchHeaders($actor))->assertOk();
    expect(array_column($default->json('data'), 'id'))->toHaveCount(2)
        ->and(array_column($maximum->json('data'), 'id'))->toHaveCount(3);

    $found = app(SearchService::class)->search($channel, searchHttpActor($actor), 'pagebound', limit: 4);
    expect($found->messageIds)->toHaveCount(3);
    foreach ($found->messageIds as $id) {
        expect($ids)->toContain($id);
    }
});

it('selects the channel space search driver override and falls back to the global driver without an override', function (): void {
    $globalDriver = new class implements SearchDriver
    {
        /** @var list<SearchQuery> */
        public array $queries = [];

        /** @var list<string> */
        public array $messageIds = [];

        public function search(SearchQuery $query): SearchResult
        {
            $this->queries[] = $query;

            return new SearchResult(messageIds: $this->messageIds);
        }
    };
    $spaceDriver = clone $globalDriver;

    DriverTesting::register(app: app(), type: 'search', name: 'global-spy', factory: static fn (Container $container): SearchDriver => $globalDriver);
    DriverTesting::register(app: app(), type: 'search', name: 'space-spy', factory: static fn (Container $container): SearchDriver => $spaceDriver);

    $provider = new class extends ChatSpaceProvider
    {
        public function space(Space $space): Space
        {
            return $space->id('search_override')->tablePrefix('search_override')->connection('search_override')
                ->models([
                    'channel' => SearchOverrideChannel::class,
                    'member' => SearchOverrideMember::class,
                    'message' => SearchOverrideMessage::class,
                ])
                ->driver(kind: 'search', name: 'space-spy');
        }
    };
    ChatomConfig::override(values: [
        // Keep fixture DDL off RefreshDatabase's transaction on the default connection.
        'database.connections.search_override' => config('database.connections.'.DB::getDefaultConnection()),
        'chatom.drivers.search' => 'global-spy',
        'chatom.spaces' => [...config('chatom.spaces', []), $provider::class],
    ]);

    $space = app(SpaceDefinitions::class)->get(SpaceId::from('search_override'));
    $schema = new SchemaFixtures;
    $schema->migrate(space: $space);

    try {
        $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
        $channel = SearchOverrideChannel::query()->create([
            'type' => 'messaging',
            'created_by_type' => 'user', 'created_by_id' => $actorId,
        ]);
        SearchOverrideMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $actorId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
        $hit = SearchOverrideMessage::query()->create([
            'channel_id' => $channel->getKey(),
            'sender_type' => 'user', 'sender_id' => $actorId,
            'type' => MessageType::Regular,
            'status' => MessageStatus::Sent,
            'body' => 'space driver hit',
        ]);
        $defaultChannel = searchChannelWithMember(actorId: $actorId);
        $defaultHit = searchSeedMessage(channel: $defaultChannel, body: 'global driver hit');
        $spaceDriver->messageIds = [(string) $hit->getKey()];
        $globalDriver->messageIds = [(string) $defaultHit->getKey()];
        $service = app(SearchService::class);
        $viewer = searchHttpActor(id: $actorId);

        expect(app(SpaceDefinitions::class)->get(SpaceId::from('default'))->driverOverride('search'))->toBeNull();

        $overridden = $service->search(channel: $channel, viewer: $viewer, text: 'needle', limit: 1);

        expect($overridden->messageIds)->toBe([(string) $hit->getKey()])
            ->and($spaceDriver->queries)->toHaveCount(1)
            ->and($globalDriver->queries)->toBe([])
            ->and($spaceDriver->queries[0]->space->value)->toBe('search_override')
            ->and($spaceDriver->queries[0]->channelId)->toBe((string) $channel->getKey())
            ->and($spaceDriver->queries[0]->text)->toBe('needle');

        $fallback = $service->search(channel: $defaultChannel, viewer: $viewer, text: 'needle', limit: 1);

        expect($fallback->messageIds)->toBe([(string) $defaultHit->getKey()])
            ->and($globalDriver->queries)->toHaveCount(1)
            ->and($spaceDriver->queries)->toHaveCount(1)
            ->and($globalDriver->queries[0]->space->value)->toBe('default')
            ->and($globalDriver->queries[0]->channelId)->toBe((string) $defaultChannel->getKey())
            ->and($globalDriver->queries[0]->text)->toBe('needle');
    } finally {
        try {
            $schema->rollback(space: $space);
        } finally {
            DB::purge('search_override');
        }
    }
});

final class SearchOverrideChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'search_override';
}

final class SearchOverrideMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'search_override';
}

final class SearchOverrideMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'search_override';
}

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function searchHttpActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : searchHttpActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return searchHttpActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    // Make the DatabaseSearchDriver the active search backend so the endpoint
    // really searches the messages table (vs the Null driver which returns
    // nothing). This is the project's driver-switching seam — exactly how the
    // other driver tests flip a driver.
    ChatomConfig::set('chatom.drivers.search', 'database');
});

// ---------------------------------------------------------------------------
// Helpers — request headers, routes, channel/member/message fixtures
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function searchHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function searchUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

/**
 * A persisted channel with the actor seated at the given role.
 */
function searchChannelWithMember(
    string|int $actorId,
    string $type = 'messaging',
    MemberRole $role = MemberRole::Member,
): Channel {
    $channel = Channel::query()->create([
        'type' => $type,
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function searchSeedMessage(Channel $channel, ?string $body): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '40e4f843-43db-52b4-6146-28f98abcc391',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => $body,
    ]);
}

/**
 * A search backend that ranks fixed ids and pages them by an offset cursor, installed as the `database` driver. The
 * driver counts the ids it was asked for in `$asked`.
 *
 * @param  list<string>  $ranked
 */
function searchIndexRanking(array $ranked): object
{
    $index = new class($ranked) implements SearchDriver
    {
        public int $asked = 0;

        /** @param list<string> $ranked */
        public function __construct(private readonly array $ranked) {}

        public function search(SearchQuery $query): SearchResult
        {
            $this->asked += $query->limit;
            $offset = $query->cursor === null ? 0 : (int) $query->cursor;
            $page = array_slice($this->ranked, $offset, $query->limit);
            $next = $offset + count($page);

            return new SearchResult($page, $next < count($this->ranked) ? (string) $next : null);
        }
    };
    $manager = app(ChatManager::class);
    $resolved = new ReflectionProperty($manager, 'resolved');
    $resolved->setValue($manager, ['search' => ['database' => $index]]);

    return $index;
}

// ===========================================================================
// 1. search happy — a member finds only the matching bodies, MessageResource shape
// ===========================================================================

it('returns only the matching messages as a MessageResource collection', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $hitA = searchSeedMessage($channel, 'the quick brown fox jumps');
    $hitB = searchSeedMessage($channel, 'another brown fox here');
    searchSeedMessage($channel, 'totally unrelated content');

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=brown+fox',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk()
        ->assertJsonStructure(['data' => [['id', 'channel_id', 'sender', 'type', 'status', 'body']]]);

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain((string) $hitA->getKey(), (string) $hitB->getKey())
        ->and($ids)->toHaveCount(2);
});

// ===========================================================================
// 1b. case-insensitive — a lowercase term hits a mixed-case body
// ===========================================================================

it('matches case-insensitively so a lowercase term hits a mixed-case body', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $hit = searchSeedMessage($channel, 'Hello World');

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=hello',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())
        ->toBe([(string) $hit->getKey()]);
});

// ===========================================================================
// 2. channel-scoped — the same word in another channel is not returned
// ===========================================================================

it('scopes the search to the channel and ignores hits in other channels', function (): void {
    $mine = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $other = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $inMine = searchSeedMessage($mine, 'shared keyword here');
    $inOther = searchSeedMessage($other, 'shared keyword elsewhere');

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $mine->getKey()]).'?q=shared+keyword',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain((string) $inMine->getKey())
        ->and($ids)->not->toContain((string) $inOther->getKey())
        ->and($ids)->toHaveCount(1);
});

it('returns no hidden or pending message, as history shows none of them', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $shown = searchSeedMessage($channel, 'secret phrase shown');
    searchSeedMessage($channel, 'secret phrase hidden by a moderator')->forceFill(['status' => MessageStatus::Hidden])->save();
    searchSeedMessage($channel, 'secret phrase held for approval')->forceFill(['status' => MessageStatus::Pending])->save();

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret+phrase',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([(string) $shown->getKey()])
        ->and((string) $response->getContent())->not->toContain('hidden by a moderator')->not->toContain('held for approval');
});

it('fills the page from visible hits when an external index ranks a withheld hit first', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $withheld = searchSeedMessage($channel, 'secret phrase hidden');
    $withheld->forceFill(['status' => MessageStatus::Hidden])->save();
    $shown = searchSeedMessage($channel, 'secret phrase shown');

    searchIndexRanking([(string) $withheld->getKey(), (string) $shown->getKey()]);

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret+phrase&limit=1',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([(string) $shown->getKey()]);
});

it('preserves ranking without repeating a hit across overlapping index pages', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = searchChannelWithMember($actor);
    $first = (string) searchSeedMessage($channel, 'first match')->getKey();
    $second = (string) searchSeedMessage($channel, 'second match')->getKey();
    searchIndexRanking([$first, (string) Str::uuid(), $first, $second]);

    $result = app(SearchService::class)->search($channel, searchHttpActor($actor), 'match', limit: 2);

    expect($result->messageIds)->toBe([$first, $second])
        ->and($result->nextCursor)->toBeNull();
});

it('counts duplicate index entries against the refill budget and looks each id up once', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = searchChannelWithMember($actor);
    $ceiling = app(PaginationLimits::class)->maxLimit * 8;
    $index = searchIndexRanking([...array_fill(0, $ceiling, (string) Str::uuid()), (string) searchSeedMessage($channel, 'match')->getKey()]);
    $lookups = 0;
    DB::listen(static function (QueryExecuted $query) use (&$lookups): void {
        if (str_contains($query->sql, 'chatom_messages')) {
            $lookups++;
        }
    });

    $result = app(SearchService::class)->search($channel, searchHttpActor($actor), 'match', limit: 10);

    expect($result->messageIds)->toBe([])
        ->and($result->nextCursor)->toBe((string) $ceiling)
        ->and($index->asked)->toBe($ceiling)
        ->and($lookups)->toBe(1);
});

it('skips external indexes for whitespace-only searches', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = searchChannelWithMember($actor);
    $index = searchIndexRanking([(string) searchSeedMessage($channel, 'match')->getKey()]);

    $result = app(SearchService::class)->search($channel, searchHttpActor($actor), '   ');

    expect($result->messageIds)->toBe([])
        ->and($index->asked)->toBe(0);
});

it('fills a full page past the configured maximum of withheld hits ranked first, until the index is exhausted', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $max = app(PaginationLimits::class)->maxLimit;
    $ranked = [];

    foreach (range(1, $max) as $i) {
        $withheld = searchSeedMessage($channel, "secret phrase hidden {$i}");
        $withheld->forceFill(['status' => MessageStatus::Hidden])->save();
        $ranked[] = (string) $withheld->getKey();
    }

    $shown = [(string) searchSeedMessage($channel, 'secret phrase shown 1')->getKey(), (string) searchSeedMessage($channel, 'secret phrase shown 2')->getKey()];
    searchIndexRanking([...$ranked, ...$shown]);

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret+phrase&limit=2',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe($shown);
});

it('looks each ranked hit up once however often it refills, within the refill ceiling', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $max = app(PaginationLimits::class)->maxLimit;
    // An index that only ever ranks ids no message answers to (stale or of another space): every refill asks for more
    // and shows nothing, so the page stays empty until the index is exhausted or the ceiling is reached.
    $index = searchIndexRanking(array_map(static fn (): string => (string) Str::uuid(), range(1, $max * 16)));

    $lookups = 0;
    DB::listen(static function (QueryExecuted $query) use (&$lookups): void {
        if (str_contains($query->sql, 'chatom_messages')) {
            $lookups++;
        }
    });

    $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret+phrase&limit=2',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertOk()->assertJsonCount(0, 'data');

    // The ceiling is eight times the maximum of ids examined; a refill that re-reads the prefix it already saw would
    // ask for about twice that.
    expect($lookups)->toBeLessThanOrEqual($max * 8)
        ->and($index->asked)->toBeLessThanOrEqual($max * 8);
});

it('stops at the refill ceiling of examined ids with a short page, never an unbounded one', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $max = app(PaginationLimits::class)->maxLimit;
    $ranked = array_map(static fn (): string => (string) Str::uuid(), range(1, $max * 8));
    $shown = (string) searchSeedMessage($channel, 'secret phrase shown beyond the ceiling')->getKey();
    searchIndexRanking([...$ranked, $shown]);

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret+phrase&limit=2',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertOk();

    // The hit ranked past the ceiling is not reached by this request: the page is short, never unbounded.
    expect($response->json('data'))->toBe([]);
});

it('shows a moderator the withheld hits of the channel and a member none', function (): void {
    $moderator = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = searchChannelWithMember($moderator, role: MemberRole::Moderator);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'bed945e0-718a-8762-91b2-2dd13f70586a',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    $shown = searchSeedMessage($channel, 'secret phrase shown');
    $hidden = searchSeedMessage($channel, 'secret phrase hidden');
    $hidden->forceFill(['status' => MessageStatus::Hidden])->save();

    $asModerator = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret+phrase',
        searchHeaders($moderator),
    )->assertOk();
    $asMember = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret+phrase',
        searchHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertOk();

    expect(collect($asModerator->json('data'))->pluck('id')->all())
        ->toEqualCanonicalizing([(string) $shown->getKey(), (string) $hidden->getKey()])
        ->and(collect($asMember->json('data'))->pluck('id')->all())->toBe([(string) $shown->getKey()]);
});

// ===========================================================================
// 3. blank / short query — empty 200 collection, no error
// ===========================================================================

it('returns an empty 200 collection for a blank query', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    searchSeedMessage($channel, 'anything at all');

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=%20%20%20',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    expect($response->json('data'))->toBe([]);
});

it('returns an empty 200 collection when the q parameter is absent', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    searchSeedMessage($channel, 'anything at all');

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]),
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    expect($response->json('data'))->toBe([]);
});

// ===========================================================================
// 4. authorization — non-member 403 not_a_member, unknown channel 404
// ===========================================================================

it('404s channel_not_found searching a channel the actor is not in, as an unknown channel', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    searchSeedMessage($channel, 'secret keyword');

    $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=secret',
        searchHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertNotFound()
        ->assertJson(['code' => 'channel_not_found']);
});

it('404s channel_not_found searching an unknown channel', function (): void {
    $this->getJson(
        searchUrl('channels.search', ['channel' => 'b6957d04-6266-83da-3854-974e02e35fdd']).'?q=anything',
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

it('401s search when no actor can be resolved', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->getJson(searchUrl('channels.search', ['channel' => $channel->getKey()]).'?q=anything')
        ->assertStatus(401)
        ->assertJson(['code' => 'unauthenticated']);
});

// ===========================================================================
// 5. LIKE metacharacters in q do not break (ESCAPE clause)
// ===========================================================================

it('treats a literal percent sign in the query as itself, not a wildcard', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $hit = searchSeedMessage($channel, 'discount 50% off');
    searchSeedMessage($channel, 'no special characters at all');

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?'.http_build_query(['q' => '50%']),
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())
        ->toBe([(string) $hit->getKey()]);
});

it('treats a literal underscore in the query as itself, not a single-char wildcard', function (): void {
    $channel = searchChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $hit = searchSeedMessage($channel, 'a_b file_name here');
    searchSeedMessage($channel, 'totally unrelated content');

    $response = $this->getJson(
        searchUrl('channels.search', ['channel' => $channel->getKey()]).'?'.http_build_query(['q' => 'file_name']),
        searchHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())
        ->toBe([(string) $hit->getKey()]);
});
