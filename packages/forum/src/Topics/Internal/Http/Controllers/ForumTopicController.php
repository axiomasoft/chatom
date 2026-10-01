<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Moderation\Internal\Persistence\ForumPostReadRepository;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Forum\Ranking\Internal\Enums\ForumFeedSort;
use Chatom\Forum\ReadState\Internal\Http\Resources\ForumTopicViewerState;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Forum\Topics\Internal\Actions\AcceptAnswerAction;
use Chatom\Forum\Topics\Internal\Actions\CreateTopicAction;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Http\Requests\AcceptAnswerRequest;
use Chatom\Forum\Topics\Internal\Http\Requests\CreateTopicRequest;
use Chatom\Forum\Topics\Internal\Http\Resources\ForumPostAccepted;
use Chatom\Forum\Topics\Internal\Http\Resources\ForumTopicResource;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Forum\Topics\Internal\Services\ForumTopicAuthorization;
use Chatom\Forum\Votes\Internal\Http\Resources\ForumPostVote;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteReadRepository;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Models\Message;
use Chatom\Messages\ViewerProjection;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Routing\Controller as HttpController;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for forum topics. Writes go through Actions — CreateTopicAction and
 * AcceptAnswerAction, each its own transactional boundary — reads through the
 * ForumTopicReadRepository and core's MessageService (the existing cursor-paginated
 * history). Authorization flows through the forum_topic grant matrix
 * (ForumTopicAuthorization); reads respect channel visibility via the space channel
 * policy. No Eloquent calls live here.
 */
final class ForumTopicController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ChannelLookup $channels,
        private readonly CreateTopicAction $createTopic,
        private readonly AcceptAnswerAction $acceptAnswer,
        private readonly ForumTopicReadRepository $topics,
        private readonly ForumCategoryReadRepository $categories,
        private readonly ForumTagReadRepository $tags,
        private readonly ForumTopicAuthorization $authorization,
        private readonly ChannelPolicies $policies,
        private readonly ViewerProjection $viewerProjection,
        private readonly ForumVoteReadRepository $votes,
        private readonly MessageLookup $messages,
        private readonly ForumReadStateReadRepository $readState,
        private readonly ForumPostReadRepository $posts,
        private readonly ForumModerationAuthorization $moderation,
        private readonly Messages $messageViews,
    ) {}

    /**
     * The filtered, sorted topic list (read). Optional ?sort=hot|top|latest|new picks
     * the feed order (absent/unknown keeps the default, newest-first); optional
     * ?category=<slug>&tag=<slug> narrow WHICH topics appear — never their VISIBILITY:
     * category-first security keeps visibility on the category ACL, and a tag never
     * gates who may SEE a topic. Sort composes with the filters. An unknown filter slug
     * yields an empty page (no match), not a 404.
     */
    public function index(Request $request): JsonResponse
    {
        $topics = $this->topics->list(
            categoryId: $this->categoryIdFromQuery($request),
            tagId: $this->tagIdFromQuery($request),
            sort: $this->sortFromQuery($request),
            cursor: $this->cursor($request, $this->listScope($request, 'forum-topics', 'index')),
            limit: $this->paginationLimit($request),
        );

        // Per-viewer UNREAD indicator, BATCHED across the whole page: one query for the
        // viewer's watermarks (WHERE member_id=? AND channel_id IN (...)), one grouped
        // query for each topic's latest post ordinal, one for the viewer's muted topics
        // — no per-topic N+1. The indicator is DERIVED from the watermark vs the latest
        // post (unread / new-since), suppressed for a muted topic, and merged SPARSELY
        // into each topic resource's viewer_state (null when nothing is unread), correct
        // per DISTINCT viewer.
        $viewer = $this->actor($request);
        $memberId = app(ActorDirectory::class)->refOf($viewer);

        $channelIds = array_map(
            static fn (ForumTopic $topic): string => (string) $topic->channel_id,
            $topics->items(),
        );

        $watermarks = $this->readState->watermarksFor(memberId: $memberId, channelIds: $channelIds);
        $latestPostNumbers = $this->readState->latestPostNumbersFor(channelIds: $channelIds);
        $mutedChannelIds = $this->readState->mutedTopicChannelIds(memberId: $memberId, channelIds: $channelIds);

        $topics->through(
            fn (ForumTopic $topic): ForumTopicResource => ForumTopicResource::make($topic)
                ->withViewerState(ForumTopicViewerState::forTopic(
                    channelId: (string) $topic->channel_id,
                    watermarks: $watermarks,
                    latestPostNumbers: $latestPostNumbers,
                    mutedChannelIds: $mutedChannelIds,
                )),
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
            space: $this->space($request),
            categorySlug: $request->categorySlug(),
            tagSlugs: $request->tagSlugs(),
        ));

        return ForumTopicResource::make($topic)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Accept a post as the topic's answer (write). Authorization goes through the
     * member+grant path (ForumTopicAuthorization::canAcceptAnswer): the acting member
     * must be a member of the topic channel WITH the AcceptAnswer grant — a non-member
     * or a member lacking it gets a 403, no ad-hoc role check. The Action atomically
     * verifies the post belongs to the topic's channel (else 422) and moves the single
     * accepted-answer pointer, stamping who/when and flagging needs_rerank. Idempotent:
     * re-accepting the same post re-stamps, accepting another switches the pointer.
     */
    public function accept(AcceptAnswerRequest $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->resolveChannel($request, (string) $topic->channel_id);

        $actor = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canAcceptAnswer(channel: $channel, actor: $actor),
            exception: ActionNotAllowedException::class,
        );

        $message = $this->resolveMessage($request, $request->messageId());

        $topic = $this->acceptAnswer->execute(new AcceptAnswerCommand(
            topic: $topic,
            message: $message,
            acceptor: $actor,
        ));

        return ForumTopicResource::make($topic)->response();
    }

    /**
     * A topic by slug plus its flat post list (read, view-authorized). The post
     * list reuses core's cursor-paginated channel history; visibility is enforced
     * through the space channel policy on the topic's channel.
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->resolveChannel($request, (string) $topic->channel_id);

        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($channel)->view($actor, $channel));

        // A moderator (DeleteAnyMessage on the topic channel) sees hidden posts (flagged
        // for review); a non-moderator's page excludes them. This is a ROW filter over the
        // SAME cursor key core uses (created_at + id), so paging stays stable per viewer —
        // a hidden post simply drops out, the cursor never shifts.
        $canModerate = $this->moderation->canModerate(channel: $channel, actor: $actor);

        $posts = $this->resolvePosts($request, $channel, includeHidden: $canModerate);

        $space = $this->space($request);

        $views = [];
        foreach ($this->messageViews->findMany(new FindMessages(
            messages: array_map(static fn (Message $message): MessageId => MessageId::from($message->getKey()), $posts->items()),
            space: SpaceId::from($space ?? 'default'),
            includeContributions: false,
        )) as $view) {
            $views[$view->id->value] = $view;
        }

        // Batch-compute the acting viewer's per-viewer projection for the page
        // (own_reactions + per-extension viewer state) alongside the shared
        // nodes, keyed by the acting actor — viewer-scoped, never stored (OQ#4).
        // channelId is passed so core also populates viewer_state.capabilities
        // (can_edit/can_delete, forum_topic grant matrix) — page-size-independent,
        // ONE membership cursor shared across the whole page (no per-post query).
        $viewerState = $this->viewerProjection->forPage(
            messages: $posts->items(),
            viewer: $actor,
            space: $space,
            channelId: (string) $channel->getKey(),
        );

        // can_accept is a FORUM concern (core's ViewerProjection knows nothing about
        // AcceptAnswer), computed ONCE per request through the SAME evaluator the
        // accept endpoint enforces (ForumTopicAuthorization::canAcceptAnswer) — never
        // reimplemented inline, never per-post (uniform across the whole page, since
        // every post on this page belongs to this topic's own channel).
        $canAccept = $this->authorization->canAcceptAnswer(channel: $channel, actor: $actor);

        // Forum votes are NOT a core extension, so they do NOT flow through
        // ViewerProjection. Add the forum vote alongside it, BATCHED: one query for the
        // viewer's own votes across the page and one for the shared aggregates (no
        // N+1). The per-viewer myVote is merged under viewer_state.vote (correct per
        // distinct viewer); the shared score/up/down rides on the post resource.
        $messageIds = array_map(
            static fn (Message $message): string => (string) $message->getKey(),
            array_values(array_filter($posts->items(), fn (Message $message): bool => isset($views[(string) $message->getKey()]))),
        );

        $ownVotes = $this->votes->ownVotesForViewer(
            messageIds: $messageIds,
            memberId: app(ActorDirectory::class)->refOf($actor),
        );

        $voteStats = $this->votes->statsForMessages(messageIds: $messageIds);

        // The topic's single accepted-answer pointer, read once from the already-loaded
        // topic (no extra query) — each post is flagged is_accepted against it below.
        $acceptedMessageId = $topic->accepted_message_id !== null
            ? (string) $topic->accepted_message_id
            : null;

        $postsResources = array_map(
            fn (Message $message): MessageResource => MessageResource::make($views[(string) $message->getKey()])
                ->withViewerState($this->mergeCanAccept(
                    state: $this->mergeVoteState(
                        state: $viewerState[(string) $message->getKey()] ?? [],
                        messageId: (string) $message->getKey(),
                        ownVotes: $ownVotes,
                    ),
                    canAccept: $canAccept,
                ))
                ->withSpaceExtras([
                    ...ForumPostVote::extra(
                        messageId: (string) $message->getKey(),
                        voteStats: $voteStats,
                    ),
                    ...ForumPostAccepted::extra(
                        messageId: (string) $message->getKey(),
                        acceptedMessageId: $acceptedMessageId,
                    ),
                ]),
            array_values(array_filter($posts->items(), fn (Message $message): bool => isset($views[(string) $message->getKey()]))),
        );

        // Nest the FULL paginated posts envelope (data + cursor meta/links) under
        // `posts`. Embedding MessageResource::collection() directly via additional()
        // serializes the CursorPaginator to a bare array and DROPS meta.next_cursor;
        // taking the collection's own response payload preserves the cursor so the
        // client can page (acceptance: posts.meta.next_cursor present).
        $postsEnvelope = MessageResource::collectionFromPage($posts, $postsResources)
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
            throw ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}].");
        }

        return $topic;
    }

    /**
     * Resolve the topic's post page (read): flat sequence order via the forum's
     * visibility-aware post history — core's cursor-paginated channel history plus the
     * moderation status filter (Hidden posts excluded for a non-moderator, kept for a
     * moderator). The cursor KEY is unchanged from core (created_at + id), so hiding a
     * post filters ROWS without shifting the paging key.
     *
     * Vote-quality ordering (?sort=best/hot/top) is deferred to the forum RANKING slice:
     * a joined, nullable aggregate (wilson) cannot be cursor-paged safely across
     * PostgreSQL/MySQL/SQLite (a SELECT alias is not visible in the cursor WHERE; a
     * nullable order key is unstable), so best-sort needs a MATERIALIZED,
     * cursor-addressable rank column it does not have yet.
     *
     * @return CursorPaginator<int, Message>
     */
    private function resolvePosts(Request $request, Channel $channel, bool $includeHidden): CursorPaginator
    {
        return $this->posts->history(
            channelId: (string) $channel->getKey(),
            includeHidden: $includeHidden,
            cursor: $this->cursor($request, $this->listScope($request, 'forum-posts', (string) $channel->getKey())),
            limit: $this->paginationLimit($request) ?? 50,
            space: $this->space($request),
        );
    }

    /**
     * Merge the VIEWER-SPECIFIC forum vote into the message's viewer_state alongside
     * the core own_reactions + extension state: viewer_state.vote = { myVote } — the
     * per-viewer optimistic-UI truth. Attached ONLY when the viewer has actually voted,
     * so a non-voter contributes no vote state and viewer_state stays sparse/null (the
     * projection contract — a viewer with no state gets a null viewer_state). The
     * SHARED score/up/down rides on the post resource (ForumPostVote::extra), NEVER
     * here, so a cached shared resource never carries one viewer's ballot.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $ownVotes
     * @return array<string, mixed>
     */
    private function mergeVoteState(array $state, string $messageId, array $ownVotes): array
    {
        $myVote = $ownVotes[$messageId] ?? 0;

        if ($myVote !== 0) {
            $state['vote'] = ['myVote' => $myVote];
        }

        return $state;
    }

    /**
     * Merge the topic-level can_accept capability into a post's viewer_state,
     * mirroring core's can_edit/can_delete: explicit-when-member, absent otherwise.
     * The capabilities block only exists when the viewer IS a member (core populated
     * can_edit/can_delete for it); when the viewer is not a member there is no
     * capabilities key at all, and we must NOT fabricate one just for can_accept —
     * viewer_state stays sparse (canAcceptAnswer is false for a non-member anyway, so
     * this never contradicts the invariant). can_accept is UNIFORM across the whole
     * page — a single canAcceptAnswer() evaluation reused for every post, never a
     * per-post authorization query.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function mergeCanAccept(array $state, bool $canAccept): array
    {
        if (! isset($state['capabilities']) || ! is_array($state['capabilities'])) {
            return $state;
        }

        $state['capabilities']['can_accept'] = $canAccept;

        return $state;
    }

    /**
     * Resolve the post to accept through the space-aware message repository, 404 on
     * absence. The controller never queries Eloquent directly; whether the post belongs
     * to THIS topic's channel is the Action's guard (a 422), not resolution.
     */
    private function resolveMessage(AcceptAnswerRequest $request, string $id): Message
    {
        $message = $this->messages->find(id: $id, space: $this->space($request));

        if ($message === null) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
        }

        return $message;
    }

    /**
     * Resolve the topic's channel through the channel service (space-aware read),
     * 404 on absence.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->channels->find(id: $id, space: $this->space($request));

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }

    /**
     * Resolve the ?sort= feed order (hot|top|latest|new), or null when absent/unknown
     * so the list keeps its unchanged default order. A plain enum map — no Eloquent.
     */
    private function sortFromQuery(Request $request): ?ForumFeedSort
    {
        $sort = $request->query('sort');

        return ForumFeedSort::fromRequest(is_string($sort) ? $sort : null);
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

        return $category !== null ? (string) $category->id : ForumTopicReadRepository::NO_MATCH;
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

        return $tag !== null ? (string) $tag->id : ForumTopicReadRepository::NO_MATCH;
    }
}
