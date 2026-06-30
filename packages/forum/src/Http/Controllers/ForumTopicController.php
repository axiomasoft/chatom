<?php

declare(strict_types=1);

namespace Chatom\Forum\Http\Controllers;

use Chatom\Chatom;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Forum\Actions\CreateTopicAction;
use Chatom\Forum\Data\CreateTopicCommand;
use Chatom\Forum\Http\Requests\CreateTopicRequest;
use Chatom\Forum\Http\Resources\ForumTopicResource;
use Chatom\Forum\Models\ForumTopic;
use Chatom\Forum\Repositories\ForumTopicReadRepository;
use Chatom\Forum\Services\ForumTopicAuthorization;
use Chatom\Http\Controllers\Controller;
use Chatom\Http\Resources\MessageResource;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Chatom\Services\Extensions\MessageExtensionResolver;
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
    public function __construct(
        private readonly Chatom $chatom,
        private readonly CreateTopicAction $createTopic,
        private readonly ForumTopicReadRepository $topics,
        private readonly ForumTopicAuthorization $authorization,
        private readonly PanelPolicyResolver $policies,
        private readonly MessageExtensionResolver $extensions,
    ) {}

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

        $this->authorizeOrFail($this->policies->forChannel($channel)->view($this->actor($request), $channel));

        /** @var CursorPaginator<int, Message> $posts */
        $posts = $this->chatom->messages()->history(
            channel: $channel,
            cursor: $this->cursor($request),
            limit: $this->paginationLimit($request),
        );

        // Batch-resolve the page's extensions[] once (one query per stateful kind,
        // no N+1), mirroring MessageController::index, then stash each resolved set
        // onto its message resource so the collection never per-message resolves.
        $resolved = $this->extensions->resolveMany(
            messages: $posts->items(),
            panel: $this->panel($request),
        );

        $posts->through(
            fn (Message $message): MessageResource => MessageResource::make($message)
                ->withResolvedExtensions($resolved[(string) $message->getKey()] ?? []),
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
}
