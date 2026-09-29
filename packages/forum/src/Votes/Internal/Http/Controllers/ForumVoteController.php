<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Http\Controllers;

use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Votes\Internal\Actions\CastVoteAction;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Http\Requests\CastVoteRequest;
use Chatom\Forum\Votes\Internal\Services\ForumVoteAuthorization;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Models\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as HttpController;

/**
 * Thin HTTP entry for forum post voting. The single write (POST
 * /forum/messages/{id}/vote) goes through CastVoteAction (the only transactional
 * boundary); authorization flows through ForumVoteAuthorization (channel membership +
 * the InteractWithExtension grant on the topic's channel type) — a non-member gets a
 * 403 ActionNotAllowedException. No Eloquent calls live here: the message is resolved
 * through the space-aware MessageRepository and the channel through the channel
 * service.
 */
final class ForumVoteController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ChannelLookup $channels,
        private readonly MessageLookup $messages,
        private readonly CastVoteAction $castVote,
        private readonly ForumVoteAuthorization $authorization,
    ) {}

    /**
     * Cast (or clear) the acting voter's up/down vote on a post and return the
     * per-viewer projection { myVote, score, up_count, down_count } — the optimistic-UI
     * truth. value=+1/-1 sets or switches the vote; value=0 clears it.
     */
    public function store(CastVoteRequest $request, string $id): JsonResponse
    {
        $message = $this->resolveMessage($request, $id);
        $channel = $this->resolveChannel($request, (string) $message->getAttribute('channel_id'));

        $voter = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canVote(channel: $channel, actor: $voter),
            exception: ActionNotAllowedException::class,
        );

        $projection = $this->castVote->execute(new CastVoteCommand(
            message: $message,
            voter: $voter,
            value: $request->value(),
        ));

        return new JsonResponse(['vote' => $projection->toArray()]);
    }

    /**
     * Resolve the route-bound message through the space-aware repository, 404 on
     * absence. The controller never queries Eloquent directly.
     */
    private function resolveMessage(CastVoteRequest $request, string $id): Message
    {
        $message = $this->messages->find(id: $id, space: $this->space($request));

        if ($message === null) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
        }

        return $message;
    }

    /**
     * Resolve the post's channel through the channel service (space-aware read), 404 on
     * absence — the channel carries the membership + grant matrix the vote gate reads.
     */
    private function resolveChannel(CastVoteRequest $request, string $id): Channel
    {
        $channel = $this->channels->find(id: $id, space: $this->space($request));

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
