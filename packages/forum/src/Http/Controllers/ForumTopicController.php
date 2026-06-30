<?php

declare(strict_types=1);

namespace Chatom\Forum\Http\Controllers;

use Chatom\Chatom;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Forum\Actions\CreateTopicAction;
use Chatom\Forum\Data\CreateTopicCommand;
use Chatom\Forum\Http\Requests\CreateTopicRequest;
use Chatom\Forum\Http\Resources\ForumPostVote;
use Chatom\Forum\Http\Resources\ForumTopicResource;
use Chatom\Forum\Models\ForumMessageVoteStat;
use Chatom\Forum\Models\ForumTopic;
use Chatom\Forum\Repositories\ForumCategoryReadRepository;
use Chatom\Forum\Repositories\ForumPostReadRepository;
use Chatom\Forum\Repositories\ForumTagReadRepository;
use Chatom\Forum\Repositories\ForumTopicReadRepository;
use Chatom\Forum\Repositories\ForumVoteReadRepository;
use Chatom\Forum\Services\ForumTopicAuthorization;
use Chatom\Http\Controllers\Controller;
use Chatom\Http\Resources\MessageResource;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Chatom\Services\Extensions\MessageExtensionResolver;
use Chatom\Services\Viewer\ViewerProjection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for forum topics. Writes go through CreateTopicAction (the only
 * transactional boundary), reads through the ForumTopicReadRepository and core's
 * MessageService (the existing cursor-paginated history). Authorization for create
 * flows through the forum_topic grant matrix (ForumTopicAuthorization); reads
 * respect channel visibility via the panel channel policy. No Eloquent calls live
 * here.
 */
final class ForumTopicController extends Controller
{
    /**
     * Sentinel id used when a filter slug resolves to no category/tag: it cannot
     * equal any real key, so the list returns an empty page rather than ignoring the
     * filter (an unknown ?category=/?tag= must NOT silently widen the result).
     */
    private const NO_MATCH = '__chatom_forum_no_match__';

    public function __construct(
        private readonly Chatom $chatom,
        private readonly CreateTopicAction $createTopic,
        private readonly ForumTopicReadRepository $topics,
        private readonly ForumCategoryReadRepository $categories,
        private readonly ForumTagReadRepository $tags,
        private readonly ForumTopicAuthorization $authorization,
        private readonly PanelPolicyResolver $policies,
        private readonly MessageExtensionResolver $extensions,
        private readonly ViewerProjection $viewerProjection,
        private readonly ForumPostReadRepository $posts,
        private readonly ForumVoteReadRepository $votes,
    ) {}

    /**
     * The filtered topic list (read), in latest order (newest first; hot/top arrives
     * in a later slice). Optional ?category=<slug>&tag=<slug> narrow WHICH topics
     * appear — never their VISIBILITY: category-first security keeps visibility on the
     * category ACL, and a tag never gates who may SEE a topic. An unknown filter slug
     * yields an empty page (no match), not a 404.
     */
    public function index(Request $request): JsonResponse
    {
        $topics = $this->topics->list(
            categoryId: $this->categoryIdFromQuery($request),
            tagId: $this->tagIdFromQuery($request),
            cursor: $this->cursor($request),
            limit: $this->paginationLimit($request),
        );

        return ForumTopicResource::collection($topics)->response();
    }

    /**
     * Open a topic (write). The forum_topic CreateTopic grant for the configured
     * creator role gates this — an unauthorized actor gets 403, no ad-hoc role
     * check. The Action atomically creates the channel, the topic row and the
     * first post.
     */
    public function store(CreateTopicRequest $request): JsonResponse
    {
        $this->authorizeOrFail(
            $this->authorization->canCreateTopic(),
            exception: ActionNotAllowedException::class,
        );

        $topic = $this->createTopic->execute(new CreateTopicCommand(
            title: $request->title(),
            author: $this->actor($request),
            body: $request->body(),
            content: $request->contentDocument(),
            forumMode: $request->forumMode(),
            panel: $this->panel($request),
            categorySlug: $request->categorySlug(),
            tagSlugs: $request->tagSlugs(),
        ));

        return ForumTopicResource::make($topic)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * A topic by slug plus its flat post list (read, view-authorized). The post
     * list reuses core's cursor-paginated channel history; visibility is enforced
     * through the panel channel policy on the topic's channel.
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->resolveChannel($request, (string) $topic->channel_id);

        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($channel)->view($actor, $channel));

        $posts = $this->resolvePosts($request, $channel);

        $panel = $this->panel($request);

        // Batch-resolve the page's extensions[] once (one query per stateful kind,
        // no N+1), mirroring MessageController::index, then stash each resolved set
        // onto its message resource so the collection never per-message resolves.
        $resolved = $this->extensions->resolveMany(
            messages: $posts->items(),
            panel: $panel,
        );

        // Batch-compute the acting viewer's per-viewer projection for the page
        // (own_reactions + per-extension viewer state) alongside the shared
        // extensions, keyed by the acting actor — viewer-scoped, never stored (OQ#4).
        $viewerState = $this->viewerProjection->forPage(
            messages: $posts->items(),
            viewer: $actor,
            panel: $panel,
        );

        // Forum votes are NOT a core extension, so they do NOT flow through
        // ViewerProjection. Add the forum vote alongside it, BATCHED: one query for the
        // viewer's own votes across the page and one for the shared aggregates (no
        // N+1). The per-viewer myVote is merged under viewer_state.vote (correct per
        // distinct viewer); the shared score/up/down rides on the post resource.
        $messageIds = array_map(
            static fn (Message $message): string => (string) $message->getKey(),
            $posts->items(),
        );

        $ownVotes = $this->votes->ownVotesForViewer(
            messageIds: $messageIds,
            memberId: (string) $actor->getChatomId(),
        );

        $voteStats = $this->votes->statsForMessages(messageIds: $messageIds);

        $posts->through(
            fn (Message $message): MessageResource => MessageResource::make($message)
                ->withResolvedExtensions($resolved[(string) $message->getKey()] ?? [])
                ->withViewerState($this->mergeVoteState(
                    state: $viewerState[(string) $message->getKey()] ?? [],
                    messageId: (string) $message->getKey(),
                    ownVotes: $ownVotes,
                    voteStats: $voteStats,
                ))
                ->withPanelExtras(ForumPostVote::extra(
                    messageId: (string) $message->getKey(),
                    voteStats: $voteStats,
                )),
        );

        // Nest the FULL paginated posts envelope (data + cursor meta/links) under
        // `posts`. Embedding MessageResource::collection() directly via additional()
        // serializes the CursorPaginator to a bare array and DROPS meta.next_cursor;
        // taking the collection's own response payload preserves the cursor so the
        // client can page (acceptance: posts.meta.next_cursor present).
        $postsEnvelope = MessageResource::collection($posts)
            ->response($request)
            ->getData(assoc: true);

        return ForumTopicResource::make($topic)
            ->additional(['posts' => $postsEnvelope])
            ->response();
    }

    /**
     * Resolve a route-bound topic by slug through the read repository, 404 on
     * absence. The controller never queries Eloquent directly.
     */
    private function resolveTopic(string $slug): ForumTopic
    {
        $topic = $this->topics->findBySlug($slug);

        if ($topic === null) {
            throw new ChannelNotFoundException("Unknown forum topic [{$slug}].");
        }

        return $topic;
    }

    /**
     * Resolve the topic's post page (read). The DEFAULT is flat sequence order via
     * core's cursor-paginated channel history; ?sort=best switches to the forum vote
     * ranking (forum_message_vote_stats.wilson DESC) via the forum post repository.
     * Only `best` overrides the default — any other value keeps the flat order intact.
     *
     * @return CursorPaginator<int, Message>
     */
    private function resolvePosts(Request $request, Channel $channel): CursorPaginator
    {
        if ($request->query('sort') === 'best') {
            return $this->posts->best(
                channelId: (string) $channel->getKey(),
                cursor: $this->cursor($request),
                limit: $this->paginationLimit($request),
                panel: $channel->getAttribute('panel'),
            );
        }

        return $this->chatom->messages()->history(
            channel: $channel,
            cursor: $this->cursor($request),
            limit: $this->paginationLimit($request),
        );
    }

    /**
     * Merge the forum vote into the message's viewer_state alongside the core
     * own_reactions + extension state: viewer_state.vote = { myVote, score, up_count,
     * down_count }, the per-viewer optimistic-UI truth (myVote is viewer-scoped, the
     * aggregate is shared). A post the viewer never voted on still gets the block (with
     * myVote=0) when it carries any votes, so the client always has the shared score.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $ownVotes
     * @param  array<string, ForumMessageVoteStat>  $voteStats
     * @return array<string, mixed>
     */
    private function mergeVoteState(array $state, string $messageId, array $ownVotes, array $voteStats): array
    {
        $stat = $voteStats[$messageId] ?? null;

        $state['vote'] = [
            'myVote' => $ownVotes[$messageId] ?? 0,
            'score' => $stat !== null ? (int) $stat->score : 0,
            'up_count' => $stat !== null ? (int) $stat->up_count : 0,
            'down_count' => $stat !== null ? (int) $stat->down_count : 0,
        ];

        return $state;
    }

    /**
     * Resolve the topic's channel through the channel service (panel-aware read),
     * 404 on absence.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->chatom->channels()->find(id: $id, panel: $this->panel($request));

        if ($channel === null) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }

    /**
     * Resolve the ?category=<slug> filter to a category id, or null when absent. An
     * unknown slug resolves to a sentinel that matches nothing (empty page), keeping
     * the list a filter — not a 404.
     */
    private function categoryIdFromQuery(Request $request): ?string
    {
        $slug = $request->query('category');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $category = $this->categories->findBySlug($slug);

        return $category !== null ? (string) $category->id : self::NO_MATCH;
    }

    /**
     * Resolve the ?tag=<slug> filter to a tag id, or null when absent. An unknown
     * slug resolves to a sentinel that matches nothing (empty page).
     */
    private function tagIdFromQuery(Request $request): ?string
    {
        $slug = $request->query('tag');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $tag = $this->tags->findBySlug($slug);

        return $tag !== null ? (string) $tag->id : self::NO_MATCH;
    }
}
