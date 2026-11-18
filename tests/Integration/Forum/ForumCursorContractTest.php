<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Contracts\ForumFeedReader;
use Chatom\Forum\Contracts\ForumSearch;
use Chatom\Forum\Contracts\ForumTopicReader;
use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Enums\ForumFeedOrder;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Moderation\Internal\Persistence\ForumPostReadRepository;
use Chatom\Forum\Topics\Internal\Http\Controllers\ForumTopicController;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Contracts\ScopedCursorCodec;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

uses(DatabaseMigrations::class);
beforeEach(fn () => ForumPortFixture::configure());

it('normalizes omitted HTTP limits to the configured maximum and preserves continuation and explicit validation', function (string $route, string $idKey): void {
    $provider = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function resolveById(string|int $id): Actor
        {
            return new TestActor((string) $id);
        }

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null ? null : $this->resolveById($id);
        }
    };
    app()->instance($provider::class, $provider);
    ChatomConfig::override([
        'chatom.actors.providers' => [$provider::class],
        'chatom.pagination.default_limit' => 10,
        'chatom.pagination.max_limit' => 10,
    ]);
    expect(app(PaginationLimits::class)->defaultLimit)->toBe(10)
        ->and(app(PaginationLimits::class)->maxLimit)->toBe(10);

    $expected = [];
    for ($n = 0; $n < 12; $n++) {
        $topic = ForumPortFixture::topic('limited '.$n);
        $expected[] = (string) ($idKey === 'channel_id' ? $topic->channel_id : $topic->first_message_id);
    }
    sort($expected, SORT_STRING);
    $url = route('chatom.forum.'.$route);
    $headers = ['X-Chatom-Actor' => ForumPortFixture::MEMBER];
    $firstPages = [];

    foreach ([[], ['limit' => 10]] as $query) {
        $first = $this->getJson($url.'?'.http_build_query($query), $headers)
            ->assertOk()->assertJsonCount(10, 'data');
        expect($first->json('meta.next_cursor'))->toBeString()->not->toBe('');
        $nextUrl = $first->json('links.next');
        expect($nextUrl)->toBeString()->not->toBe('');
        $next = $this->getJson($nextUrl, $headers)->assertOk()->assertJsonCount(2, 'data');
        expect($next->json('meta.next_cursor'))->toBeNull();
        $firstIds = array_column($first->json('data'), $idKey);
        $seen = [...$firstIds, ...array_column($next->json('data'), $idKey)];
        sort($seen, SORT_STRING);
        expect($seen)->toBe($expected);
        $firstPages[] = $firstIds;
    }
    expect($firstPages[0])->toBe($firstPages[1]);

    foreach (['0', '-1', '11', '1.5', '01', 'invalid'] as $limit) {
        $this->getJson($url.'?'.http_build_query(['limit' => $limit]), $headers)->assertStatus(422);
    }
})->with([
    'topic feed' => ['topics.index', 'channel_id'],
    'search' => ['search', 'message_id'],
]);

it('matches public topic nulls with HTTP not-found for missing inaccessible and deleted topics', function (): void {
    $proofObservations = [];
    $topic = ForumPortFixture::topic();
    $reader = app(ForumTopicReader::class);
    $controller = app(ForumTopicController::class);
    $space = SpaceId::from('forum');
    $member = ActorRef::of('user', ForumPortFixture::MEMBER);
    ForumMember::query()->where('channel_id', $topic->channel_id)->where('actor_id', ForumPortFixture::MEMBER)->update(['left_at' => now()]);

    foreach ([$topic->slug, 'unknown-topic'] as $slug) {
        expect($reader->bySlug(new ForumTopicQuery($space, $member, $slug)))->toBeNull()
            ->and(ConformanceProofControl::observeException(fn () => $controller->show(ForumPortFixture::request(ForumPortFixture::MEMBER), $slug), $proofObservations, 'attempt-1'))
            ->toThrow(ChannelNotFoundException::class);
    }

    ForumChannel::query()->whereKey($topic->channel_id)->delete();
    expect($reader->bySlug(new ForumTopicQuery($space, ActorRef::of('user', ForumPortFixture::OWNER), $topic->slug)))->toBeNull()
        ->and(ConformanceProofControl::observeException(fn () => $controller->show(ForumPortFixture::request(ForumPortFixture::OWNER), $topic->slug), $proofObservations, 'attempt-2'))
        ->toThrow(ChannelNotFoundException::class);
    ConformanceProofControl::verifyExceptions('tests/Integration/Forum/ForumCursorContractTest.php::matches public topic nulls with HTTP not-found for missing inaccessible and deleted topics', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('reuses the public scoped codec with unchanged wire and cursor validation semantics', function (): void {
    $codec = app(ScopedCursorCodec::class);
    $scope = 'forum-search:forum:user:viewer:recent';
    $seek = 'readable-seek';
    $encoded = $codec->encode($scope, $seek);
    expect($encoded)->toBe(HistoryCursor::wrap($scope, $seek))
        ->and($codec->decode($encoded, $scope))->toBe($seek)
        ->and($codec->decode(null, $scope))->toBeNull()
        ->and($codec->decode('', $scope))->toBeNull()
        ->and(base64_decode(strtr($encoded, '-_', '+/'), true))->toContain($scope)->toContain($seek);

    foreach ([[$encoded, 'another-scope'], ['unsigned-seek', $scope],
        [str_repeat('a', HistoryCursor::MAX_BYTES + 1), $scope],
        [rtrim(strtr(base64_encode(str_replace($seek, 'altered-seek', base64_decode(strtr($encoded, '-_', '+/'), true))), '+/', '-_'), '='), $scope]] as [$input, $audience]) {
        try {
            $codec->decode($input, $audience);
            $this->fail('Invalid cursors must fail before any listing read.');
        } catch (HttpResponseException $error) {
            expect($error->getResponse()->getStatusCode())->toBe(422);
        }
    }
});

it('rejects an authenticated envelope with an invalid endpoint seek format', function (): void {
    $proofObservations = [];
    ForumPortFixture::topic('one');
    ForumPortFixture::topic('two');
    $reader = app(ForumFeedReader::class);
    $space = SpaceId::from('forum');
    $viewer = ActorRef::of('user', ForumPortFixture::MEMBER);
    $page = $reader->paginate(new ForumFeedQuery($space, $viewer, limit: 1));
    $payload = json_decode(explode('.', base64_decode(strtr($page->nextCursor, '-_', '+/'), true), 2)[1], true, flags: JSON_THROW_ON_ERROR);
    $invalid = app(ScopedCursorCodec::class)->encode($payload['s'], 'not-a-keyset');

    try {
        ConformanceProofControl::observeException(fn () => $reader->paginate(new ForumFeedQuery($space, $viewer, cursor: $invalid, limit: 1)), $proofObservations, 'attempt-1')();
        $this->fail('Signed envelopes must still validate the endpoint seek format.');
    } catch (ValidationException $error) {
        expect($error->errors())->toBe(['cursor' => ['invalid_cursor']]);
        $proofObservations['errors'] = $error->errors();
    }
    ConformanceProofControl::verify('tests/Integration/Forum/ForumCursorContractTest.php::rejects an authenticated envelope with an invalid endpoint seek format', 'forum-cursor-seek/v1', [
        ...$proofObservations, 'outcome' => ($proofObservations['attempt-1'] ?? null) === null ? 'accepted' : 'rejected',
        'diagnostic' => implode("\n", array_unique(array_filter([$proofObservations['attempt-1']['message'] ?? '', json_encode($proofObservations['errors'] ?? [], JSON_THROW_ON_ERROR)]))),
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('traverses fixed feed ties completely for every sort and never places a skipped private key in a cursor', function (): void {
    $ids = [];
    for ($n = 0; $n < 4; $n++) {
        $ids[] = (string) ForumPortFixture::topic('fixed '.$n)->channel_id;
    }
    $private = ForumPortFixture::topic('private');
    ForumMember::query()->where('channel_id', $private->channel_id)->where('actor_id', ForumPortFixture::MEMBER)->update(['left_at' => now()]);
    ForumTopic::query()->update(['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    rsort($ids, SORT_STRING);
    foreach (['hot', 'top', 'latest', 'new'] as $sort) {
        $seen = [];
        $cursor = null;
        do {
            $request = ForumPortFixture::request(ForumPortFixture::MEMBER, ['limit' => '1', 'sort' => $sort, ...($cursor === null ? [] : ['cursor' => $cursor])]);
            $result = app(ForumTopicController::class)->index($request)->getData(true);
            $seen = [...$seen, ...array_column($result['data'], 'channel_id')];
            $cursor = $result['meta']['next_cursor'];

            if ($cursor !== null) {
                expect(base64_decode(strtr($cursor, '-_', '+/'), true))->not->toContain((string) $private->channel_id);
            }
            expect(count($seen))->toBeLessThanOrEqual(4);
        } while ($cursor !== null);
        expect($seen)->toBe($ids);
    }
});

it('rejects history scope reuse across storage and detects a modified signed seek payload', function (): void {
    $topic = ForumPortFixture::topic();
    ForumPortFixture::post($topic, 'second');
    $reads = app(ForumPostReadRepository::class);
    $viewer = ActorRef::of('user', ForumPortFixture::MEMBER);
    $cursor = $reads->history((string) $topic->channel_id, $viewer, limit: 1, space: 'forum')->nextCursor;
    $channel = Channel::query()->create(['id' => $topic->channel_id, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => ForumPortFixture::OWNER]);
    ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => ForumPortFixture::MEMBER, 'channel_role' => 'member', 'joined_at' => now()]);
    expect(fn () => $reads->history((string) $topic->channel_id, $viewer, $cursor, 1, 'default'))
        ->toThrow(HttpResponseException::class);
    $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
    $tampered = rtrim(strtr(base64_encode(str_replace('created_at_desc', 'position_desc', $decoded)), '+/', '-_'), '=');
    expect($tampered)->not->toBe($cursor);
    expect(fn () => $reads->history((string) $topic->channel_id, $viewer, $tampered, 1, 'forum'))
        ->toThrow(HttpResponseException::class);
});

it('issues readable integrity-only feed cursors bound to viewer and filters and rejects legacy unscoped seek keys', function (): void {
    ForumPortFixture::topic('one');
    ForumPortFixture::topic('two');
    $controller = app(ForumTopicController::class);
    $result = $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['limit' => '1']))->getData(true);
    $cursor = $result['meta']['next_cursor'];
    $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
    [, $json] = explode('.', $decoded, 2);
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($payload['s'])->toContain(ForumPortFixture::MEMBER)->toContain('criteria');
    $seek = json_decode(base64_decode(strtr($payload['c'], '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
    expect($seek['channel_id'] ?? $seek[array_key_first(array_filter($seek, static fn ($v, $k) => str_ends_with($k, '.channel_id'), ARRAY_FILTER_USE_BOTH))] ?? null)->toBe($result['data'][0]['channel_id']);
    expect(fn () => $controller->index(ForumPortFixture::request(ForumPortFixture::OWNER, ['cursor' => $cursor, 'limit' => '1'])))
        ->toThrow(HttpResponseException::class);
    expect(fn () => $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['cursor' => $cursor, 'sort' => 'top'])))
        ->toThrow(HttpResponseException::class);
    $legacy = HistoryCursor::wrap('forum-topics:forum:index', $payload['c']);
    expect(fn () => $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['cursor' => $legacy])))
        ->toThrow(ValidationException::class, 'CURSOR_SCOPE_UPGRADE');
});

it('shares feed cursors between the host port and HTTP while rejecting changed viewer endpoint filters and storage', function (): void {
    $proofObservations = [];
    ForumPortFixture::topic('first');
    ForumPortFixture::topic('second');
    ForumPortFixture::topic('third');
    $space = SpaceId::from('forum');
    $viewer = ActorRef::of('user', ForumPortFixture::MEMBER);
    $reader = app(ForumFeedReader::class);
    $controller = app(ForumTopicController::class);
    $port = $reader->paginate(new ForumFeedQuery($space, $viewer, limit: 1));
    $http = $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['limit' => '1']))->getData(true);
    expect($port->items[0]->id->value)->toBe($http['data'][0]['channel_id'])
        ->and($port->nextCursor)->toBe($http['meta']['next_cursor']);
    $nextPort = $reader->paginate(new ForumFeedQuery($space, $viewer, cursor: $http['meta']['next_cursor'], limit: 1));
    $nextHttp = $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['limit' => '1', 'cursor' => $port->nextCursor]))->getData(true);
    expect($nextPort->items[0]->id->value)->toBe($nextHttp['data'][0]['channel_id']);
    foreach ([['viewer' => ActorRef::of('user', ForumPortFixture::OWNER)], ['sort' => ForumFeedOrder::Top], ['categorySlug' => 'missing'], ['tagSlug' => 'missing']] as $change) {
        $args = ['space' => $space, 'viewer' => $viewer, 'cursor' => $port->nextCursor, 'limit' => 1, ...$change];
        expect(ConformanceProofControl::observeException(fn () => $reader->paginate(new ForumFeedQuery(...$args)), $proofObservations, 'attempt-1'))->toThrow(HttpResponseException::class);
    }
    expect(ConformanceProofControl::observeException(fn () => app(ForumSearch::class)->search(new ForumSearchQuery($space, $viewer, cursor: $port->nextCursor)), $proofObservations, 'attempt-2'))
        ->toThrow(HttpResponseException::class);
    expect(ConformanceProofControl::observeException(fn () => $reader->paginate(new ForumFeedQuery(SpaceId::from('default'), $viewer, cursor: $port->nextCursor)), $proofObservations, 'attempt-3'))
        ->toThrow(InvalidArgumentException::class);
    $payload = json_decode(explode('.', base64_decode(strtr($port->nextCursor, '-_', '+/'), true), 2)[1], true, flags: JSON_THROW_ON_ERROR);
    $storage = hash('sha256', app(SpaceDefinitions::class)->get($space)->storageFingerprint());
    $otherStorage = HistoryCursor::wrap(str_replace($storage, str_repeat('0', 64), $payload['s']), $payload['c']);
    expect(ConformanceProofControl::observeException(fn () => $reader->paginate(new ForumFeedQuery($space, $viewer, cursor: $otherStorage)), $proofObservations, 'attempt-4'))
        ->toThrow(HttpResponseException::class);
    $legacy = HistoryCursor::wrap('forum-topics:forum:index', $payload['c']);
    expect(ConformanceProofControl::observeException(fn () => $reader->paginate(new ForumFeedQuery($space, $viewer, cursor: $legacy)), $proofObservations, 'attempt-5'))
        ->toThrow(ValidationException::class, 'CURSOR_SCOPE_UPGRADE');
    ConformanceProofControl::verifyExceptions('tests/Integration/Forum/ForumCursorContractTest.php::shares feed cursors between the host port and HTTP while rejecting changed viewer endpoint filters and storage', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rejects search cursor scope changes and exposes only the last returned visible seek key', function (): void {
    $proofObservations = [];
    $one = ForumPortFixture::topic('one');
    ForumPortFixture::post($one, 'needle second');
    ForumPortFixture::post($one, 'needle third');
    $hidden = ForumPortFixture::post($one, 'needle hidden', 'hidden');
    $reader = app(ForumSearch::class);
    $space = SpaceId::from('forum');
    $viewer = ActorRef::of('user', ForumPortFixture::MEMBER);
    $page = $reader->search(new ForumSearchQuery($space, $viewer, ' needle ', limit: 1));
    $decoded = base64_decode(strtr($page->nextCursor, '-_', '+/'), true);
    expect($decoded)->not->toContain((string) $hidden->getKey())->toContain('needle');
    $payload = json_decode(explode('.', $decoded, 2)[1], true, flags: JSON_THROW_ON_ERROR);
    $seek = json_decode(base64_decode(strtr($payload['c'], '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
    expect(array_values($seek))->toContain($page->items[0]->messageId->value);
    foreach ([['viewer' => ActorRef::of('user', ForumPortFixture::OWNER)], ['term' => 'other'], ['solved' => false],
        ['author' => ActorRef::of('bot', ForumPortFixture::OWNER)], ['categorySlug' => 'unknown'], ['tagSlug' => 'unknown']] as $change) {
        $args = ['space' => $space, 'viewer' => $viewer, 'term' => 'needle', 'cursor' => $page->nextCursor, 'limit' => 1, ...$change];
        expect(ConformanceProofControl::observeException(fn () => $reader->search(new ForumSearchQuery(...$args)), $proofObservations, 'attempt-1'))->toThrow(HttpResponseException::class);
    }
    $legacy = HistoryCursor::wrap('forum-search:forum:results', $payload['c']);
    expect(ConformanceProofControl::observeException(fn () => $reader->search(new ForumSearchQuery($space, $viewer, 'needle', cursor: $legacy)), $proofObservations, 'attempt-2'))
        ->toThrow(ValidationException::class, 'CURSOR_SCOPE_UPGRADE');
    $tampered = rtrim(strtr(base64_encode(str_replace('needle', 'other', $decoded)), '+/', '-_'), '=');
    expect(ConformanceProofControl::observeException(fn () => $reader->search(new ForumSearchQuery($space, $viewer, 'other', cursor: $tampered)), $proofObservations, 'attempt-3'))
        ->toThrow(HttpResponseException::class);
    ConformanceProofControl::verifyExceptions('tests/Integration/Forum/ForumCursorContractTest.php::rejects search cursor scope changes and exposes only the last returned visible seek key', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});
