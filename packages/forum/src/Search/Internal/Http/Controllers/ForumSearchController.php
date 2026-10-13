<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Http\Controllers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Search\Internal\Data\ForumSearchQuery;
use Chatom\Forum\Search\Internal\Data\ForumSearchResults;
use Chatom\Forum\Search\Internal\Http\Requests\SearchRequest;
use Chatom\Forum\Search\Internal\Http\Resources\ForumSearchResultResource;
use Chatom\Forum\Search\Internal\Services\ForumSearchService;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\MessageVisibility;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Routing\Controller as HttpController;

/**
 * Thin HTTP entry for forum search. It resolves the request's facet SLUGS to ids
 * (category/tag) through the taxonomy read repositories, assembles a fully-resolved
 * ForumSearchQuery and hands it to the read-only ForumSearchService, which picks the
 * portable read path (recent cursor page, or a pgsql relevance top-N). Results render as
 * ForumSearchResultResource. No Eloquent calls live here.
 *
 * An unknown ?category=/?tag= slug resolves to a no-match sentinel (empty page), so a
 * bad facet narrows to nothing rather than being silently ignored — the same discipline
 * as the topic list.
 */
final class ForumSearchController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ForumSearchService $search,
        private readonly ForumCategoryReadRepository $categories,
        private readonly ForumTagReadRepository $tags,
    ) {}

    /**
     * Run a forum search (read). q is the free-text term (FTS on PostgreSQL, a portable
     * LIKE scan on sqlite/mysql); category/tag/author/solved are facets; sort picks the
     * order (default recent = cursor-paginated and stable across pages). Hidden/pending
     * posts are excluded from results (the search visibility gate), except in the
     * channels the viewer moderates, where MessageVisibility::forViewer() decides.
     */
    public function search(SearchRequest $request): JsonResponse
    {
        // Hits come only from topic channels the viewer may view, the boundary of a topic page, so a search never
        // reveals a topic it could not open.
        $viewable = $this->viewableChannelIds($request);
        $query = new ForumSearchQuery(
            term: $request->term(),
            categoryId: $this->categoryId($request),
            tagId: $this->tagId($request),
            authorId: $request->authorId() === null ? null : ActorRef::of('user', $request->authorId()),
            solved: $request->solved(),
            sort: $request->sort(),
            // What every member is shown; the channels the viewer moderates add their withheld posts.
            visibility: MessageVisibility::stream(),
            channelIds: $viewable,
            moderated: $this->moderated($request, $viewable),
        );

        $results = $this->search->search(
            query: $query,
            cursor: $this->cursor($request, $this->listScope($request, 'forum-search', 'results')),
            limit: $this->paginationLimit($request) ?? 20,
        );

        return $this->respond($results, $request);
    }

    /**
     * What the viewer is shown in each viewable channel they moderate: MessageVisibility::forViewer() decides per
     * channel, so a moderator of some topic channels finds the withheld posts of those and no others.
     *
     * @param  Builder<ChannelMember>|list<string>  $viewable
     * @return array<int|string, MessageVisibility>
     */
    private function moderated(SearchRequest $request, Builder|array $viewable): array
    {
        $space = resolve(SpaceDefinitions::class)->get(SpaceId::from($this->space($request) ?? 'default'));
        /** @var class-string<Channel> $class */
        $class = $space->model('channel');
        $model = new $class;
        $viewer = $this->actor($request);
        $moderated = [];

        foreach ($model->newQuery()->whereIn($model->getKeyName(), $viewable)->lazyById() as $channel) {
            $visibility = MessageVisibility::forViewer($viewer, $channel);

            if ($visibility->includesWithheld) {
                /** @var int|string $key Persisted channel primary key. */
                $key = $channel->getKey();
                $moderated[(string) $key] = $visibility;
            }
        }

        return $moderated;
    }

    /**
     * Render the results envelope: the cursor-paginated collection for the default recent
     * sort (preserving meta.next_cursor so the client can page), or a bare bounded
     * collection for the pgsql relevance top-N (which is deliberately not cursor-paged).
     */
    private function respond(ForumSearchResults $results, SearchRequest $request): JsonResponse
    {
        if ($results->isPaginated() && $results->page instanceof CursorPaginator) {
            return ForumSearchResultResource::collection($results->page)->response($request);
        }

        return ForumSearchResultResource::collection($results->topN ?? collect())->response($request);
    }

    /**
     * Resolve the ?category=<slug> facet to a category id, or null when absent. An unknown
     * slug resolves to a no-match sentinel (empty page), keeping search a filter — not a
     * 404.
     */
    private function categoryId(SearchRequest $request): ?string
    {
        $slug = $request->categorySlug();

        if ($slug === null) {
            return null;
        }

        $category = $this->categories->findBySlug($slug);

        return $category instanceof ForumCategory ? (string) $category->id : ForumSearchQuery::noMatch();
    }

    /**
     * Resolve the ?tag=<slug> facet to a tag id, or null when absent. An unknown slug
     * resolves to a no-match sentinel (empty page).
     */
    private function tagId(SearchRequest $request): ?string
    {
        $slug = $request->tagSlug();

        if ($slug === null) {
            return null;
        }

        $tag = $this->tags->findBySlug($slug);

        return $tag instanceof ForumTag ? (string) $tag->id : ForumSearchQuery::noMatch();
    }
}
