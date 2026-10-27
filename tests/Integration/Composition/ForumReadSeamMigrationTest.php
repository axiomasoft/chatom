<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Persistence\ForumPostReadRepository;
use Chatom\Forum\Search\Internal\Data\ForumSearchQuery;
use Chatom\Forum\Search\Internal\Enums\ForumSearchSort;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchReadRepository;
use Chatom\Forum\Topics\Internal\Http\Controllers\ForumTopicController;
use Chatom\Forum\Topics\Internal\Services\ForumTopicWithheldPointers;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    ForumPortFixture::configure();
    Model::preventLazyLoading();
});

afterEach(fn () => Model::preventLazyLoading(false));

it('runs Forum history with SQL visibility before the created-at/id boundary for member and moderator', function (): void {
    $topic = ForumPortFixture::topic();
    $shown = [];
    foreach (['sent', 'hidden', 'pending', 'sent'] as $n => $status) {
        $message = ForumPortFixture::post($topic, 'post '.$n, $status, '2030-01-01 00:00:00');

        if ($status === 'sent') {
            $shown[] = (string) $message->getKey();
        }
    }
    rsort($shown, SORT_STRING);
    $reads = app(ForumPostReadRepository::class);
    $member = ActorRef::of('user', ForumPortFixture::MEMBER);
    $first = $reads->history((string) $topic->channel_id, $member, limit: 1, space: 'forum');
    $second = $reads->history((string) $topic->channel_id, $member, $first->nextCursor, 1, 'forum');
    expect([$first->items[0]->id->value, $second->items[0]->id->value])->toBe($shown);
    $moderator = $reads->history((string) $topic->channel_id, ActorRef::of('user', ForumPortFixture::OWNER), limit: 10, space: 'forum');
    expect($moderator->items)->toHaveCount(5);
    expect(fn () => $reads->history((string) $topic->channel_id, ActorRef::of('user', ForumPortFixture::OWNER), $first->nextCursor, 1, 'forum'))
        ->toThrow(HttpResponseException::class);
});

it('uses viewer-aware solved predicates and masks pointers while stale index content is never returned', function (): void {
    $topic = ForumPortFixture::topic();
    $answer = ForumPortFixture::post($topic, 'old index text');
    $topic->forceFill(['accepted_message_id' => $answer->getKey()])->save();
    $answer->forceFill(['status' => 'hidden', 'body' => 'current protected text'])->save();
    $query = static fn (string $viewer, bool $solved) => new ForumSearchQuery('', null, null, null, $solved, ForumSearchSort::Recent, ActorRef::of('user', $viewer));
    $search = app(ForumSearchReadRepository::class);
    expect($search->paginate($query(ForumPortFixture::MEMBER, true), null, 20)->items())->toBe([])
        ->and($search->paginate($query(ForumPortFixture::MEMBER, false), null, 20)->items())->toHaveCount(1);
    $moderator = $search->paginate($query(ForumPortFixture::OWNER, true), null, 20);
    $hit = collect($moderator->items())->firstWhere('message_id', $answer->getKey());
    expect($hit->body_text)->toBe('current protected text');
    $mask = app(ForumTopicWithheldPointers::class);
    expect($mask->forViewer([$topic], new TestActor(ForumPortFixture::MEMBER), 'forum')[(string) $topic->channel_id])->toContain((string) $answer->getKey())
        ->and($mask->forViewer([$topic], new TestActor(ForumPortFixture::OWNER), 'forum'))->toBe([]);
    $answer->delete();
    expect($search->paginate($query(ForumPortFixture::OWNER, true), null, 20)->items())->toBe([]);
});

it('keeps the production feed scoped and fail-closed for no-match filters with constant page query count', function (): void {
    for ($n = 0; $n < 4; $n++) {
        ForumPortFixture::topic('topic '.$n);
    }
    $controller = app(ForumTopicController::class);
    $counts = [];
    foreach ([1, 4] as $limit) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['limit' => (string) $limit]));
        $counts[] = count(DB::getQueryLog());
        expect($result->getData(true)['data'])->toHaveCount($limit);
        DB::disableQueryLog();
    }
    expect($counts[1])->toBe($counts[0]);
    foreach (['category', 'tag'] as $filter) {
        $result = $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, [$filter => 'missing']));
        expect($result->getData(true)['data'])->toBe([])->and($result->getData(true)['meta']['next_cursor'])->toBeNull();
    }
    expect($controller->index(ForumPortFixture::request('outsider'))->getData(true)['data'])->toBe([]);
});
