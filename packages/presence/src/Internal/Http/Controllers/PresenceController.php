<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Policies\SpacePolicyResolver;
use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Controllers\Controller;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\OnlineIn;
use Chatom\Spaces\Data\SpaceId;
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
        private readonly ChannelRepository $channels,
        private readonly Realtime $realtime,
        private readonly ActorDirectory $actors,
        private readonly SpacePolicyResolver $policies,
    ) {}

    /**
     * Refresh the actor's online heartbeat (ephemeral).
     */
    public function heartbeat(Request $request): Response
    {
        $this->realtime->heartbeat(new Heartbeat($this->actors->refOf($this->actor($request))));

        return response()->noContent();
    }

    /**
     * The ids of a channel's members currently online (read, view-authorized).
     */
    public function online(Request $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);
        $space = $this->space($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($this->actor($request), $model));

        return new JsonResponse([
            'channel_id' => (string) $model->getKey(),
            'online' => array_map(
                static fn ($actor): string => $actor->id,
                $this->realtime->online(new OnlineIn(
                    ChannelId::from($model->getKey()),
                    $space === null ? null : SpaceId::from($space),
                )),
            ),
        ]);
    }

    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->channels->find(id: $id, space: $this->space($request));

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
