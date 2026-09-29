<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Http\Controllers;

use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\ReadState\Internal\Actions\MarkTopicReadAction;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Http\Requests\MarkTopicReadRequest;
use Chatom\Forum\ReadState\Internal\Http\Resources\ForumTopicReadStateResource;
use Chatom\Forum\ReadState\Internal\Services\ForumReadStateAuthorization;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as HttpController;

/**
 * Thin HTTP entry for forum topic read-tracking. The single write (POST
 * /forum/topics/{slug}/read) goes through MarkTopicReadAction (the only transactional
 * boundary); authorization flows through the member path
 * (ForumReadStateAuthorization::canRead) — the reader must be an active MEMBER of the
 * topic channel, a non-member gets a 403 (a no-actor request 401s at the chatom.user
 * middleware). No Eloquent calls live here: the topic is resolved through the read
 * repository and the channel through the channel service.
 */
final class ForumReadStateController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ChannelLookup $channels,
        private readonly MarkTopicReadAction $markRead,
        private readonly ForumTopicReadRepository $topics,
        private readonly ForumReadStateAuthorization $authorization,
    ) {}

    /**
     * Advance the acting viewer's read watermark on a topic FORWARD-ONLY. The body
     * carries either post_number or message_id; a message_id not in the topic is a 422
     * (the Action's guard). Membership on the topic channel is required — a non-member
     * gets a 403.
     */
    public function store(MarkTopicReadRequest $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->resolveChannel($request, (string) $topic->channel_id);

        $reader = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canRead(channel: $channel, actor: $reader),
            exception: ActionNotAllowedException::class,
        );

        $state = $this->markRead->execute(new MarkTopicReadCommand(
            channel: $channel,
            reader: $reader,
            postNumber: $request->postNumber(),
            messageId: $request->messageId(),
        ));

        return ForumTopicReadStateResource::make($state)->response();
    }

    /**
     * Resolve a route-bound topic by slug through the read repository, 404 on absence.
     * The controller never queries Eloquent directly.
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
     * Resolve the topic's channel through the channel service (space-aware read), 404
     * on absence.
     */
    private function resolveChannel(MarkTopicReadRequest $request, string $id): Channel
    {
        $channel = $this->channels->find(id: $id, space: $this->space($request));

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
