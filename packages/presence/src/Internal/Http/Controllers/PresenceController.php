<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Http\Controllers;

use Chatom\Authorization\Policies\SpacePolicyResolver;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Thin HTTP entry for presence (ephemeral, F10): heartbeat refreshes the actor's
 * online key through PresenceService; online lists the channel members currently
 * online. Channel lookup goes through the service; no Eloquent calls here.
 */
final class PresenceController extends Controller
{
    public function __construct(
        private readonly Chatom $chatom,
        private readonly SpacePolicyResolver $policies,
    ) {}

    /**
     * Refresh the actor's online heartbeat (ephemeral).
     */
    public function heartbeat(Request $request): Response
    {
        $this->chatom->presence()->heartbeat($this->actor($request));

        return response()->noContent();
    }

    /**
     * The ids of a channel's members currently online (read, view-authorized).
     */
    public function online(Request $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($this->actor($request), $model));

        return new JsonResponse([
            'channel_id' => (string) $model->getKey(),
            'online' => $this->chatom->presence()->onlineInChannel($model)->all(),
        ]);
    }

    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->chatom->channels()->find(id: $id, space: $this->space($request));

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
