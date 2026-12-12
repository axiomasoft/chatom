<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Contract;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\ChatManager;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Contracts\ForumFeedReader;
use Chatom\Forum\Contracts\ForumSearch;
use Chatom\Forum\Contracts\ForumTopicReader;
use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Data\ForumTopicView;
use Chatom\Forum\Enums\ForumFeedOrder;
use Chatom\Forum\Enums\ForumSearchOrder;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagReadRepository;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Tests\Support\FakeForumReads;
use Chatom\Forum\Tests\Support\TestActor;
use Chatom\Forum\Tests\TestCase;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Contracts\ScopedCursorCodec;
use DateTimeImmutable;
use Error;
use Example\Forum\ForumBoard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Mockery;
use stdClass;

use function chatomConformanceProof;

require_once dirname(__DIR__, 4).'/examples/forum/php/ForumBoard.php';

final class ForumReadPortsContractTest extends TestCase
{
    use RefreshDatabase;

    private const string OWNER = '11111111-1111-4111-8111-111111111111';

    private const string MEMBER = '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        ChatomConfig::override(['chatom.drivers.broadcast' => 'null']);
    }

    private function topic(string $title = 'Read ports', string $body = 'needle current body'): ForumTopic
    {
        $actor = new TestActor(self::OWNER);
        $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $actor,
            new CreateTopicCommand($title, $actor, $body));
        ForumMember::query()->where('channel_id', $topic->channel_id)->update(['channel_role' => 'owner']);
        ForumMember::query()->create(['channel_id' => $topic->channel_id, 'actor_type' => 'user', 'actor_id' => self::MEMBER,
            'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);

        return $topic;
    }

    private function board(): ForumBoard
    {
        return new ForumBoard(app(ForumTopicReader::class), app(ForumFeedReader::class), app(ForumSearch::class));
    }

    private function viewer(): ActorRef
    {
        return ActorRef::of('user', self::MEMBER);
    }

    public function test_host_uses_all_three_ports_without_http_and_fakes_implement_only_public_contracts(): void
    {
        $topic = $this->topic();
        $space = SpaceId::from('forum');
        $board = $this->board();
        $view = $board->topic($space, $this->viewer(), $topic->slug);
        $feed = $board->feed($space, $this->viewer(), ForumFeedOrder::Hot);
        $search = $board->search($space, $this->viewer(), '  needle  ', ForumSearchOrder::Recent);
        expect($view)->toBeInstanceOf(ForumTopicView::class)
            ->and($view->title)->toBe('Read ports')->and($view->forumMode)->toBe($topic->forum_mode)
            ->and($view->firstMessageId->value)->toBe((string) $topic->first_message_id)
            ->and($view->viewerState->unread)->toBeTrue()->and($view->viewerState->unreadCount)->toBe(1)
            ->and($view->viewerState->muted)->toBeFalse()->and($view->createdAt)->toBeInstanceOf(DateTimeImmutable::class)
            ->and($feed->items[0])->toEqual($view)->and($feed->nextCursor)->toBeNull()
            ->and($search->items[0]->messageId->value)->toBe((string) $topic->first_message_id)
            ->and($search->items[0]->topicId)->toEqual($view->id)
            ->and($search->items[0]->topicSlug)->toBe($view->slug)
            ->and($search->items[0]->excerpt)->toBe('needle current body')
            ->and($search->items[0]->author)->toEqual(ActorRef::of('user', self::OWNER));

        $fake = new FakeForumReads([$view], $search->items);
        $host = new ForumBoard($fake, $fake, $fake);
        expect($host->topic($space, $this->viewer(), $view->slug))->toBe($view)
            ->and($host->topic($space, $this->viewer(), 'missing'))->toBeNull()
            ->and($host->feed($space, $this->viewer())->items)->toBe([$view])
            ->and($host->search($space, $this->viewer(), 'needle')->items)->toBe($search->items)
            ->and(fn () => $view->tagIds[] = 'mutated')->toThrow(Error::class)
            ->and(fn () => $view->viewerState->unreadCount = 999)->toThrow(Error::class)
            ->and(fn () => $search->items[0]->excerpt = 'mutated')->toThrow(Error::class);
        ForumChannel::query()->whereKey($topic->channel_id)->update(['title' => 'changed']);
        expect($view->title)->toBe('Read ports');
        $mutableTags = [...get_object_vars($view), 'tagIds' => [new stdClass]];
        expect(fn () => new ForumTopicView(...$mutableTags))->toThrow(InvalidArgumentException::class);

        if (function_exists('chatomConformanceProof')) {
            $implemented = array_values(class_implements(FakeForumReads::class));
            sort($implemented);
            chatomConformanceProof('packages/forum/tests/Contract/ForumReadPortsContractTest.php::test_host_uses_all_three_ports_without_http_and_fakes_implement_only_public_contracts', 'forum-read-ports/v1', [
                'view' => ['title' => $view->title, 'forum_mode' => $view->forumMode, 'unread' => $view->viewerState->unread,
                    'unread_count' => $view->viewerState->unreadCount, 'muted' => $view->viewerState->muted,
                    'first_message_is_topic_first' => $view->firstMessageId->value === (string) $topic->first_message_id],
                'feed' => ['item_count' => count($feed->items), 'first_equals_view' => json_encode($feed->items[0], JSON_THROW_ON_ERROR) === json_encode($view, JSON_THROW_ON_ERROR), 'next_cursor' => $feed->nextCursor],
                'search' => ['item_count' => count($search->items), 'excerpt' => $search->items[0]->excerpt,
                    'message_is_topic_first' => $search->items[0]->messageId->value === (string) $topic->first_message_id,
                    'topic_equals_view' => $search->items[0]->topicId->value === $view->id->value, 'author' => [$search->items[0]->author->type, $search->items[0]->author->id]],
                'fake_interfaces' => $implemented,
                'outcome' => 'accepted', 'diagnostic' => '',
            ]);
        }
    }

    public function test_missing_inaccessible_and_deleted_topics_have_identical_null_semantics(): void
    {
        $topic = $this->topic();
        $reader = app(ForumTopicReader::class);
        $space = SpaceId::from('forum');
        ForumMember::query()->where('channel_id', $topic->channel_id)->where('actor_id', self::MEMBER)->update(['left_at' => now()]);
        $proofObservations = [];
        foreach ([$topic->slug => 'inaccessible', 'unknown-topic' => 'missing'] as $slug => $label) {
            $proofObservations[$label] = $reader->bySlug(new ForumTopicQuery($space, $this->viewer(), (string) $slug));
            expect($proofObservations[$label])->toBeNull();
        }
        $proofObservations['feed_items'] = app(ForumFeedReader::class)->paginate(new ForumFeedQuery($space, $this->viewer()))->items;
        $proofObservations['search_items'] = app(ForumSearch::class)->search(new ForumSearchQuery($space, $this->viewer()))->items;
        expect($proofObservations['feed_items'])->toBe([])
            ->and($proofObservations['search_items'])->toBe([]);
        ForumChannel::query()->whereKey($topic->channel_id)->delete();
        $proofObservations['deleted'] = $reader->bySlug(new ForumTopicQuery($space, ActorRef::of('user', self::OWNER), $topic->slug));
        expect($proofObservations['deleted'])->toBeNull();

        if (function_exists('chatomConformanceProof')) {
            $hidden = array_filter($proofObservations, static fn (mixed $value): bool => $value === null || $value === []);
            chatomConformanceProof('packages/forum/tests/Contract/ForumReadPortsContractTest.php::test_missing_inaccessible_and_deleted_topics_have_identical_null_semantics', 'forum-read-ports/v1', [
                ...array_map(static fn (mixed $value): string => $value === null ? 'null' : json_encode($value, JSON_THROW_ON_ERROR), $proofObservations),
                'outcome' => count($hidden) === count($proofObservations) ? 'rejected' : 'accepted',
                'diagnostic' => implode("\n", array_map(static fn (string $name, mixed $value): string => $name.':'.($value === null ? 'null' : json_encode($value, JSON_THROW_ON_ERROR)),
                    array_keys($proofObservations), $proofObservations)),
            ]);
        }
    }

    public function test_hidden_pointers_and_stale_search_content_use_current_viewer_visibility(): void
    {
        $topic = $this->topic();
        $topic->update(['accepted_message_id' => $topic->first_message_id]);
        ForumMessage::query()->whereKey($topic->first_message_id)->update(['body' => 'needle edited current']);
        ForumSearchDocument::query()->where('message_id', $topic->first_message_id)->update(['body_text' => 'needle stale secret']);
        $space = SpaceId::from('forum');
        $search = app(ForumSearch::class);
        ChatomConfig::override(['chatom.drivers.search' => 'null']);
        $coreSearch = app(ChatManager::class)->searchDriver();
        expect($coreSearch)->toBeInstanceOf(SearchDriver::class);
        $coreHits = $coreSearch->search(new SearchQuery($space, (string) $topic->channel_id, 'needle'));
        expect($coreHits->messageIds)->toBe([])->and($coreHits->nextCursor)->toBeNull();
        app()->bind(SearchDriver::class, static fn () => throw new LogicException('Core search driver must not be used.'));
        $hit = $search->search(new ForumSearchQuery($space, $this->viewer(), 'needle'))->items[0];
        expect($hit->excerpt)->toBe('needle edited current');
        ForumMessage::query()->whereKey($topic->first_message_id)->update(['status' => 'hidden']);
        $reader = app(ForumTopicReader::class);
        $member = $reader->bySlug(new ForumTopicQuery($space, $this->viewer(), $topic->slug));
        $owner = $reader->bySlug(new ForumTopicQuery($space, ActorRef::of('user', self::OWNER), $topic->slug));
        expect($member->firstMessageId)->toBeNull()->and($member->acceptedMessageId)->toBeNull()
            ->and($owner->firstMessageId->value)->toBe((string) $topic->first_message_id)
            ->and($owner->acceptedMessageId)->toEqual($owner->firstMessageId)
            ->and($search->search(new ForumSearchQuery($space, $this->viewer(), 'needle'))->items)->toBe([])
            ->and($search->search(new ForumSearchQuery($space, ActorRef::of('user', self::OWNER), 'needle', solved: true))->items)->toHaveCount(1);
        $memberSearch = $search->search(new ForumSearchQuery($space, $this->viewer(), 'needle'))->items;
        $ownerSearch = $search->search(new ForumSearchQuery($space, ActorRef::of('user', self::OWNER), 'needle', solved: true))->items;
        ForumMessage::query()->whereKey($topic->first_message_id)->delete();
        $deletedFirst = $reader->bySlug(new ForumTopicQuery($space, ActorRef::of('user', self::OWNER), $topic->slug))->firstMessageId;
        expect($deletedFirst)->toBeNull();

        if (function_exists('chatomConformanceProof')) {
            chatomConformanceProof('packages/forum/tests/Contract/ForumReadPortsContractTest.php::test_hidden_pointers_and_stale_search_content_use_current_viewer_visibility', 'forum-read-ports/v1', [
                'core_search' => ['message_ids' => $coreHits->messageIds, 'next_cursor' => $coreHits->nextCursor],
                'stale_search_excerpt' => $hit->excerpt,
                'hidden_member' => ['first_message' => $member->firstMessageId?->value, 'accepted_message' => $member->acceptedMessageId?->value],
                'hidden_owner' => ['first_message_is_topic_first' => $owner->firstMessageId->value === (string) $topic->first_message_id,
                    'accepted_equals_first' => $owner->acceptedMessageId?->value === $owner->firstMessageId->value],
                'member_search_items' => count($memberSearch), 'owner_solved_search_items' => count($ownerSearch),
                'deleted_first_message' => $deletedFirst?->value,
                'outcome' => 'accepted', 'diagnostic' => '',
            ]);
        }
    }

    public function test_feed_and_search_ignore_an_unrelated_host_request_cursor(): void
    {
        $topic = $this->topic();
        $viewer = $this->viewer();
        $flag = ForumFlag::query()->create([
            'message_id' => $topic->first_message_id,
            'flagger_member_type' => $viewer->type,
            'flagger_member_id' => $viewer->id,
            'reason' => 'Review',
        ]);
        $space = SpaceId::from('forum');
        $board = $this->board();
        request()->merge(['cursor' => (new Cursor(['unrelated' => 42]))->encode()]);

        $feed = $board->feed($space, $this->viewer(), ForumFeedOrder::Hot);
        $search = $board->search($space, $this->viewer(), 'needle', ForumSearchOrder::Recent);
        $flags = app(ForumFlagReadRepository::class)->openQueue((string) $topic->channel_id, $this->viewer());

        expect($feed->items[0]->slug)->toBe($topic->slug)
            ->and($search->items[0]->topicSlug)->toBe($topic->slug)
            ->and($flags->items())->toHaveCount(1)
            ->and($flags->items()[0]->getKey())->toBe($flag->getKey());
    }

    public function test_search_refills_a_page_after_hits_fail_the_current_visibility_check(): void
    {
        $ids = [];
        for ($index = 0; $index < 5; $index++) {
            $topic = $this->topic('Refill '.$index);
            $ids[] = (string) $topic->first_message_id;
            ForumSearchDocument::query()->where('message_id', $topic->first_message_id)
                ->update(['created_at' => '2026-01-0'.(5 - $index).' 00:00:00']);
        }
        // Simulate posts withheld between the SQL page read and the mandatory
        // current visibility check, without weakening the SQL listing predicate.
        $viewers = Mockery::mock(ViewerMessageReader::class);
        $viewers->shouldReceive('visibilityOf')->andReturnUsing(static function ($space, $viewer, array $references) use ($ids): array {
            $visible = [];
            foreach ($references as $reference) {
                $visible[$reference->message->value] = in_array($reference->message->value, array_slice($ids, 0, 3), true)
                    ? MessageReadVisibility::Withheld : MessageReadVisibility::Visible;
            }

            return $visible;
        });
        app()->instance(ViewerMessageReader::class, $viewers);
        $search = app(ForumSearch::class);
        $space = SpaceId::from('forum');
        $first = $search->search(new ForumSearchQuery($space, $this->viewer(), 'needle', limit: 1));
        expect(array_map(static fn ($hit): string => $hit->messageId->value, $first->items))->toBe([$ids[3]])
            ->and($first->nextCursor)->not->toBeNull();
        $next = $search->search(new ForumSearchQuery($space, $this->viewer(), 'needle', cursor: $first->nextCursor, limit: 1));
        expect(array_map(static fn ($hit): string => $hit->messageId->value, $next->items))->toBe([$ids[4]])
            ->and($next->nextCursor)->toBeNull();
    }

    public function test_unknown_facets_never_widen_search_or_feed_and_author_keeps_its_type(): void
    {
        $this->topic();
        $space = SpaceId::from('forum');
        foreach ([['categorySlug' => 'missing'], ['tagSlug' => 'missing']] as $facet) {
            $feed = app(ForumFeedReader::class)->paginate(new ForumFeedQuery($space, $this->viewer(), ...$facet));
            $hits = app(ForumSearch::class)->search(new ForumSearchQuery($space, $this->viewer(), ...$facet));
            expect($feed->items)->toBe([])->and($feed->nextCursor)->toBeNull()
                ->and($hits->items)->toBe([])->and($hits->nextCursor)->toBeNull();
        }
        $search = app(ForumSearch::class);
        expect($search->search(new ForumSearchQuery($space, $this->viewer(), author: ActorRef::of('bot', self::OWNER)))->items)->toBe([])
            ->and($search->search(new ForumSearchQuery($space, $this->viewer(), author: ActorRef::of('user', self::OWNER)))->items)->toHaveCount(1);
    }

    public function test_criteria_and_configured_bounds_reject_invalid_input_rather_than_clamp_ports(): void
    {
        $space = SpaceId::from('forum');
        foreach ([0, -1, 101] as $limit) {
            expect(fn () => new ForumFeedQuery($space, $this->viewer(), limit: $limit))->toThrow(InvalidArgumentException::class)
                ->and(fn () => new ForumSearchQuery($space, $this->viewer(), limit: $limit))->toThrow(InvalidArgumentException::class);
        }
        foreach (['', 'not canonical', str_repeat('a', 256), "bad\xff"] as $slug) {
            expect(fn () => new ForumTopicQuery($space, $this->viewer(), $slug))->toThrow(InvalidArgumentException::class);
        }
        expect(new ForumSearchQuery($space, $this->viewer(), ' '.str_repeat('я', 255).' '))->term->toBe(str_repeat('я', 255));
        expect(fn () => new ForumSearchQuery($space, $this->viewer(), str_repeat('я', 256)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => new ForumFeedQuery($space, $this->viewer(), tagSlug: ''))->toThrow(InvalidArgumentException::class)
            ->and(fn () => new ForumSearchQuery($space, $this->viewer(), categorySlug: str_repeat('я', 128)))->toThrow(InvalidArgumentException::class);
        app()->instance(PaginationLimits::class, new PaginationLimits(20, 2));
        expect(fn () => app(ForumFeedReader::class)->paginate(new ForumFeedQuery($space, $this->viewer(), limit: 3)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(ForumSearch::class)->search(new ForumSearchQuery($space, $this->viewer(), limit: 3)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(ForumFeedReader::class)->paginate(new ForumFeedQuery(SpaceId::from('default'), $this->viewer(), limit: 1)))->toThrow(InvalidArgumentException::class);
    }

    public function test_feed_hydration_is_batched_and_does_not_lazy_load_as_page_size_grows(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->topic('batch '.$i);
        }
        $reader = app(ForumFeedReader::class);
        $connection = (new ForumTopic)->getConnection();
        Model::preventLazyLoading();

        try {
            $counts = [];
            foreach ([1, 5] as $limit) {
                $connection->enableQueryLog();
                $connection->flushQueryLog();
                $page = $reader->paginate(new ForumFeedQuery(SpaceId::from('forum'), $this->viewer(), limit: $limit));
                expect($page->items)->toHaveCount($limit);
                $counts[] = count($connection->getQueryLog());
                $connection->disableQueryLog();
            }
            expect($counts[1])->toBe($counts[0])->toBeLessThanOrEqual(14);

            if (function_exists('chatomConformanceProof')) {
                chatomConformanceProof('packages/forum/tests/Contract/ForumReadPortsContractTest.php::test_feed_hydration_is_batched_and_does_not_lazy_load_as_page_size_grows', 'forum-read-ports/v1', [
                    'query_counts_by_limit' => ['1' => $counts[0], '5' => $counts[1]], 'lazy_loading_prevented' => Model::preventsLazyLoading(),
                    'outcome' => 'accepted', 'diagnostic' => '',
                ]);
            }
        } finally {
            Model::preventLazyLoading(false);
            $connection->disableQueryLog();
        }
    }

    public function test_approved_channel_batch_reads_once_in_caller_order_and_rejects_unbounded_input(): void
    {
        $a = $this->topic('batch first');
        $b = $this->topic('batch second');
        $reader = app(ChannelSnapshotReader::class);
        $space = SpaceId::from('forum');
        $first = ChannelId::from((string) $a->channel_id);
        $second = ChannelId::from((string) $b->channel_id);
        $missing = ChannelId::from('ffffffff-ffff-4fff-8fff-ffffffffffff');
        $connection = (new ForumChannel)->getConnection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $batch = $reader->findMany($space, [$second, $missing, $first, $second]);
        expect(count($connection->getQueryLog()))->toBe(1);
        $connection->disableQueryLog();
        expect(array_map(static fn ($view) => $view->id, $batch))->toEqual([$second, $first])
            ->and($reader->findMany($space, []))->toBe([])
            ->and(fn () => $reader->findMany($space, array_fill(0, 101, $first)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $reader->findMany($space, [$first->value]))->toThrow(InvalidArgumentException::class);
        ForumChannel::query()->whereKey($a->channel_id)->delete();
        expect($reader->findMany($space, [$first]))->toBe([])->and($batch[1]->id)->toEqual($first);
    }

    public function test_relevance_honors_every_requested_bound_and_keeps_its_explicit_cursor_contract(): void
    {
        $best = $this->topic('best rank', str_repeat('rankproof ', 12));
        $middle = $this->topic('middle rank', 'rankproof middle');
        $newest = $this->topic('newest rank', 'rankproof newest');
        foreach ([[$best, '2026-01-01'], [$middle, '2026-01-02'], [$newest, '2026-01-03']] as [$topic, $date]) {
            ForumSearchDocument::query()->where('message_id', $topic->first_message_id)->update(['created_at' => $date.' 00:00:00']);
        }
        $reader = app(ForumSearch::class);
        $space = SpaceId::from('forum');
        $pgsql = (new ForumSearchDocument)->getConnection()->getDriverName() === 'pgsql';
        $expected = array_map(static fn (ForumTopic $topic): string => (string) $topic->first_message_id,
            $pgsql ? [$best, $newest, $middle] : [$newest, $middle, $best]);
        foreach ([1, 2, 3] as $limit) {
            $page = $reader->search(new ForumSearchQuery($space, $this->viewer(), 'rankproof', sort: ForumSearchOrder::Relevance, limit: $limit));
            expect(array_map(static fn ($hit): string => $hit->messageId->value, $page->items))->toBe(array_slice($expected, 0, $limit));
            expect($page->hasMore())->toBe(! $pgsql && $limit < 3);
        }
        $recent = $reader->search(new ForumSearchQuery($space, $this->viewer(), 'rankproof', limit: 1));

        if ($pgsql) {
            $payload = json_decode(explode('.', base64_decode(strtr($recent->nextCursor, '-_', '+/'), true), 2)[1], true, flags: JSON_THROW_ON_ERROR);
            $scope = str_replace('"sort":"recent"', '"sort":"relevance"', $payload['s']);
            $cursor = app(ScopedCursorCodec::class)->encode($scope, $payload['c']);

            try {
                $reader->search(new ForumSearchQuery($space, $this->viewer(), 'rankproof', sort: ForumSearchOrder::Relevance, cursor: $cursor, limit: 1));
                $this->fail('PostgreSQL relevance must reject a correctly scoped continuation.');
            } catch (ValidationException $error) {
                expect($error->errors())->toBe(['cursor' => ['invalid_cursor']]);
            }
        } else {
            $first = $reader->search(new ForumSearchQuery($space, $this->viewer(), 'rankproof', sort: ForumSearchOrder::Relevance, limit: 1));
            $next = $reader->search(new ForumSearchQuery($space, $this->viewer(), 'rankproof', sort: ForumSearchOrder::Relevance, cursor: $first->nextCursor, limit: 1));
            expect($next->items[0]->messageId->value)->toBe($expected[1]);
        }
    }
}
