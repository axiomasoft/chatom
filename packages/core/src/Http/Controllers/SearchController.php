<?php

declare(strict_types=1);

namespace Chatom\Http\Controllers;

use Chatom\Chatom;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Http\Resources\MessageResource;
use Chatom\Models\Channels\Channel;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Chatom\Services\Messages\SearchService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Thin HTTP entry for channel-scoped message search (F2): resolves the channel
 * through the panel-aware channel service, requires the actor to be able to view
 * it (membership — a non-member gets 403 not_a_member), runs the query through
 * SearchService and returns the hits through MessageResource. No Eloquent calls
 * and no re-implemented authorization here; an empty query just yields an empty
 * result set (the service/driver enforce that).
 */
final class SearchController extends Controller
{
    public function __construct(
        private readonly Chatom $chatom,
        private readonly SearchService $search,
        private readonly PanelPolicyResolver $policies,
    ) {}

    /**
     * Search a channel's message bodies (read, view-authorized). Searching only
     * requires the actor to be able to view the channel.
     */
    public function index(Request $request, string $channel): AnonymousResourceCollection
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($this->actor($request), $model));

        $results = $this->search->search(
            channel: $model,
            query: $this->query($request),
            limit: $this->paginationLimit($request),
        );

        return MessageResource::collection($results);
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
     * Resolve a route-bound channel through the service (panel-aware read), 404 on
     * absence.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->chatom->channels()->find(id: $id, panel: $this->panel($request));

        if (! $channel instanceof Channel) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
