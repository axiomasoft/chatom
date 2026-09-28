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
use Chatom\Realtime\Data\StartTyping;
use Chatom\Realtime\Data\StopTyping;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Thin HTTP entry for typing indicators (ephemeral, F10): start/stop touch the
 * PresenceStore key through TypingService and broadcast over the configured
 * driver (Null = silent). Channel lookup goes through the service; no Eloquent
 * calls here.
 */
final class TypingController extends Controller
{
    public function __construct(
        private readonly ChannelRepository $channels,
        private readonly Realtime $realtime,
        private readonly ActorDirectory $actors,
        private readonly SpacePolicyResolver $policies,
    ) {}

    /**
     * Mark the actor as typing in a channel (ephemeral, view-authorized).
     */
    public function start(Request $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);
        $space = $this->space($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($actor, $model));

        $this->realtime->startTyping(new StartTyping(
            channel: ChannelId::from($model->getKey()),
            actor: $this->actors->refOf($actor),
            space: $space === null ? null : SpaceId::from($space),
        ));

        return response()->noContent();
    }

    /**
     * Clear the actor's typing state in a channel (ephemeral, view-authorized).
     */
    public function stop(Request $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);
        $space = $this->space($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($actor, $model));

        $this->realtime->stopTyping(new StopTyping(
            channel: ChannelId::from($model->getKey()),
            actor: $this->actors->refOf($actor),
            space: $space === null ? null : SpaceId::from($space),
        ));

        return response()->noContent();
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
