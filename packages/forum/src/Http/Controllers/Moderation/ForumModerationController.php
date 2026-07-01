<?php

declare(strict_types=1);

namespace Chatom\Forum\Http\Controllers\Moderation;

use Chatom\Chatom;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\Messages\MessageNotFoundException;
use Chatom\Forum\Actions\Moderation\FlagPostAction;
use Chatom\Forum\Actions\Moderation\HidePostAction;
use Chatom\Forum\Actions\Moderation\ResolveFlagAction;
use Chatom\Forum\Actions\Moderation\RestorePostAction;
use Chatom\Forum\Data\Moderation\FlagPostCommand;
use Chatom\Forum\Data\Moderation\HidePostCommand;
use Chatom\Forum\Data\Moderation\RestorePostCommand;
use Chatom\Forum\Http\Concerns\ResolvesForumPanel;
use Chatom\Forum\Http\Requests\Moderation\FlagPostRequest;
use Chatom\Forum\Http\Requests\Moderation\HidePostRequest;
use Chatom\Forum\Http\Resources\Moderation\ForumFlagResource;
use Chatom\Forum\Models\Moderation\ForumFlag;
use Chatom\Forum\Models\Topics\ForumTopic;
use Chatom\Forum\Repositories\Moderation\ForumFlagReadRepository;
use Chatom\Forum\Repositories\Topics\ForumTopicReadRepository;
use Chatom\Forum\Services\Moderation\ForumModerationAuthorization;
use Chatom\Http\Controllers\Controller;
use Chatom\Http\Resources\MessageResource;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for post-hoc forum moderation — community flags, moderator
 * hide/restore, and the flag queue. Every write goes through an Action (the only
 * transactional boundary); authorization flows through ForumModerationAuthorization
 * (membership for a flag; membership + the DeleteAnyMessage grant for a moderator
 * action) — a denied actor gets a 403 ActionNotAllowedException, a non-authenticated one
 * a 401 from the chatom.user middleware. No Eloquent calls live here: the message is
 * resolved through the panel-aware MessageRepository, the channel through the channel
 * service, and the flag through the flag read repository.
 *
 * SCOPE: post-hoc moderation. The pre-publish PIPELINE (rate/content limits, approval-
 * first-N-posts, spam classifier) and the trust-band table are a DEFERRED 7b follow-up.
 */
final class ForumModerationController extends Controller
{
    use ResolvesForumPanel;

    public function __construct(
        private readonly Chatom $chatom,
        private readonly MessageRepository $messages,
        private readonly ForumTopicReadRepository $topics,
        private readonly ForumFlagReadRepository $flags,
        private readonly FlagPostAction $flagPost,
        private readonly HidePostAction $hidePost,
        private readonly RestorePostAction $restorePost,
        private readonly ResolveFlagAction $resolveFlag,
        private readonly ForumModerationAuthorization $authorization,
    ) {}

    /**
     * Flag (report) a post (write). Any active MEMBER of the topic channel may flag; a
     * non-member gets a 403, a non-authenticated request a 401. A member may flag a given
     * post ONCE — a repeat is an idempotent refresh, not an error. The Action verifies the
     * post belongs to a forum topic (else 422) and records the flag.
     */
    public function flag(FlagPostRequest $request, string $id): JsonResponse
    {
        $message = $this->resolveMessage($request, $id);
        $channel = $this->resolveChannel($request, (string) $message->getAttribute('channel_id'));

        $flagger = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canFlag(channel: $channel, actor: $flagger),
            exception: ActionNotAllowedException::class,
        );

        $flag = $this->flagPost->execute(new FlagPostCommand(
            message: $message,
            flagger: $flagger,
            reason: $request->reason(),
        ));

        return ForumFlagResource::make($flag)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Hide a post (moderator write). Grant-gated: the actor must be a member WITH the
     * DeleteAnyMessage grant — a non-moderator gets a 403. The Action sets the status to
     * Hidden, records an audit row (prev->new) and resolves any open flags on the post.
     */
    public function hide(HidePostRequest $request, string $id): JsonResponse
    {
        $message = $this->resolveMessage($request, $id);
        $channel = $this->resolveChannel($request, (string) $message->getAttribute('channel_id'));

        $actor = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canModerate(channel: $channel, actor: $actor),
            exception: ActionNotAllowedException::class,
        );

        $message = $this->hidePost->execute(new HidePostCommand(
            message: $message,
            actor: $actor,
            reasonCode: $request->reasonCode(),
            note: $request->note(),
        ));

        return MessageResource::make($message)->response();
    }

    /**
     * Restore a hidden post (moderator write). Grant-gated as hide. The Action reverts
     * the status to the value it held before the hide and records an audit row.
     */
    public function restore(Request $request, string $id): JsonResponse
    {
        $message = $this->resolveMessage($request, $id);
        $channel = $this->resolveChannel($request, (string) $message->getAttribute('channel_id'));

        $actor = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canModerate(channel: $channel, actor: $actor),
            exception: ActionNotAllowedException::class,
        );

        $message = $this->restorePost->execute(new RestorePostCommand(
            message: $message,
            actor: $actor,
        ));

        return MessageResource::make($message)->response();
    }

    /**
     * The open-flag queue for a topic (moderator read). Grant-gated: the actor must hold
     * the DeleteAnyMessage grant on the topic channel — a non-moderator gets a 403. Lists
     * the still-open flags on the topic's posts, cursor-paginated.
     */
    public function queue(Request $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->resolveChannel($request, (string) $topic->channel_id);

        $actor = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canModerate(channel: $channel, actor: $actor),
            exception: ActionNotAllowedException::class,
        );

        $messageIds = $this->postIdsOfTopic($request, $channel);

        $flags = $this->flags->openQueue(
            messageIds: $messageIds,
            cursor: $this->cursor($request),
            limit: $this->paginationLimit($request) ?? 50,
        );

        return ForumFlagResource::collection($flags)->response();
    }

    /**
     * Resolve a single open flag (moderator write). Grant-gated on the flagged post's
     * topic channel: the actor must hold DeleteAnyMessage — a non-moderator gets a 403.
     * The Action stamps the flag resolved and records an audit row; an already-resolved
     * flag is a 422.
     */
    public function resolve(Request $request, string $id): JsonResponse
    {
        $flag = $this->resolveFlagRow($id);
        $message = $this->resolveMessage($request, (string) $flag->getAttribute('message_id'));
        $channel = $this->resolveChannel($request, (string) $message->getAttribute('channel_id'));

        $actor = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canModerate(channel: $channel, actor: $actor),
            exception: ActionNotAllowedException::class,
        );

        $this->resolveFlag->execute(flag: $flag, resolver: $actor);

        return new JsonResponse(status: HttpResponse::HTTP_NO_CONTENT);
    }

    /**
     * The message ids of a topic's posts (a moderator page, hidden included), used to
     * narrow the flag queue to one topic. Resolved through core's panel-aware message
     * history — the controller never queries Eloquent directly.
     *
     * @return array<int, string>
     */
    private function postIdsOfTopic(Request $request, Channel $channel): array
    {
        $posts = $this->chatom->messages()->history(
            channel: $channel,
            cursor: null,
            limit: $this->paginationLimit($request),
        );

        return array_map(
            static fn (Message $message): string => (string) $message->getKey(),
            $posts->items(),
        );
    }

    /**
     * Resolve the route-bound message through the panel-aware repository, 404 on absence.
     */
    private function resolveMessage(Request $request, string $id): Message
    {
        $message = $this->messages->find(id: $id, panel: $this->panel($request));

        if ($message === null) {
            throw new MessageNotFoundException("Unknown chatom message [{$id}].");
        }

        return $message;
    }

    /**
     * Resolve the post's channel through the channel service (panel-aware read), 404 on
     * absence — the channel carries the membership + grant matrix the gates read.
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
     * Resolve the route-bound topic by slug through the read repository, 404 on absence.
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
     * Resolve the route-bound flag through the flag read repository, 404 on absence.
     */
    private function resolveFlagRow(string $id): ForumFlag
    {
        $flag = $this->flags->find($id);

        if ($flag === null) {
            throw new MessageNotFoundException("Unknown forum flag [{$id}].");
        }

        return $flag;
    }
}
