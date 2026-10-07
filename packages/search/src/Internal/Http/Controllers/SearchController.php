<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Http\Controllers;

use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Models\Message;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as HttpController;

/**
 * Thin HTTP entry for channel-scoped message search (F2): resolves the channel
 * through the space-aware channel service, requires the actor to be able to view
 * it (membership — a non-member gets 403 not_a_member), runs the query through
 * SearchService and returns the hits through MessageResource. No Eloquent calls
 * and no re-implemented authorization here; an empty query just yields an empty
 * result set (the service/driver enforce that).
 */
final class SearchController extends HttpController
{
    use ResolvesChatomHttp;

    public function __construct(
        private readonly ChannelLookup $channels,
        private readonly SearchService $search,
        private readonly ChannelPolicies $policies,
        private readonly Messages $messageViews,
    ) {}

    /**
     * Search a channel's message bodies (read, view-authorized). Searching only
     * requires the actor to be able to view the channel.
     */
    public function index(Request $request, string $channel): CursorResourceCollection
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($this->actor($request), $model));

        $results = $this->search->search(
            channel: $model,
            query: $this->query($request),
            limit: $this->paginationLimit($request),
        );

        /** @var list<MessageId> $messageIds */
        $messageIds = $results->map(fn (Message $message): MessageId => $this->messageId($message))->values()->all();
        $views = [];
        foreach ($this->messageViews->findMany(new FindMessages(
            messages: $messageIds,
            space: SpaceId::from($this->space($request) ?? 'default'),
        )) as $view) {
            $views[$view->id->value] = $view;
        }

        return MessageResource::collection($results->filter(fn (Message $message): bool => isset($views[$this->messageId($message)->value]))->map(fn (Message $message): MessageView => $views[$this->messageId($message)->value]));
    }

    private function messageId(Message $message): MessageId
    {
        /** @var int|string $key Persisted search result primary key. */
        $key = $message->getKey();

        return MessageId::from($key);
    }

    /**
     * The search term from the request query string, trimmed to a string (an
     * absent/empty term yields an empty result set downstream).
     */
    private function query(Request $request): string
    {
        $query = $request->input('q');

        return is_string($query) ? $query : '';
    }

    /**
     * Resolve a route-bound channel through the service (space-aware read), 404 on
     * absence.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->channels->find(id: $id, space: $this->space($request));

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
